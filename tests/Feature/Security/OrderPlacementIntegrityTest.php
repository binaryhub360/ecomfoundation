<?php

namespace Tests\Feature\Security;

use App\Exceptions\OrderPlacementFailed;
use App\Http\Controllers\OrderController;
use App\Models\Order;
use App\Models\ProductStock;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/**
 * SEC-31: order placement without a transaction or atomic stock decrement.
 */
class OrderPlacementIntegrityTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function stockOf($product): int
    {
        return (int) ProductStock::where('product_id', $product->id)->value('qty');
    }

    public function test_api_partial_failure_rolls_back_everything(): void
    {
        $seller = $this->makeUser('seller');
        $buyer = $this->makeUser('customer');
        $inStock = $this->makeProduct($seller, 10, 5);
        $scarce = $this->makeProduct($seller, 10, 1);
        $this->makeCartItem($buyer, $inStock, 2);
        $this->makeCartItem($buyer, $scarce, 3);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v2/order/store', ['payment_type' => 'cash_on_delivery'], $this->apiHeaders())
            ->assertJson(['result' => false]);

        $this->assertSame(5, $this->stockOf($inStock), 'Stock taken for earlier items must be restored');
        $this->assertSame(1, $this->stockOf($scarce));
        $this->assertSame(0, Order::where('user_id', $buyer->id)->count(), 'No orphan orders');
    }

    public function test_api_successful_order_decrements_stock_once(): void
    {
        $buyer = $this->makeUser('customer');
        $product = $this->makeProduct($this->makeUser('seller'), 10, 5);
        $this->makeCartItem($buyer, $product, 2);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v2/order/store', ['payment_type' => 'cash_on_delivery'], $this->apiHeaders())
            ->assertJson(['result' => true]);

        $this->assertSame(3, $this->stockOf($product));
    }

    public function test_last_unit_cannot_be_sold_twice(): void
    {
        $seller = $this->makeUser('seller');
        $product = $this->makeProduct($seller, 10, 1);
        $first = $this->makeUser('customer');
        $second = $this->makeUser('customer');
        $this->makeCartItem($first, $product, 1);
        $this->makeCartItem($second, $product, 1);

        Sanctum::actingAs($first);
        $this->postJson('/api/v2/order/store', ['payment_type' => 'cash_on_delivery'], $this->apiHeaders())->assertJson(['result' => true]);

        Sanctum::actingAs($second);
        $this->postJson('/api/v2/order/store', ['payment_type' => 'cash_on_delivery'], $this->apiHeaders())->assertJson(['result' => false]);

        $this->assertSame(0, $this->stockOf($product), 'Stock must never go negative');
    }

    private function webStore($user): void
    {
        $this->actingAs($user);
        $request = Request::create('/checkout/payment', 'POST', ['payment_option' => 'cash_on_delivery']);
        $request->setLaravelSession($this->app['session.store']);

        (new OrderController)->store($request);
    }

    public function test_web_partial_failure_rolls_back_and_aborts_checkout(): void
    {
        $seller = $this->makeUser('seller');
        $buyer = $this->makeUser('customer');
        $inStock = $this->makeProduct($seller, 10, 5);
        $scarce = $this->makeProduct($seller, 10, 1);
        $this->makeCartItem($buyer, $inStock, 2);
        $this->makeCartItem($buyer, $scarce, 3);

        try {
            $this->webStore($buyer);
            $this->fail('OrderPlacementFailed was not thrown');
        } catch (OrderPlacementFailed $e) {
            $this->assertStringContainsString('not available', $e->getMessage());
        }

        $this->assertSame(5, $this->stockOf($inStock));
        $this->assertSame(0, Order::where('user_id', $buyer->id)->count());
    }

    public function test_web_successful_order_decrements_stock(): void
    {
        $buyer = $this->makeUser('customer');
        $product = $this->makeProduct($this->makeUser('seller'), 10, 5);
        $this->makeCartItem($buyer, $product, 2);

        $this->webStore($buyer);

        $this->assertSame(3, $this->stockOf($product));
        $this->assertSame(1, Order::where('user_id', $buyer->id)->count());
    }
}
