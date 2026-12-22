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

/** Phase 3: PUT /stock (POS is stock master, open store orders are reserved). */
class StockSyncApiTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;
    use SyncTestHelpers;

    private function pushStock(SyncClient $client, string $secret, array $items, ?string $asOf = null)
    {
        $body = json_encode(['as_of' => $asOf ?? now()->utc()->toIso8601ZuluString(), 'items' => $items]);

        return $this->signedCall($client, $secret, 'PUT', '/stock', [], $body);
    }

    private function adminProduct(int $qty = 10): array
    {
        $product = $this->makeProduct($this->mainAdmin(), 100, $qty);
        $stock = ProductStock::where('product_id', $product->id)->first();
        $stock->sku = 'STK-' . Str::upper(Str::random(8));
        $stock->save();

        return [$product, $stock->fresh()];
    }

    /** A store order of $qty units of $product, placed at $at. */
    private function storeOrder(Product $product, int $qty, array $orderAttributes = [], string $detailStatus = 'pending'): Order
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->mainAdmin(), $orderAttributes);
        OrderDetail::forceCreate([
            'order_id' => $order->id,
            'seller_id' => $product->user_id,
            'product_id' => $product->id,
            'variation' => '',
            'price' => 100 * $qty,
            'tax' => 0,
            'shipping_cost' => 0,
            'quantity' => $qty,
            'delivery_status' => $detailStatus,
            'created_at' => $order->created_at,
            'updated_at' => $order->created_at,
        ]);

        return $order;
    }

    public function test_pos_quantity_is_written_as_absolute_stock(): void
    {
        [$client, $secret] = $this->issueClient();
        [$product, $stock] = $this->adminProduct(10);
        $updatedAt = (string) $stock->updated_at;

        $result = $this->pushStock($client, $secret, [['sku' => $stock->sku, 'qty' => 4.75]])->assertOk()->json('data.results.0');

        $this->assertTrue($result['ok']);
        $this->assertSame(4, $result['qty'], 'decimals are floored');
        $this->assertSame(10, $result['previous_qty']);
        $this->assertSame(4, (int) $stock->fresh()->qty);
        $this->assertSame($updatedAt, (string) $stock->fresh()->updated_at, 'stock writes must not touch updated_at');
        $this->assertNotNull($client->fresh()->stock_since);
    }

    public function test_negative_pos_stock_becomes_zero(): void
    {
        [$client, $secret] = $this->issueClient();
        [, $stock] = $this->adminProduct(5);

        $this->pushStock($client, $secret, [['sku' => $stock->sku, 'qty' => -3]])->assertOk();

        $this->assertSame(0, (int) $stock->fresh()->qty);
    }

    public function test_open_store_orders_are_reserved_until_acknowledged(): void
    {
        [$client, $secret] = $this->issueClient();
        [$product, $stock] = $this->adminProduct(10);
        $client->stock_since = now()->subDay();
        $client->save();

        $open = $this->storeOrder($product, 2);
        $this->storeOrder($product, 1, ['delivery_status' => 'cancelled']);           // cancelled order
        $this->storeOrder($product, 1, [], 'cancelled');                             // cancelled line
        $this->storeOrder($product, 4, ['order_from' => 'pos']);                     // already counted by the POS
        $this->storeOrder($product, 3, ['created_at' => now()->subDays(3)]);        // before stock sync started
        $acked = $this->storeOrder($product, 5);
        SyncOrderAck::forceCreate(['sync_client_id' => $client->id, 'order_id' => $acked->id, 'acked_at' => now()->subMinutes(10)]);

        $result = $this->pushStock($client, $secret, [['sku' => $stock->sku, 'qty' => 10]])->json('data.results.0');
        $this->assertSame(2, $result['reserved']);
        $this->assertSame(8, $result['qty']);

        // Once the POS imported the open order (and lowered its own stock), nothing is held back.
        SyncOrderAck::acknowledge($client, $open->id, 'pos-sale-1');
        $result = $this->pushStock($client, $secret, [['sku' => $stock->sku, 'qty' => 8]])->json('data.results.0');
        $this->assertSame(0, $result['reserved']);
        $this->assertSame(8, (int) $stock->fresh()->qty);
    }

    public function test_ack_after_the_pos_read_its_stock_still_reserves(): void
    {
        [$client, $secret] = $this->issueClient();
        [$product, $stock] = $this->adminProduct(10);
        $client->stock_since = now()->subDay();
        $client->save();

        $order = $this->storeOrder($product, 3);
        SyncOrderAck::forceCreate(['sync_client_id' => $client->id, 'order_id' => $order->id, 'acked_at' => now()]);

        // The POS read 10 before it imported the order: the 3 units are still held back.
        $result = $this->pushStock($client, $secret, [['sku' => $stock->sku, 'qty' => 10]], now()->subMinute()->utc()->toIso8601ZuluString())->json('data.results.0');

        $this->assertSame(3, $result['reserved']);
        $this->assertSame(7, $result['qty']);
    }

    public function test_skus_of_other_owners_and_unknown_skus_are_refused(): void
    {
        [$client, $secret] = $this->issueClient();
        $seller = $this->makeUser('seller');
        $sellerProduct = $this->makeProduct($seller, 50, 9);
        $sellerStock = ProductStock::where('product_id', $sellerProduct->id)->first();

        $results = $this->pushStock($client, $secret, [
            ['sku' => $sellerStock->sku, 'qty' => 1],
            ['sku' => 'NOPE-' . Str::random(6), 'qty' => 1],
            ['sku' => '', 'qty' => 1],
            ['sku' => 'X', 'qty' => 'many'],
        ])->assertOk()->json('data.results');

        $this->assertSame(['unknown_sku', 'unknown_sku', 'invalid', 'invalid'], array_column(array_column($results, 'error'), 'code'));
        $this->assertSame(9, (int) $sellerStock->fresh()->qty);
    }

    public function test_seller_client_updates_only_its_own_stock(): void
    {
        $seller = $this->makeUser('seller');
        [$client, $secret] = $this->issueClient($seller);
        $product = $this->makeProduct($seller, 50, 9);
        $stock = ProductStock::where('product_id', $product->id)->first();

        $result = $this->pushStock($client, $secret, [['sku' => $stock->sku, 'qty' => 2]])->json('data.results.0');

        $this->assertTrue($result['ok']);
        $this->assertSame(2, (int) $stock->fresh()->qty);
    }

    public function test_invalid_requests(): void
    {
        [$client, $secret] = $this->issueClient();

        $this->pushStock($client, $secret, [])->assertStatus(422);
        $this->signedCall($client, $secret, 'PUT', '/stock', [], json_encode(['items' => [['sku' => 'A', 'qty' => 1]]]))->assertStatus(422);
        $this->pushStock($client, $secret, [['sku' => 'A', 'qty' => 1]], now()->addHour()->utc()->toIso8601ZuluString())->assertStatus(422);
        $this->pushStock($client, $secret, array_fill(0, 501, ['sku' => 'A', 'qty' => 1]))->assertStatus(422);
    }
}
