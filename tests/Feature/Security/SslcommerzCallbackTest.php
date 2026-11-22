<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\CheckoutController;
use App\Services\PaymentCallbackGuard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/**
 * SEC-15: SSLCommerz success callback trusted the POST body.
 * Forged callbacks are rejected before any network call because they cannot
 * carry a valid verify_sign for the store password.
 */
class SslcommerzCallbackTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_forged_cart_payment_does_not_mark_order_paid(): void
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));

        $this->post('/sslcommerz/success', [
            'value_c' => 'cart_payment',
            'value_b' => $order->combined_order_id,
            'tran_id' => substr(md5((string) $order->combined_order_id), 0, 10),
            'val_id' => 'forged',
            'status' => 'VALID',
        ])->assertRedirect(route('home'));

        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_forged_callback_with_guessed_signature_is_rejected(): void
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));
        $tranId = substr(md5((string) $order->combined_order_id), 0, 10);

        // Signature computed with an empty store password (what the old code
        // effectively used when no session existed).
        $fields = ['tran_id' => $tranId, 'val_id' => 'forged', 'status' => 'VALID'];
        $hashData = $fields + ['store_passwd' => md5('')];
        ksort($hashData);
        $sign = md5(urldecode(http_build_query($hashData)));

        $this->post('/sslcommerz/success', $fields + [
            'value_c' => 'cart_payment',
            'value_b' => $order->combined_order_id,
            'verify_key' => 'tran_id,val_id,status',
            'verify_sign' => $sign,
        ])->assertRedirect(route('home'));

        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_forged_wallet_callback_does_not_credit_or_log_in(): void
    {
        $victim = $this->makeUser('admin', ['balance' => 0]);

        $this->post('/sslcommerz/success', [
            'value_c' => 'wallet_payment',
            'value_b' => '100000',
            'value_d' => $victim->id,
            'tran_id' => substr(md5((string) $victim->id), 0, 10),
            'val_id' => 'forged',
        ]);

        $this->assertEquals(0, (float) $victim->fresh()->balance);
        $this->assertGuest();
    }

    public function test_tran_id_not_matching_server_data_is_rejected(): void
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));

        $this->post('/sslcommerz/success', [
            'value_c' => 'cart_payment',
            'value_b' => $order->combined_order_id,
            'tran_id' => 'someone-elses-transaction',
        ]);

        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_re_payment_for_another_users_order_is_rejected(): void
    {
        $owner = $this->makeUser('customer');
        $attacker = $this->makeUser('customer');
        $order = $this->makeOrder($owner, $this->makeUser('seller'));

        $this->post('/sslcommerz/success', [
            'value_c' => 'order_re_payment',
            'value_b' => $order->id,
            'value_d' => $attacker->id,
            'tran_id' => substr(md5((string) $attacker->id), 0, 10),
        ]);

        $this->assertGuest();
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_gateway_reference_can_only_be_claimed_once(): void
    {
        $guard = app(PaymentCallbackGuard::class);

        $this->assertTrue($guard->claim('sslcommerz', 'VAL-123'));
        $this->assertFalse($guard->claim('sslcommerz', 'VAL-123'));
        $this->assertTrue($guard->claim('stripe', 'VAL-123'), 'References are scoped per gateway');
        $this->assertFalse($guard->claim('sslcommerz', ''), 'Empty references are never accepted');
    }

    public function test_checkout_done_is_idempotent(): void
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'), ['payment_status' => 'paid', 'payment_details' => 'original']);

        (new CheckoutController)->checkout_done($order->combined_order_id, 'replayed');

        $this->assertSame('original', $order->fresh()->payment_details);
    }
}
