<?php

namespace Tests\Feature\Security;

use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/**
 * SEC-12 (seller order status), SEC-13 (wallet payment), SEC-14 (delivery boy).
 */
class ApiOrderAndWalletAuthorizationTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;

    // ---- SEC-12 ---------------------------------------------------------

    public function test_customer_cannot_use_seller_endpoints(): void
    {
        $customer = $this->makeUser('customer');
        $order = $this->makeOrder($customer, $this->makeUser('seller'));
        Sanctum::actingAs($customer);

        $this->postJson('/api/v2/seller/orders/update-payment-status', ['order_id' => $order->id, 'status' => 'paid'], $this->apiHeaders())
            ->assertForbidden();
        $this->postJson('/api/v2/seller/orders/update-delivery-status', ['order_id' => $order->id, 'status' => 'delivered'], $this->apiHeaders())
            ->assertForbidden();

        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertSame('pending', $order->fresh()->delivery_status);
    }

    public function test_seller_cannot_change_another_sellers_order(): void
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));
        Sanctum::actingAs($this->makeUser('seller'));

        $this->postJson('/api/v2/seller/orders/update-payment-status', ['order_id' => $order->id, 'status' => 'paid'], $this->apiHeaders())
            ->assertForbidden();

        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_owning_seller_can_change_order_status(): void
    {
        $seller = $this->makeUser('seller');
        $order = $this->makeOrder($this->makeUser('customer'), $seller);
        Sanctum::actingAs($seller);

        $this->postJson('/api/v2/seller/orders/update-delivery-status', ['order_id' => $order->id, 'status' => 'confirmed'], $this->apiHeaders())
            ->assertOk();

        $this->assertSame('confirmed', $order->fresh()->delivery_status);
    }

    public function test_invalid_status_is_rejected(): void
    {
        $seller = $this->makeUser('seller');
        $order = $this->makeOrder($this->makeUser('customer'), $seller);
        Sanctum::actingAs($seller);

        $this->postJson('/api/v2/seller/orders/update-payment-status', ['order_id' => $order->id, 'status' => 'refunded-twice'], $this->apiHeaders())
            ->assertStatus(422);
    }

    public function test_repeated_cancellation_refunds_wallet_once(): void
    {
        $seller = $this->makeUser('seller');
        $customer = $this->makeUser('customer', ['balance' => 0]);
        $order = $this->makeOrder($customer, $seller, ['payment_type' => 'wallet', 'payment_status' => 'paid', 'grand_total' => 250]);
        Sanctum::actingAs($seller);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v2/seller/orders/update-delivery-status', ['order_id' => $order->id, 'status' => 'cancelled'], $this->apiHeaders())
                ->assertOk();
        }

        $this->assertEquals(250, (float) $customer->fresh()->balance);
    }

    // ---- SEC-13 ---------------------------------------------------------

    public function test_wallet_payment_charges_the_caller_the_server_computed_total(): void
    {
        $seller = $this->makeUser('seller');
        $victim = $this->makeUser('customer', ['balance' => 1000]);
        $buyer = $this->makeUser('customer', ['balance' => 500]);
        $this->makeCartItem($buyer, $this->makeProduct($seller, 120));
        Sanctum::actingAs($buyer);

        $response = $this->postJson('/api/v2/payments/pay/wallet', [
            'user_id' => $victim->id,
            'amount' => 0,
            'payment_type' => 'wallet',
        ], $this->apiHeaders())->assertJson(['result' => true]);

        $combined = CombinedOrder::findOrFail($response->json('combined_order_id'));
        $this->assertEquals(1000, (float) $victim->fresh()->balance, 'Another user must never be charged');
        $this->assertEqualsWithDelta(500 - (float) $combined->grand_total, (float) $buyer->fresh()->balance, 0.01);
        $this->assertGreaterThan(0, (float) $combined->grand_total);
        $this->assertSame(['wallet'], Order::where('combined_order_id', $combined->id)->pluck('payment_type')->unique()->values()->all());
    }

    public function test_negative_amount_cannot_credit_the_wallet(): void
    {
        $buyer = $this->makeUser('customer', ['balance' => 500]);
        $this->makeCartItem($buyer, $this->makeProduct($this->makeUser('seller'), 120));
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v2/payments/pay/wallet', ['amount' => -10000, 'payment_type' => 'wallet'], $this->apiHeaders());

        $this->assertLessThanOrEqual(500, (float) $buyer->fresh()->balance);
    }

    public function test_insufficient_balance_creates_no_paid_order(): void
    {
        $buyer = $this->makeUser('customer', ['balance' => 10]);
        $this->makeCartItem($buyer, $this->makeProduct($this->makeUser('seller'), 120));
        Sanctum::actingAs($buyer);
        $ordersBefore = Order::where('user_id', $buyer->id)->count();

        $this->postJson('/api/v2/payments/pay/wallet', ['amount' => 1, 'payment_type' => 'wallet'], $this->apiHeaders())
            ->assertJson(['result' => false]);

        $this->assertEquals(10, (float) $buyer->fresh()->balance);
        $this->assertSame($ordersBefore, Order::where('user_id', $buyer->id)->count(), 'Order must be rolled back');
    }

    // ---- SEC-14 ---------------------------------------------------------

    public function test_customer_cannot_use_delivery_boy_endpoints(): void
    {
        $customer = $this->makeUser('customer');
        $order = $this->makeOrder($customer, $this->makeUser('seller'));
        Sanctum::actingAs($customer);

        $this->postJson('/api/v2/delivery-boy/change-delivery-status', [
            'order_id' => $order->id, 'status' => 'delivered', 'delivery_boy_id' => $customer->id,
        ], $this->apiHeaders())->assertForbidden();

        $this->getJson('/api/v2/delivery-boy/dashboard-summary/1', $this->apiHeaders())->assertForbidden();
        $this->assertSame('pending', $order->fresh()->delivery_status);
    }

    private function requireDeliveryBoyAddon(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('orders', 'assign_delivery_boy')) {
            $this->markTestSkipped('Delivery Boy addon schema (orders.assign_delivery_boy) is not installed.');
        }
    }

    public function test_delivery_boy_cannot_change_unassigned_order(): void
    {
        $this->requireDeliveryBoyAddon();
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));
        Sanctum::actingAs($this->makeUser('delivery_boy'));

        $this->postJson('/api/v2/delivery-boy/change-delivery-status', ['order_id' => $order->id, 'status' => 'delivered'], $this->apiHeaders())
            ->assertNotFound();

        $this->assertSame('pending', $order->fresh()->delivery_status);
    }

    public function test_delivery_boy_cannot_flag_unassigned_order_for_cancellation(): void
    {
        $this->requireDeliveryBoyAddon();
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));
        Sanctum::actingAs($this->makeUser('delivery_boy'));

        $this->getJson('/api/v2/delivery-boy/cancel-request/' . $order->id, $this->apiHeaders())->assertNotFound();

        $this->assertEquals(0, (int) $order->fresh()->cancel_request);
    }
}
