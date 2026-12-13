<?php

namespace Tests\Feature\Checkout;

use App\Models\Address;
use App\Models\Area;
use App\Models\Cart;
use App\Models\City;
use App\Models\Order;
use App\Models\User;
use App\Services\BangladeshLocations;
use App\Services\MinimalCheckout;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/** One-page checkout: phone-first guests, Dhaka-zone / district rates, manual bKash, COD SMS code. */
class MinimalCheckoutTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;

    private int $dhaka;
    private int $sylhet;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        BangladeshLocations::install(true);
        $this->dhaka = City::where('name', 'Dhaka')->where('status', 1)->value('id');
        $this->sylhet = City::where('name', 'Sylhet')->where('status', 1)->value('id');

        $this->settings([
            'minimal_checkout' => 1,
            'guest_checkout_activation' => 1,
            'cash_payment' => 1,
            'shipping_type' => 'area_wise_shipping',
            'area_shipping_rate_mode' => 'dhaka_zone',
            'dhaka_zone_inside_cost' => 60,
            'dhaka_zone_outside_cost' => 120,
            'dhaka_zone_city_ids' => json_encode([$this->dhaka]),
            'dhaka_zone_area_ids' => '[]',
            'checkout_email_field' => 'optional',
            'cod_otp_verification' => 0,
            'manual_wallet_bkash_status' => 0,
            'minimum_order_amount_check' => 0,
        ]);
    }

    private function settings(array $values): void
    {
        foreach ($values as $type => $value) {
            MinimalCheckout::saveSetting($type, $value);
        }
        Cache::forget('business_settings');
    }

    /** A guest cart (temp_user_id in the session) with one product of $price. */
    private function guestCart(float $price = 200): string
    {
        $product = $this->makeProduct($this->makeUser('seller'), $price, 10, ['cash_on_delivery' => 1]);
        $temp = 'guest-' . Str::random(10);
        Cart::forceCreate([
            'temp_user_id' => $temp, 'owner_id' => $product->user_id, 'product_id' => $product->id,
            'variation' => '', 'price' => $price, 'tax' => 0, 'shipping_cost' => 0,
            'shipping_type' => 'home_delivery', 'discount' => 0, 'quantity' => 1, 'status' => 1,
        ]);
        return $temp;
    }

    private function guestOrder(array $overrides = [], ?string $temp = null)
    {
        $temp = $temp ?? $this->guestCart();
        return $this->withSession(['temp_user_id' => $temp])->post('/checkout/payment', array_merge([
            'name' => 'Rahim Uddin',
            'phone' => '01712345678',
            'city_id' => $this->dhaka,
            'address' => 'House 5, Road 3, Dhanmondi',
            'address_mode' => 'new',
            'payment_option' => 'cash_on_delivery',
        ], $overrides));
    }

    // ------------------------------------------------------------------

    public function test_phone_numbers_are_normalised(): void
    {
        $this->assertSame('+8801712345678', MinimalCheckout::normalizePhone('01712345678'));
        $this->assertSame('+8801712345678', MinimalCheckout::normalizePhone('+880 1712-345678'));
        $this->assertSame('+8801712345678', MinimalCheckout::normalizePhone('০১৭১২৩৪৫৬৭৮'));
        $this->assertSame('+8801712345678', MinimalCheckout::normalizePhone('1712345678'));
        $this->assertNull(MinimalCheckout::normalizePhone('01212345678'));
        $this->assertNull(MinimalCheckout::normalizePhone('12345'));
    }

    public function test_dhaka_zone_and_district_rates(): void
    {
        $this->assertSame(60.0, MinimalCheckout::areaCost(['city_id' => $this->dhaka]));
        $this->assertSame(120.0, MinimalCheckout::areaCost(['city_id' => $this->sylhet]));
        $this->assertNull(MinimalCheckout::areaCost(['city_id' => 0]));

        // A thana listed as inside Dhaka counts as inside even in another district.
        $area = Area::forceCreate(['name' => 'Test thana', 'city_id' => $this->sylhet, 'cost' => 0, 'status' => 1]);
        $this->settings(['dhaka_zone_area_ids' => json_encode([$area->id])]);
        $this->assertSame(60.0, MinimalCheckout::areaCost(['city_id' => $this->sylhet, 'area_id' => $area->id]));

        // District-wise: district rate, overridden by a thana with its own rate.
        $this->settings(['area_shipping_rate_mode' => 'area_rates']);
        City::where('id', $this->sylhet)->update(['cost' => 150]);
        $this->assertSame(150.0, MinimalCheckout::areaCost(['city_id' => $this->sylhet, 'area_id' => $area->id]));
        $area->forceFill(['cost' => 90])->save();
        $this->assertSame(90.0, MinimalCheckout::areaCost(['city_id' => $this->sylhet, 'area_id' => $area->id]));
    }

    public function test_guest_order_without_email_is_priced_from_the_address(): void
    {
        $temp = $this->guestCart(200);
        // The browser last priced Sylhet; the order is for Dhaka.
        Cart::where('temp_user_id', $temp)->update(['shipping_cost' => 120]);

        $this->guestOrder([], $temp)->assertRedirect(route('order_confirmed'));

        $user = User::where('phone', '+8801712345678')->latest('id')->first();
        $this->assertNotNull($user);
        $this->assertNull($user->email);
        $order = Order::where('user_id', $user->id)->first();
        $this->assertEquals(260, $order->grand_total, '200 + 60 inside Dhaka');
        $this->assertEquals(1, Address::where('user_id', $user->id)->count());
    }

    public function test_invalid_input_is_rejected(): void
    {
        $this->guestOrder(['phone' => '12345'])->assertRedirect(route('checkout'))->assertSessionHasErrors('phone');
        $this->guestOrder(['city_id' => ''])->assertSessionHasErrors('city_id');
        $this->guestOrder(['payment_option' => 'free_order'])->assertSessionHasErrors('payment_option');
        $this->guestOrder(['email' => 'not-an-email'])->assertSessionHasErrors('email');

        $this->settings(['checkout_email_field' => 'required']);
        $this->guestOrder()->assertSessionHasErrors('email');

        $this->assertSame(0, User::where('phone', '+8801712345678')->count());
    }

    public function test_manual_bkash_needs_a_transaction_id_and_is_recorded(): void
    {
        $this->settings(['manual_wallet_bkash_status' => 1, 'manual_wallet_bkash_number' => '01811111111']);

        $this->guestOrder(['payment_option' => 'bkash_manual'])->assertSessionHasErrors('trx_id');

        $this->guestOrder(['payment_option' => 'bkash_manual', 'trx_id' => '9AB3CD7EFG', 'sender_number' => '01999999999', 'city_id' => $this->sylhet])
            ->assertRedirect(route('order_confirmed'));

        $order = Order::latest('id')->first();
        $this->assertSame('bkash_manual', $order->payment_type);
        $this->assertSame('unpaid', $order->payment_status);
        $data = json_decode($order->manual_payment_data, true);
        $this->assertSame('9AB3CD7EFG', $data['trx_id']);
        $this->assertSame('01999999999', $data['sender_number']);
        $this->assertSame('01811111111', $data['to_number']);
    }

    public function test_cod_needs_the_sms_code_when_switched_on(): void
    {
        Http::fake(['sms.example.test/*' => Http::response('OK', 200)]);
        $this->settings([
            'cod_otp_verification' => 1,
            'sms_http_status' => 1,
            'sms_http_method' => 'GET',
            'sms_http_url' => 'https://sms.example.test/send?to={phone}&text={message}',
        ]);
        $temp = $this->guestCart();

        $this->guestOrder([], $temp)->assertSessionHasErrors('otp_code');

        $this->withSession(['temp_user_id' => $temp])->post('/checkout/cod-otp/send', ['phone' => '01712345678'])
            ->assertJson(['status' => true]);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'to=8801712345678'));
        preg_match('/code is (\d{4})/', urldecode(Http::recorded()[0][0]->url()), $m);

        $this->post('/checkout/cod-otp/verify', ['otp_code' => '0000'])->assertJson(['status' => false]);
        $this->post('/checkout/cod-otp/verify', ['otp_code' => $m[1]])->assertJson(['status' => true]);

        // Verified for 01712345678 only.
        $this->guestOrder(['phone' => '01799999999'], $temp)->assertSessionHasErrors('otp_code');
        $this->guestOrder([], $temp)->assertRedirect(route('order_confirmed'));
    }

    public function test_verified_returning_customer_gets_the_order_on_their_account(): void
    {
        $existing = $this->makeUser('customer');
        $existing->forceFill(['phone' => '+8801712345678'])->save();

        // Not verified: a separate guest account, never a login into theirs.
        $this->guestOrder()->assertRedirect(route('order_confirmed'));
        $this->assertSame(0, Order::where('user_id', $existing->id)->count());

        $this->settings(['cod_otp_verification' => 1, 'sms_http_status' => 1, 'sms_http_url' => 'https://sms.example.test/x?m={message}']);
        auth()->logout();
        $this->withSession(['temp_user_id' => $this->guestCart(), 'checkout_cod_otp' => ['verified' => '+8801712345678']])
            ->post('/checkout/payment', [
                'name' => 'Rahim', 'phone' => '01712345678', 'city_id' => $this->dhaka, 'address' => 'House 9',
                'address_mode' => 'new', 'payment_option' => 'cash_on_delivery',
            ])->assertRedirect(route('order_confirmed'));

        $this->assertSame(1, Order::where('user_id', User::where('phone', '+8801712345678')->oldest('id')->value('id'))->count());
    }

    public function test_signed_in_customer_uses_a_saved_address_and_cannot_use_someone_elses(): void
    {
        $buyer = $this->makeUser('customer');
        $buyer->forceFill(['email_verified_at' => now()])->save();
        $product = $this->makeProduct($this->makeUser('seller'), 300, 10, ['cash_on_delivery' => 1]);
        $this->makeCartItem($buyer, $product);
        $mine = Address::forceCreate(['user_id' => $buyer->id, 'address' => 'Mine', 'country_id' => City::find($this->sylhet)->country_id,
            'city_id' => $this->sylhet, 'phone' => '+8801711111111', 'set_default' => 1]);
        $theirs = Address::forceCreate(['user_id' => $this->makeUser('customer')->id, 'address' => 'Theirs',
            'country_id' => $mine->country_id, 'city_id' => $this->dhaka, 'phone' => '+8801722222222']);

        $this->actingAs($buyer);
        $this->get('/checkout')->assertOk()->assertSee('Mine')->assertSee('Deliver to a new address')->assertDontSee('Theirs');
        $this->post('/checkout/updateDeliveryAddress', ['address_id' => $theirs->id])->assertNotFound();
        $this->post('/checkout/payment', ['address_mode' => 'saved', 'address_id' => $theirs->id, 'payment_option' => 'cash_on_delivery'])
            ->assertSessionHasErrors('address_id');

        $this->post('/checkout/payment', ['address_mode' => 'saved', 'address_id' => $mine->id, 'payment_option' => 'cash_on_delivery'])
            ->assertRedirect(route('order_confirmed'));
        $this->assertEquals(420, Order::where('user_id', $buyer->id)->value('grand_total'), '300 + 120 outside Dhaka');
    }

    public function test_checkout_page_renders(): void
    {
        $this->withSession(['temp_user_id' => $this->guestCart()])->get('/checkout')
            ->assertOk()
            ->assertSee('id="mc-city"', false)
            ->assertSee('Dhaka');
    }

    public function test_item_without_cod_is_named_instead_of_an_empty_payment_section(): void
    {
        $temp = $this->guestCart();
        $spoon = $this->makeProduct($this->makeUser('seller'), 90, 10, ['name' => 'Spoon Holder', 'cash_on_delivery' => 0]);
        Cart::forceCreate([
            'temp_user_id' => $temp, 'owner_id' => $spoon->user_id, 'product_id' => $spoon->id,
            'variation' => '', 'price' => 90, 'tax' => 0, 'shipping_cost' => 0,
            'shipping_type' => 'home_delivery', 'discount' => 0, 'quantity' => 1, 'status' => 1,
        ]);

        $page = $this->withSession(['temp_user_id' => $temp])->get('/checkout')->assertOk();
        $page->assertSee('Spoon Holder')->assertSee('is not available for Cash on Delivery.');
        $page->assertDontSee('value="cash_on_delivery"', false);
        $this->assertMatchesRegularExpression('/id="submitOrderBtn"\s+disabled/', $page->getContent());

        // With bKash on there is still a way to pay, and the button works.
        $this->settings(['manual_wallet_bkash_status' => 1, 'manual_wallet_bkash_number' => '01811111111']);
        $page = $this->withSession(['temp_user_id' => $temp])->get('/checkout')->assertOk();
        $page->assertSee('value="bkash_manual"', false);
        $this->assertDoesNotMatchRegularExpression('/id="submitOrderBtn"\s+disabled/', $page->getContent());
    }

    public function test_admin_settings_page_and_save(): void
    {
        $admin = $this->makeUser('admin');
        $admin->assignRole('Super Admin');
        $this->actingAs($admin);
        $this->get(route('checkout_settings.index'))->assertOk()->assertSee('Inside / outside Dhaka');

        $this->post(route('checkout_settings.update'), [
            'section' => 'delivery',
            'area_shipping_rate_mode' => 'area_rates',
            'dhaka_zone_inside_cost' => 70,
            'dhaka_zone_outside_cost' => 130,
            'district_cost' => [$this->sylhet => 140],
        ])->assertRedirect();
        Cache::forget('business_settings');

        $this->assertSame('area_rates', get_setting('area_shipping_rate_mode'));
        $this->assertEquals(70, get_setting('dhaka_zone_inside_cost'));
        $this->assertEquals(140, City::find($this->sylhet)->cost);

        $this->post(route('checkout_settings.update'), ['section' => 'payment', 'manual_wallet_bkash_status' => 1, 'manual_wallet_bkash_number' => '123'])
            ->assertSessionHasErrors('manual_wallet_bkash_number');
    }
}
