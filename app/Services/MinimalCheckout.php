<?php

namespace App\Services;

use App\Models\Area;
use App\Models\City;
use App\Models\OtpConfiguration;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Settings and rules for the minimal (Bangladesh-style) one-page checkout.
 *
 * Settings (business_settings rows, all edited from Admin > Setup >
 * Checkout Settings; get_setting() defaults apply until first saved):
 *
 *  minimal_checkout              1 = one-page phone-first checkout
 *  checkout_email_field          hidden | optional | required
 *  area_shipping_rate_mode       area_rates (each district / thana has its
 *                                own rate) | dhaka_zone (inside / outside
 *                                Dhaka). Used when shipping_type is
 *                                area_wise_shipping.
 *  dhaka_zone_inside_cost        delivery charge inside Dhaka
 *  dhaka_zone_outside_cost       delivery charge outside Dhaka
 *  dhaka_zone_city_ids           JSON ids of districts that count as inside
 *  dhaka_zone_area_ids           JSON ids of thanas/areas that count as inside
 *  manual_wallet_{key}_*         manual bKash / Nagad / Rocket send-money
 *  cod_otp_verification          1 = verify the phone by SMS code before COD
 *  sms_http_*                    plain HTTP SMS gateway used for the code
 */
class MinimalCheckout
{
    public const MANUAL_WALLETS = [
        'bkash' => 'bKash',
        'nagad' => 'Nagad',
        'rocket' => 'Rocket',
    ];

    public static function enabled(): bool
    {
        return get_setting('minimal_checkout') == 1;
    }

    /** hidden | optional | required */
    public static function emailMode(): string
    {
        $mode = get_setting('checkout_email_field', 'optional');
        return in_array($mode, ['hidden', 'optional', 'required']) ? $mode : 'optional';
    }

    // ------------------------------------------------------------------
    // Phone numbers
    // ------------------------------------------------------------------

    /**
     * A Bangladeshi mobile number in any common form (01XXXXXXXXX,
     * 8801XXXXXXXXX, +880 1XXX-XXXXXX, Bangla digits) as +8801XXXXXXXXX,
     * or null when it is not a valid mobile number.
     */
    public static function normalizePhone(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $digits = strtr($raw, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $digits = preg_replace('/\D+/', '', $digits);

        if (str_starts_with($digits, '880')) {
            $digits = substr($digits, 2);
        } elseif (preg_match('/^1[3-9]\d{8}$/', $digits)) {
            $digits = '0' . $digits; // typed without the leading 0
        }
        return preg_match('/^01[3-9]\d{8}$/', $digits) ? '+88' . $digits : null;
    }

    /** +8801XXXXXXXXX -> 01XXXXXXXXX (what customers recognise). */
    public static function localPhone(?string $phone): string
    {
        $phone = (string) $phone;
        return str_starts_with($phone, '+88') ? substr($phone, 3) : $phone;
    }

    // ------------------------------------------------------------------
    // Delivery charge
    // ------------------------------------------------------------------

    public static function rateMode(): string
    {
        return get_setting('area_shipping_rate_mode') == 'dhaka_zone' ? 'dhaka_zone' : 'area_rates';
    }

    public static function zoneCityIds(): array
    {
        return self::idList(get_setting('dhaka_zone_city_ids'));
    }

    public static function zoneAreaIds(): array
    {
        return self::idList(get_setting('dhaka_zone_area_ids'));
    }

    public static function isInsideDhaka($cityId, $areaId = null): bool
    {
        if ($areaId && in_array((int) $areaId, self::zoneAreaIds(), true)) {
            return true;
        }
        return $cityId && in_array((int) $cityId, self::zoneCityIds(), true);
    }

    /**
     * Delivery charge for one seller's parcel to this address, or null when
     * no district has been chosen yet.
     */
    public static function areaCost(array $shippingInfo): ?float
    {
        $cityId = (int) ($shippingInfo['city_id'] ?? 0);
        $areaId = (int) ($shippingInfo['area_id'] ?? 0);

        if (self::rateMode() == 'dhaka_zone') {
            if ($cityId == 0 && $areaId == 0) {
                return null;
            }
            return (float) (self::isInsideDhaka($cityId, $areaId)
                ? get_setting('dhaka_zone_inside_cost', 0)
                : get_setting('dhaka_zone_outside_cost', 0));
        }

        // District / thana rates: a thana with its own (non-zero) rate
        // overrides its district; otherwise the district rate applies.
        if ($areaId) {
            $area = Area::find($areaId);
            if ($area != null && $area->cost > 0) {
                return (float) $area->cost;
            }
        }
        $city = $cityId ? City::find($cityId) : null;
        return $city != null ? (float) $city->cost : null;
    }

    /** "Inside Dhaka" / "Outside Dhaka" label for the order summary. */
    public static function zoneLabel(array $shippingInfo): ?string
    {
        if (self::rateMode() != 'dhaka_zone' || empty($shippingInfo['city_id'])) {
            return null;
        }
        return self::isInsideDhaka($shippingInfo['city_id'], $shippingInfo['area_id'] ?? null)
            ? translate('Inside Dhaka') : translate('Outside Dhaka');
    }

    // ------------------------------------------------------------------
    // Manual mobile wallets (send money + transaction id)
    // ------------------------------------------------------------------

    /** Enabled manual wallets keyed by payment option, e.g. bkash_manual. */
    public static function manualWallets(): array
    {
        $wallets = [];
        foreach (self::MANUAL_WALLETS as $key => $label) {
            if (get_setting("manual_wallet_{$key}_status") != 1 || trim((string) get_setting("manual_wallet_{$key}_number")) === '') {
                continue;
            }
            $wallets[$key . '_manual'] = [
                'key' => $key,
                'label' => $label,
                'number' => get_setting("manual_wallet_{$key}_number"),
                'account_type' => get_setting("manual_wallet_{$key}_account_type", 'Personal'),
                'instructions' => get_setting("manual_wallet_{$key}_instructions"),
            ];
        }
        return $wallets;
    }

    public static function isManualWallet(?string $option): bool
    {
        return $option !== null && array_key_exists($option, self::manualWallets());
    }

    // ------------------------------------------------------------------
    // Payment options
    // ------------------------------------------------------------------

    /** Whether cash on delivery is offered for these cart rows. */
    public static function codAvailable($carts): bool
    {
        if (get_setting('cash_payment') != 1) {
            return false;
        }
        foreach ($carts as $cartItem) {
            $product = get_single_product($cartItem['product_id']);
            if ($product == null || $product->digital == 1 || $product->cash_on_delivery == 0) {
                return false;
            }
        }
        return true;
    }

    /** Names of the cart products that keep cash on delivery off. */
    public static function codBlockers($carts): array
    {
        if (get_setting('cash_payment') != 1) {
            return [];
        }
        $names = [];
        foreach ($carts as $cartItem) {
            $product = get_single_product($cartItem['product_id']);
            if ($product != null && ($product->digital == 1 || $product->cash_on_delivery == 0)) {
                $names[] = $product->getTranslation('name');
            }
        }
        return array_values(array_unique($names));
    }

    /** Every payment_option value the checkout page offers for these carts. */
    public static function allowedPaymentOptions($carts): array
    {
        $options = [];
        foreach (get_activate_payment_methods() as $method) {
            $options[] = $method->name;
        }
        if (self::codAvailable($carts)) {
            $options[] = 'cash_on_delivery';
        }
        $options = array_merge($options, array_keys(self::manualWallets()));
        if (auth()->check()) {
            if (addon_is_activated('offline_payment')) {
                foreach (get_all_manual_payment_methods() as $method) {
                    $options[] = $method->heading;
                }
            }
            if (get_setting('wallet_system') == 1) {
                $options[] = 'wallet';
            }
        }
        return $options;
    }

    // ------------------------------------------------------------------
    // SMS + cash on delivery verification code
    // ------------------------------------------------------------------

    public static function codOtpEnabled(): bool
    {
        return get_setting('cod_otp_verification') == 1 && self::smsAvailable();
    }

    /** The built-in HTTP gateway, or the OTP addon's active provider. */
    public static function smsAvailable(): bool
    {
        return self::httpGatewayConfigured() || self::addonGatewayConfigured();
    }

    public static function httpGatewayConfigured(): bool
    {
        return get_setting('sms_http_status') == 1 && trim((string) get_setting('sms_http_url')) !== '';
    }

    private static function addonGatewayConfigured(): bool
    {
        try {
            return addon_is_activated('otp_system')
                && Schema::hasTable('otp_configurations')
                && OtpConfiguration::where('value', 1)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Send one SMS. Returns true when the gateway accepted it.
     *
     * The HTTP gateway is configured with a URL and, for POST, a body; both
     * may use {phone} (8801XXXXXXXXX), {phone_local} (01XXXXXXXXX) and
     * {message}. This covers the usual Bangladeshi bulk SMS APIs
     * (BulkSMSBD, Alpha SMS, Greenweb, MiM SMS, SSL Wireless...).
     */
    public static function sendSms(string $phone, string $message): bool
    {
        $local = self::localPhone($phone);
        $international = '88' . $local;

        if (self::httpGatewayConfigured()) {
            $fill = function ($template, $encode) use ($international, $local, $message) {
                $values = ['{phone}' => $international, '{phone_local}' => $local, '{message}' => $message];
                if ($encode) {
                    $values = array_map('rawurlencode', $values);
                }
                return strtr((string) $template, $values);
            };

            try {
                $url = $fill(get_setting('sms_http_url'), true);
                if (get_setting('sms_http_method') == 'POST') {
                    parse_str($fill(get_setting('sms_http_body'), false), $body);
                    $response = Http::timeout(15)->asForm()->post($url, $body);
                } else {
                    $response = Http::timeout(15)->get($url);
                }

                $ok = $response->successful();
                $needle = trim((string) get_setting('sms_http_success_text'));
                if ($ok && $needle !== '') {
                    $ok = stripos($response->body(), $needle) !== false;
                }
                if (!$ok) {
                    Log::warning('Checkout SMS was not accepted', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);
                }
                return $ok;
            } catch (\Throwable $e) {
                Log::warning('Checkout SMS failed: ' . $e->getMessage());
                return false;
            }
        }

        if (self::addonGatewayConfigured()) {
            try {
                (new SendSmsService())->sendSMS($phone, env('APP_NAME'), $message, null);
                return true;
            } catch (\Throwable $e) {
                Log::warning('Checkout SMS (OTP addon) failed: ' . $e->getMessage());
                return false;
            }
        }

        return false;
    }

    /**
     * One-page checkout, guest checkout, cash on delivery and inside/outside
     * Dhaka delivery charges. Rates already set are kept. Returns what was set.
     */
    public static function applyRecommendedDefaults(): array
    {
        $values = [
            'minimal_checkout' => 1,
            'guest_checkout_activation' => 1,
            'billing_address_required' => 0,
            'cash_payment' => 1,
            'shipping_type' => 'area_wise_shipping',
            'area_shipping_rate_mode' => 'dhaka_zone',
            'checkout_email_field' => get_setting('checkout_email_field') ?: 'optional',
            'dhaka_zone_inside_cost' => get_setting('dhaka_zone_inside_cost') ?? 60,
            'dhaka_zone_outside_cost' => get_setting('dhaka_zone_outside_cost') ?? 120,
        ];
        foreach ($values as $type => $value) {
            self::saveSetting($type, $value);
        }
        \Illuminate\Support\Facades\Cache::forget('business_settings');
        return $values;
    }

    /** Create or update one business_settings row (call Cache::forget('business_settings') after). */
    public static function saveSetting(string $type, $value): void
    {
        $setting = \App\Models\BusinessSetting::where('type', $type)->whereNull('lang')->first()
            ?? \App\Models\BusinessSetting::where('type', $type)->first();
        if ($setting == null) {
            $setting = new \App\Models\BusinessSetting();
            $setting->type = $type;
        }
        $setting->value = is_array($value) ? json_encode(array_values($value)) : $value;
        $setting->save();
    }

    private static function idList($json): array
    {
        $ids = is_array($json) ? $json : json_decode((string) $json, true);
        return is_array($ids) ? array_values(array_map('intval', array_filter($ids, 'is_numeric'))) : [];
    }
}
