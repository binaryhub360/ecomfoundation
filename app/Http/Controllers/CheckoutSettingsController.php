<?php

namespace App\Http\Controllers;

use App\Models\Area;
use App\Models\City;
use App\Services\BangladeshLocations;
use App\Services\MinimalCheckout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * Admin > Shipping > Checkout & Delivery Charge: the one-page checkout,
 * delivery charges (inside/outside Dhaka or per district / thana), manual
 * bKash / Nagad / Rocket, and the SMS code for cash on delivery.
 *
 * Payment and SMS sections also need payment_methods_configurations, as
 * they decide where customers send money.
 */
class CheckoutSettingsController extends Controller
{
    public function __construct()
    {
        $this->middleware(['permission:shipping_configuration']);
    }

    public function index()
    {
        $countryIds = get_active_countries()->pluck('id');
        $districts = City::whereIn('country_id', $countryIds)->where('status', 1)->orderBy('name')->get();
        $areas = Area::whereIn('city_id', $districts->pluck('id'))->where('status', 1)->with('city')->orderBy('name')->get();
        $canPayments = auth()->user()->can('payment_methods_configurations');

        return view('backend.setup_configurations.checkout_settings.index', compact('districts', 'areas', 'canPayments'));
    }

    public function update(Request $request)
    {
        $section = $request->input('section');
        if (in_array($section, ['payment', 'sms']) && !auth()->user()->can('payment_methods_configurations')) {
            abort(403);
        }

        switch ($section) {
            case 'checkout':
                $request->validate([
                    'checkout_email_field' => 'required|in:hidden,optional,required',
                ]);
                $this->save([
                    'minimal_checkout' => $request->boolean('minimal_checkout') ? 1 : 0,
                    'guest_checkout_activation' => $request->boolean('guest_checkout_activation') ? 1 : 0,
                    'checkout_email_field' => $request->checkout_email_field,
                ]);
                if ($request->boolean('minimal_checkout')) {
                    $this->save(['billing_address_required' => 0]);
                }
                break;

            case 'delivery':
                $request->validate([
                    'area_shipping_rate_mode' => 'required|in:dhaka_zone,area_rates,other',
                    'dhaka_zone_inside_cost' => 'nullable|numeric|min:0|max:1000000',
                    'dhaka_zone_outside_cost' => 'nullable|numeric|min:0|max:1000000',
                    'dhaka_zone_city_ids' => 'nullable|array',
                    'dhaka_zone_city_ids.*' => 'integer',
                    'dhaka_zone_area_ids' => 'nullable|array',
                    'dhaka_zone_area_ids.*' => 'integer',
                    'district_cost' => 'nullable|array',
                    'district_cost.*' => 'nullable|numeric|min:0|max:1000000',
                ]);

                $mode = $request->area_shipping_rate_mode;
                if ($mode != 'other') {
                    $this->save([
                        'shipping_type' => 'area_wise_shipping',
                        'area_shipping_rate_mode' => $mode,
                    ]);
                } elseif (get_setting('shipping_type') == 'area_wise_shipping') {
                    flash(translate('Choose the other shipping method on the Select Shipping Method page.'))->warning();
                }

                $this->save([
                    'dhaka_zone_inside_cost' => (float) $request->input('dhaka_zone_inside_cost', 0),
                    'dhaka_zone_outside_cost' => (float) $request->input('dhaka_zone_outside_cost', 0),
                    'dhaka_zone_city_ids' => array_map('intval', $request->input('dhaka_zone_city_ids', [])),
                    'dhaka_zone_area_ids' => array_map('intval', $request->input('dhaka_zone_area_ids', [])),
                ]);

                foreach ((array) $request->input('district_cost', []) as $cityId => $cost) {
                    if ($cost === null || $cost === '') {
                        continue;
                    }
                    City::where('id', (int) $cityId)->update(['cost' => (float) $cost]);
                }
                break;

            case 'payment':
                $rules = [];
                foreach (array_keys(MinimalCheckout::MANUAL_WALLETS) as $key) {
                    $rules["manual_wallet_{$key}_number"] = 'nullable|string|max:20';
                    $rules["manual_wallet_{$key}_account_type"] = 'nullable|in:Personal,Merchant,Agent';
                    $rules["manual_wallet_{$key}_instructions"] = 'nullable|string|max:1000';
                }
                $request->validate($rules);

                $values = ['cash_payment' => $request->boolean('cash_payment') ? 1 : 0];
                foreach (MinimalCheckout::MANUAL_WALLETS as $key => $label) {
                    $number = trim((string) $request->input("manual_wallet_{$key}_number"));
                    $enabled = $request->boolean("manual_wallet_{$key}_status");
                    if ($number !== '') {
                        $normalized = MinimalCheckout::normalizePhone($number);
                        if ($normalized === null) {
                            return back()->withInput()->withErrors(["manual_wallet_{$key}_number" => $label . ': ' . translate('enter a valid mobile number, e.g. 01712345678.')]);
                        }
                        $number = MinimalCheckout::localPhone($normalized);
                    } elseif ($enabled) {
                        return back()->withInput()->withErrors(["manual_wallet_{$key}_number" => $label . ': ' . translate('enter the account number to receive money.')]);
                    }
                    $values["manual_wallet_{$key}_status"] = $enabled ? 1 : 0;
                    $values["manual_wallet_{$key}_number"] = $number;
                    $values["manual_wallet_{$key}_account_type"] = $request->input("manual_wallet_{$key}_account_type", 'Personal');
                    $values["manual_wallet_{$key}_instructions"] = (string) $request->input("manual_wallet_{$key}_instructions");
                }
                $this->save($values);
                break;

            case 'sms':
                $request->validate([
                    'sms_http_method' => 'required|in:GET,POST',
                    'sms_http_url' => ['nullable', 'string', 'max:1000', 'regex:/^https?:\/\//i'],
                    'sms_http_body' => 'nullable|string|max:2000',
                    'sms_http_success_text' => 'nullable|string|max:100',
                ]);
                $this->save([
                    'cod_otp_verification' => $request->boolean('cod_otp_verification') ? 1 : 0,
                    'sms_http_status' => $request->boolean('sms_http_status') ? 1 : 0,
                    'sms_http_method' => $request->sms_http_method,
                    'sms_http_url' => trim((string) $request->sms_http_url),
                    'sms_http_body' => (string) $request->sms_http_body,
                    'sms_http_success_text' => (string) $request->sms_http_success_text,
                ]);
                if ($request->boolean('cod_otp_verification') && !MinimalCheckout::smsAvailable()) {
                    flash(translate('Saved, but no SMS gateway is set up, so cash on delivery orders are not being verified yet.'))->warning();
                    return back();
                }
                break;

            default:
                abort(404);
        }

        flash(translate('Settings updated successfully'))->success();
        return back();
    }

    /** Adds the 64 districts (and optionally the recommended settings). */
    public function bdSetup(Request $request)
    {
        $result = BangladeshLocations::install($request->boolean('exclusive'));
        if ($request->boolean('defaults')) {
            MinimalCheckout::applyRecommendedDefaults();
        }
        flash(translate('Bangladesh districts are ready') . ": {$result['created']} " . translate('added') . ", {$result['enabled']} " . translate('switched on') . '.')->success();
        return back();
    }

    public function testSms(Request $request)
    {
        if (!auth()->user()->can('payment_methods_configurations')) {
            abort(403);
        }
        $phone = MinimalCheckout::normalizePhone($request->phone);
        if ($phone === null) {
            return back()->withErrors(['test_phone' => translate('Enter a valid mobile number, e.g. 01712345678.')]);
        }
        if (!MinimalCheckout::smsAvailable()) {
            flash(translate('Switch on and save the SMS gateway first.'))->error();
            return back();
        }
        $ok = MinimalCheckout::sendSms($phone, translate('Test message from') . ' ' . get_setting('site_name'));
        $ok ? flash(translate('The gateway accepted the SMS.'))->success()
            : flash(translate('The gateway did not accept the SMS. See storage/logs/laravel.log for its answer.'))->error();
        return back();
    }

    private function save(array $values): void
    {
        foreach ($values as $type => $value) {
            MinimalCheckout::saveSetting($type, $value);
        }
        Cache::forget('business_settings');
    }
}
