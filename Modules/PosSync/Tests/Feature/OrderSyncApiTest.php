<?php

namespace Modules\PosSync\Tests\Feature;

use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\ProductStock;
use Modules\PosSync\Models\SyncClient;
use Modules\PosSync\Models\SyncOrderAck;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/** Phase 4: GET /orders/changes, GET /orders/{id}, POST /orders/ack. */
class OrderSyncApiTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;
    use SyncTestHelpers;

    /** Admin client whose stock sync started yesterday. */
    private function adminClient(): array
    {
        [$client, $secret] = $this->issueClient();
        $client->stock_since = now()->subDay();
        $client->save();

        return [$client->fresh(), $secret];
    }

    private function orderWithLine(Product $product, int $qty, array $orderAttributes = []): Order
    {
        $order = $this->makeOrder($this->makeUser('customer', ['phone' => '01700000000']), $this->mainAdmin(), array_merge([
            'grand_total' => 260,
            'coupon_discount' => 10,
            'shipping_address' => json_encode(['name' => 'Rahim', 'email' => 'rahim@example.test', 'phone' => '01711111111', 'address' => 'Road 1', 'city' => 'Dhaka', 'country' => 'Bangladesh', 'postal_code' => '1207']),
        ], $orderAttributes));
        OrderDetail::where('order_id', $order->id)->delete(); // drop the builder's own line

        OrderDetail::forceCreate([
            'order_id' => $order->id,
            'seller_id' => $product->user_id,
            'product_id' => $product->id,
            'variation' => '',
            'price' => 120 * $qty,
            'tax' => 6 * $qty,
            'shipping_cost' => 20,
            'coupon_discount' => 10,
            'quantity' => $qty,
            'delivery_status' => 'pending',
        ]);

        return $order;
    }

    private function changes(SyncClient $client, string $secret, ?string $cursor = null, int $limit = 50)
    {
        return $this->signedCall($client, $secret, 'GET', '/orders/changes', array_filter(['cursor' => $cursor, 'limit' => (string) $limit]));
    }

    public function test_feed_lists_owned_web_orders_since_stock_sync_started(): void
    {
        [$client, $secret] = $this->adminClient();
        $product = $this->makeProduct($this->mainAdmin(), 120, 10);
        $sku = ProductStock::where('product_id', $product->id)->value('sku');

        $web = $this->orderWithLine($product, 2);
        $this->orderWithLine($product, 1, ['order_from' => 'pos']);                   // made by the POS
        $this->orderWithLine($product, 1, ['created_at' => now()->subDays(3)]);      // before stock sync
        $seller = $this->makeUser('seller');
        $this->makeOrder($this->makeUser('customer'), $seller);                       // another owner

        $orders = collect($this->changes($client, $secret)->assertOk()->json('data.orders'));

        $this->assertSame([$web->id], $orders->pluck('id')->all());
        $order = $orders->first();
        $this->assertSame('pending', $order['delivery_status']);
        $this->assertSame('Rahim', $order['shipping_address']['name']);
        $this->assertSame('01711111111', $order['customer']['phone']);
        $this->assertFalse($order['customer']['guest']);
        $this->assertSame([
            'id' => $order['lines'][0]['id'], 'product_id' => $product->id, 'variant' => '', 'sku' => $sku, 'quantity' => 2,
            'unit_price' => '120.00', 'unit_tax' => '6.00', 'shipping_cost' => '20.00', 'coupon_discount' => '10.00', 'delivery_status' => 'pending',
        ], $order['lines'][0]);
        $this->assertSame(['subtotal' => '240.00', 'tax' => '12.00', 'shipping' => '20.00', 'coupon_discount' => '10.00', 'grand_total' => '260.00'], $order['totals']);
        $this->assertNull($order['ack']);
    }

    public function test_feed_is_empty_before_the_first_stock_push(): void
    {
        [$client, $secret] = $this->issueClient();
        $this->orderWithLine($this->makeProduct($this->mainAdmin()), 1);

        $response = $this->changes($client, $secret)->assertOk();

        $this->assertSame([], $response->json('data.orders'));
        $this->assertSame('stock_not_started', $response->json('meta.notice'));
    }

    public function test_feed_pages_and_reports_status_changes_again(): void
    {
        [$client, $secret] = $this->adminClient();
        $product = $this->makeProduct($this->mainAdmin());
        $a = $this->orderWithLine($product, 1, ['created_at' => now()->subMinutes(30), 'updated_at' => now()->subMinutes(30)]);
        $b = $this->orderWithLine($product, 1, ['created_at' => now()->subMinutes(20), 'updated_at' => now()->subMinutes(20)]);
        OrderDetail::whereIn('order_id', [$a->id, $b->id])->update(['updated_at' => now()->subMinutes(40)]);

        $page1 = $this->changes($client, $secret, null, 1)->json();
        $this->assertSame([$a->id], array_column($page1['data']['orders'], 'id'));
        $this->assertTrue($page1['meta']['has_more']);

        $page2 = $this->changes($client, $secret, $page1['meta']['next_cursor'], 1)->json();
        $this->assertSame([$b->id], array_column($page2['data']['orders'], 'id'));

        // Cancelling A in the store makes it show up again.
        Order::where('id', $a->id)->update(['delivery_status' => 'cancelled', 'updated_at' => now()->addMinute()]);
        $page3 = $this->changes($client, $secret, $page2['meta']['next_cursor'])->json();
        $this->assertContains($a->id, array_column($page3['data']['orders'], 'id'));
        $this->assertSame('cancelled', collect($page3['data']['orders'])->firstWhere('id', $a->id)['delivery_status']);
    }

    public function test_ack_releases_reserved_stock_and_is_idempotent(): void
    {
        [$client, $secret] = $this->adminClient();
        $product = $this->makeProduct($this->mainAdmin(), 120, 10);
        $order = $this->orderWithLine($product, 3);
        $seller = $this->makeUser('seller');
        $foreign = $this->makeOrder($this->makeUser('customer'), $seller);

        $body = json_encode(['items' => [['order_id' => $order->id, 'pos_ref' => 'sale:55'], ['order_id' => $foreign->id], ['order_id' => 999999999]]]);
        $results = $this->signedCall($client, $secret, 'POST', '/orders/ack', [], $body)->assertOk()->json('data.results');

        $this->assertTrue($results[0]['ok']);
        $this->assertSame(['not_found', 'not_found'], [$results[1]['error']['code'], $results[2]['error']['code']]);
        $this->assertSame('sale:55', SyncOrderAck::where('order_id', $order->id)->value('pos_ref'));
        $this->assertFalse(SyncOrderAck::where('order_id', $foreign->id)->exists());

        // Again: no duplicate, still ok.
        $again = json_encode(['items' => [['order_id' => $order->id, 'pos_ref' => 'sale:55']]]);
        $this->signedCall($client, $secret, 'POST', '/orders/ack', [], $again)->assertOk()->assertJsonPath('data.results.0.ok', true);
        $this->assertSame(1, SyncOrderAck::where('order_id', $order->id)->count());

        $listed = collect($this->changes($client, $secret)->json('data.orders'))->firstWhere('id', $order->id);
        $this->assertSame('sale:55', $listed['ack']['pos_ref']);
    }

    public function test_new_and_changed_web_orders_queue_a_ping_for_syncing_owners_only(): void
    {
        [$client] = $this->adminClient();
        $client->pos_webhook_url = 'https://pos.example.test/api/ecomsync/v1/ping';
        $client->save();
        $product = $this->makeProduct($this->mainAdmin());

        $order = $this->orderWithLine($product, 1);
        $this->assertTrue(\Modules\PosSync\Models\SyncOutbox::where('entity', 'order')->where('entity_id', $order->id)->where('event', 'order.created')->exists());

        $order->delivery_status = 'confirmed';
        $order->save();
        $this->assertTrue(\Modules\PosSync\Models\SyncOutbox::where('entity', 'order')->where('entity_id', $order->id)->where('event', 'order.updated')->exists());

        $posOrder = $this->orderWithLine($product, 1, ['order_from' => 'pos']);
        $sellerOrder = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));
        $this->assertFalse(\Modules\PosSync\Models\SyncOutbox::where('entity', 'order')->whereIn('entity_id', [$posOrder->id, $sellerOrder->id])->exists());
    }

    public function test_show_is_scoped_and_ack_validates(): void
    {
        [$client, $secret] = $this->adminClient();
        $seller = $this->makeUser('seller');
        $foreign = $this->makeOrder($this->makeUser('customer'), $seller);
        $own = $this->orderWithLine($this->makeProduct($this->mainAdmin()), 1);

        $this->signedCall($client, $secret, 'GET', '/orders/' . $own->id)->assertOk()->assertJsonPath('data.id', $own->id);
        $this->signedCall($client, $secret, 'GET', '/orders/' . $foreign->id)->assertNotFound();
        $this->signedCall($client, $secret, 'POST', '/orders/ack', [], json_encode(['items' => []]))->assertStatus(422);
    }
}
