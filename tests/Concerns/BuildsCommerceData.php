<?php

namespace Tests\Concerns;

use App\Models\Cart;
use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\User;
use Illuminate\Support\Str;

/** Minimal catalogue / cart / order rows for feature tests (use with DatabaseTransactions). */
trait BuildsCommerceData
{
    /**
     * Called automatically by Laravel's setUpTraits(). Order notifications
     * look up get_admin(), and shop.sql ships without an admin account.
     */
    protected function setUpBuildsCommerceData(): void
    {
        if (!User::where('user_type', 'admin')->exists()) {
            $this->makeUser('admin');
        }
    }

    protected function makeProduct(User $owner, float $price = 100, int $qty = 10, array $attributes = []): Product
    {
        $product = Product::forceCreate(array_merge([
            'name' => 'Test product ' . Str::random(6),
            'added_by' => $owner->user_type == 'seller' ? 'seller' : 'admin',
            'user_id' => $owner->id,
            'category_id' => 1,
            'unit_price' => $price,
            'purchase_price' => $price,
            'slug' => 'test-product-' . Str::lower(Str::random(10)),
            'published' => 1,
            'approved' => 1,
            'current_stock' => $qty,
            'min_qty' => 1,
            'discount' => 0,
            'discount_type' => 'amount',
            'shipping_type' => 'free',
            'shipping_cost' => 0,
            'digital' => 0,
        ], $attributes));

        ProductStock::forceCreate([
            'product_id' => $product->id,
            'variant' => '',
            'sku' => 'SKU-' . Str::random(6),
            'price' => $price,
            'qty' => $qty,
        ]);

        return $product->fresh();
    }

    protected function makeCartItem(User $user, Product $product, int $quantity = 1, array $attributes = []): Cart
    {
        return Cart::forceCreate(array_merge([
            'user_id' => $user->id,
            'owner_id' => $product->user_id,
            'product_id' => $product->id,
            'variation' => '',
            'price' => $product->unit_price,
            'tax' => 0,
            'shipping_cost' => 0,
            'shipping_type' => 'home_delivery',
            'discount' => 0,
            'quantity' => $quantity,
            'status' => 1,
        ], $attributes));
    }

    protected function makeOrder(User $customer, User $seller, array $attributes = []): Order
    {
        $combined = CombinedOrder::forceCreate([
            'user_id' => $customer->id,
            'shipping_address' => '{}',
            'grand_total' => $attributes['grand_total'] ?? 100,
        ]);

        $order = Order::forceCreate(array_merge([
            'combined_order_id' => $combined->id,
            'user_id' => $customer->id,
            'seller_id' => $seller->id,
            'shipping_address' => json_encode(['name' => 'Test', 'phone' => '000']),
            'shipping_type' => 'home_delivery',
            'payment_type' => 'cash_on_delivery',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
            'grand_total' => 100,
            'code' => 'TEST-' . Str::random(8),
            'date' => time(),
        ], $attributes));

        $product = $this->makeProduct($seller);
        OrderDetail::forceCreate([
            'order_id' => $order->id,
            'seller_id' => $seller->id,
            'product_id' => $product->id,
            'variation' => '',
            'price' => $order->grand_total,
            'tax' => 0,
            'shipping_cost' => 0,
            'quantity' => 1,
            'payment_status' => $order->payment_status,
            'delivery_status' => $order->delivery_status,
        ]);

        return $order->fresh();
    }
}
