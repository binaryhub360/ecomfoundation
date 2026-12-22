<?php

namespace Modules\PosSync\Tests\Feature;

use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\ProductStock;
use Modules\PosSync\Models\SyncClient;
use Modules\PosSync\Models\SyncOutbox;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/** Phase 5: PUT /sales (POS sales become store orders, no stock change, no commission). */
class PosSaleSyncApiTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;
    use SyncTestHelpers;

    private function putSales(SyncClient $client, string $secret, array $items)
    {
        return $this->signedCall($client, $secret, 'PUT', '/sales', [], json_encode(['items' => $items]));
    }

    private function sale(string $sku, array $overrides = []): array
    {
        return array_replace_recursive([
            'ref' => 'sale:' . Str::random(6),
            'invoice_no' => 'INV-' . Str::random(5),
            'date' => now()->subHour()->utc()->toIso8601ZuluString(),
            'status' => 'final',
            'customer' => ['name' => 'Walk-In Customer', 'email' => null, 'phone' => null],
            'lines' => [['sku' => $sku, 'quantity' => 2, 'unit_price' => '100.00', 'unit_tax' => '5.00']],
            'totals' => ['discount' => '10.00', 'shipping' => '0.00', 'grand_total' => '200.00'],
            'payment_status' => 'paid',
            'payment_method' => 'cash',
        ], $overrides);
    }

    private function adminSku(int $qty = 10): array
    {
        $product = $this->makeProduct($this->mainAdmin(), 100, $qty);
        $stock = ProductStock::where('product_id', $product->id)->first();

        return [$product, $stock];
    }

    public function test_sale_becomes_a_delivered_pos_order_without_stock_change_or_commission(): void
    {
        [$client, $secret] = $this->issueClient();
        [$product, $stock] = $this->adminSku(10);

        $result = $this->putSales($client, $secret, [$this->sale($stock->sku)])->assertOk()->json('data.results.0');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertTrue($result['created']);
        $order = Order::find($result['ecom_id']);
        $this->assertSame('pos', $order->order_from);
        $this->assertSame('delivered', $order->delivery_status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('pos_cash', $order->payment_type);
        $this->assertSame((int) $this->mainAdmin()->id, (int) $order->seller_id);
        $this->assertSame(1, (int) $order->commission_calculated);
        $this->assertEquals(200.00, $order->grand_total);
        $this->assertEquals(10.00, $order->coupon_discount);

        $detail = OrderDetail::where('order_id', $order->id)->sole();
        $this->assertSame($product->id, (int) $detail->product_id);
        $this->assertEquals(200.00, $detail->price);
        $this->assertEquals(10.00, $detail->tax);
        $this->assertSame(2, (int) $detail->quantity);

        $this->assertSame(10, (int) $stock->fresh()->qty, 'POS sales never change store stock');

        // Booked on the client's walk-in user; the order page has every address key it reads.
        $walkin = User::find($client->fresh()->walkin_user_id);
        $this->assertSame($walkin->id, (int) $order->user_id);
        $this->assertSame(1, (int) $walkin->banned);
        $address = json_decode($order->shipping_address, true);
        foreach (['name', 'email', 'phone', 'address', 'city', 'postal_code', 'country'] as $key) {
            $this->assertArrayHasKey($key, $address);
        }

        // No ping back to the POS for its own sale.
        $this->assertFalse(SyncOutbox::where('entity', 'order')->where('entity_id', $order->id)->exists());
    }

    public function test_known_customer_email_is_used_and_resend_updates_the_same_order(): void
    {
        [$client, $secret] = $this->issueClient();
        [, $stock] = $this->adminSku();
        [, $stock2] = $this->adminSku();
        $customer = $this->makeUser('customer');

        $sale = $this->sale($stock->sku, ['customer' => ['name' => 'Karim', 'email' => $customer->email, 'phone' => '0170']]);
        $first = $this->putSales($client, $secret, [$sale])->json('data.results.0');
        $this->assertSame($customer->id, (int) Order::find($first['ecom_id'])->user_id);

        // Unchanged resend: nothing written.
        $again = $this->putSales($client, $secret, [$sale])->json('data.results.0');
        $this->assertTrue($again['unchanged']);
        $this->assertSame($first['ecom_id'], $again['ecom_id']);

        // Edited sale: lines replaced, same order.
        $sale['lines'][] = ['sku' => $stock2->sku, 'quantity' => 1, 'unit_price' => '50.00', 'unit_tax' => '0'];
        $sale['totals']['grand_total'] = '250.00';
        $edited = $this->putSales($client, $secret, [$sale])->json('data.results.0');
        $this->assertFalse($edited['created']);
        $this->assertSame($first['ecom_id'], $edited['ecom_id']);
        $this->assertSame(2, OrderDetail::where('order_id', $first['ecom_id'])->count());
        $this->assertEquals(250.00, Order::find($first['ecom_id'])->grand_total);

        // Cancelled (deleted or made draft in the POS).
        $sale['status'] = 'cancelled';
        $this->putSales($client, $secret, [$sale])->assertOk();
        $this->assertSame('cancelled', Order::find($first['ecom_id'])->delivery_status);
        $this->assertSame(['cancelled'], OrderDetail::where('order_id', $first['ecom_id'])->pluck('delivery_status')->unique()->values()->all());
    }

    public function test_items_without_store_product_are_left_out_and_reported(): void
    {
        [$client, $secret] = $this->issueClient();
        [, $stock] = $this->adminSku();
        $seller = $this->makeUser('seller');
        $sellerProduct = $this->makeProduct($seller);
        $sellerSku = ProductStock::where('product_id', $sellerProduct->id)->value('sku');

        $sale = $this->sale($stock->sku);
        $sale['lines'][] = ['sku' => 'UNKNOWN-1', 'quantity' => 1, 'unit_price' => '5', 'unit_tax' => '0'];
        $sale['lines'][] = ['sku' => $sellerSku, 'quantity' => 1, 'unit_price' => '5', 'unit_tax' => '0'];

        $result = $this->putSales($client, $secret, [$sale, $this->sale('UNKNOWN-2')])->json('data.results');

        $this->assertTrue($result[0]['ok']);
        $this->assertEqualsCanonicalizing(['UNKNOWN-1', $sellerSku], $result[0]['skipped_lines']);
        $this->assertSame(1, OrderDetail::where('order_id', $result[0]['ecom_id'])->count());
        $this->assertStringContainsString('UNKNOWN-1', Order::find($result[0]['ecom_id'])->order_note);

        $this->assertFalse($result[1]['ok']);
        $this->assertSame('no_store_products', $result[1]['error']['code']);
    }

    public function test_seller_client_books_sales_on_its_own_products(): void
    {
        $seller = $this->makeUser('seller');
        [$client, $secret] = $this->issueClient($seller);
        $product = $this->makeProduct($seller);
        $sku = ProductStock::where('product_id', $product->id)->value('sku');

        $result = $this->putSales($client, $secret, [$this->sale($sku)])->json('data.results.0');

        $this->assertTrue($result['ok']);
        $this->assertSame($seller->id, (int) Order::find($result['ecom_id'])->seller_id);
    }

    public function test_deleted_pos_sale_cancels_its_order_only_for_the_same_client(): void
    {
        [$client, $secret] = $this->issueClient();
        [$other, $otherSecret] = $this->issueClient();
        [, $stock] = $this->adminSku();
        $sale = $this->sale($stock->sku);
        $orderId = $this->putSales($client, $secret, [$sale])->json('data.results.0.ecom_id');

        // Another client cannot cancel it with the same ref.
        $foreign = $this->signedCall($other, $otherSecret, 'POST', '/sales/cancel', [], json_encode(['refs' => [$sale['ref']]]))->json('data.results.0');
        $this->assertSame('not_found', $foreign['error']['code']);
        $this->assertSame('delivered', Order::find($orderId)->delivery_status);

        $own = $this->signedCall($client, $secret, 'POST', '/sales/cancel', [], json_encode(['refs' => [$sale['ref'], 'sale:0']]))->assertOk()->json('data.results');
        $this->assertTrue($own[0]['ok']);
        $this->assertSame('not_found', $own[1]['error']['code']);
        $this->assertSame('cancelled', Order::find($orderId)->delivery_status);
    }

    public function test_invalid_items_and_requests(): void
    {
        [$client, $secret] = $this->issueClient();
        [, $stock] = $this->adminSku();

        $noLines = $this->sale($stock->sku);
        $noLines['lines'] = [];

        $results = $this->putSales($client, $secret, [
            $this->sale($stock->sku, ['status' => 'draft']),
            $noLines,
            $this->sale($stock->sku, ['lines' => [['sku' => $stock->sku, 'quantity' => 0, 'unit_price' => '1', 'unit_tax' => '0']]]),
        ])->assertOk()->json('data.results');
        $this->assertSame(['invalid', 'invalid', 'invalid'], array_column(array_column($results, 'error'), 'code'));

        $this->putSales($client, $secret, [])->assertStatus(422);
    }
}
