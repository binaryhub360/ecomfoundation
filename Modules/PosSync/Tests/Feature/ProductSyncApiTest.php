<?php

namespace Modules\PosSync\Tests\Feature;

use App\Models\Attribute;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Tax;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/** Phase 2 store endpoints: reference data, product changes feed and upsert. */
class ProductSyncApiTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;
    use SyncTestHelpers;

    private function categoryId(): int
    {
        return (int) (Category::value('id') ?? Category::forceCreate(['name' => 'Sync test', 'parent_id' => 0, 'level' => 0, 'slug' => 'sync-test'])->id);
    }

    private function putItems($client, string $secret, array $items)
    {
        $body = json_encode(['items' => $items]);

        return $this->signedCall($client, $secret, 'PUT', '/products', [], $body);
    }

    private function item(array $overrides = []): array
    {
        return array_merge([
            'ref' => 'pos:1',
            'name' => 'Synced shirt ' . Str::random(4),
            'unit_price' => '120.00',
            'purchase_price' => '80.00',
            'category_id' => $this->categoryId(),
            'description' => '<p>From POS</p>',
            'variation' => null,
            'variants' => [['sku' => 'SYNC-' . Str::upper(Str::random(8)), 'price' => '120.00', 'initial_qty' => 7]],
        ], $overrides);
    }

    public function test_reference_lists_store_master_data(): void
    {
        [$client, $secret] = $this->issueClient();
        $attribute = Attribute::forceCreate(['name' => 'SyncSize' . Str::random(3)]);

        $response = $this->signedCall($client, $secret, 'GET', '/reference')->assertOk();

        foreach (['categories', 'brands', 'units', 'taxes', 'attributes', 'colors'] as $key) {
            $response->assertJsonStructure(['data' => [$key]]);
        }
        $this->assertContains($attribute->id, collect($response->json('data.attributes'))->pluck('id')->all());
    }

    public function test_admin_creates_simple_product_with_initial_stock_and_tax(): void
    {
        [$client, $secret] = $this->issueClient();
        $tax = Tax::forceCreate(['name' => 'VAT ' . Str::random(3), 'tax_status' => 1]);
        $item = $this->item(['tax' => ['tax_id' => $tax->id, 'rate' => '15']]);

        $result = $this->putItems($client, $secret, [$item])->assertOk()->json('data.results.0');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertTrue($result['created']);
        $product = Product::findOrFail($result['ecom_id']);
        $this->assertSame('admin', $product->added_by);
        $this->assertSame((int) $this->mainAdmin()->id, (int) $product->user_id);
        $this->assertSame(1, (int) $product->approved);
        $this->assertSame(120.0, (float) $product->unit_price);
        $this->assertSame('<p>From POS</p>', $product->description);
        $this->assertTrue($product->categories()->whereKey($item['category_id'])->exists());
        $this->assertSame(1, $product->product_translations()->count());

        $stock = $product->stocks()->sole();
        $this->assertSame('', $stock->variant);
        $this->assertSame($item['variants'][0]['sku'], $stock->sku);
        $this->assertSame(7, (int) $stock->qty);

        $this->assertSame([[(int) $tax->id, 15.0, 'percent']], $product->taxes()->get()->map(fn ($t) => [(int) $t->tax_id, (float) $t->tax, $t->tax_type])->all());
        $this->assertSame($item['variants'][0]['sku'], $result['variants'][0]['sku']);
        $this->assertSame((int) $stock->id, $result['variants'][0]['stock_id']);
    }

    public function test_update_keeps_variant_rows_and_their_stock(): void
    {
        [$client, $secret] = $this->issueClient();
        $item = $this->item();
        $created = $this->putItems($client, $secret, [$item])->json('data.results.0');
        $stockId = $created['variants'][0]['stock_id'];

        $item['ecom_id'] = $created['ecom_id'];
        $item['name'] = 'Renamed in POS';
        $item['variants'][0]['price'] = '150.00';
        $item['variants'][0]['initial_qty'] = 999; // ignored on update
        $item['description'] = 'ignored on update';

        $result = $this->putItems($client, $secret, [$item])->json('data.results.0');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertFalse($result['created']);
        $stock = ProductStock::findOrFail($stockId);
        $this->assertSame(150.0, (float) $stock->price);
        $this->assertSame(7, (int) $stock->qty);
        $product = Product::findOrFail($created['ecom_id']);
        $this->assertSame('Renamed in POS', $product->name);
        $this->assertSame('<p>From POS</p>', $product->description);
    }

    public function test_unlinked_item_is_linked_to_existing_product_by_sku(): void
    {
        $admin = $this->mainAdmin();
        $existing = $this->makeProduct($admin);
        $sku = $existing->stocks()->value('sku');
        [$client, $secret] = $this->issueClient($admin);

        $result = $this->putItems($client, $secret, [$this->item(['variants' => [['sku' => $sku, 'price' => '99.00']]])])->json('data.results.0');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertFalse($result['created']);
        $this->assertSame((int) $existing->id, $result['ecom_id']);
    }

    public function test_sku_of_another_owner_is_refused(): void
    {
        $other = $this->makeProduct($this->makeUser('seller'));
        $sku = $other->stocks()->value('sku');
        [$client, $secret] = $this->issueClient();

        $result = $this->putItems($client, $secret, [$this->item(['variants' => [['sku' => $sku, 'price' => '10']]])])->json('data.results.0');

        $this->assertFalse($result['ok']);
        $this->assertSame('sku_conflict', $result['error']['code']);
    }

    public function test_seller_cannot_touch_admin_product(): void
    {
        $adminProduct = $this->makeProduct($this->mainAdmin());
        [$client, $secret] = $this->issueClient($this->makeUser('seller'));

        $result = $this->putItems($client, $secret, [$this->item(['ecom_id' => $adminProduct->id])])->json('data.results.0');
        $this->assertSame('not_found', $result['error']['code']);

        $this->signedCall($client, $secret, 'GET', '/products/' . $adminProduct->id)->assertNotFound();
        $this->signedCall($client, $secret, 'DELETE', '/products/' . $adminProduct->id)->assertNotFound();
        $this->assertSame(1, (int) $adminProduct->fresh()->published);
    }

    public function test_seller_product_is_auto_approved_and_owned_by_seller(): void
    {
        $seller = $this->makeUser('seller');
        [$client, $secret] = $this->issueClient($seller);

        $result = $this->putItems($client, $secret, [$this->item()])->json('data.results.0');

        $product = Product::findOrFail($result['ecom_id']);
        $this->assertSame('seller', $product->added_by);
        $this->assertSame((int) $seller->id, (int) $product->user_id);
        $this->assertSame(1, (int) $product->approved);
    }

    public function test_variable_product_with_attribute(): void
    {
        [$client, $secret] = $this->issueClient();
        $name = 'SyncSize' . Str::random(4);
        $skus = ['V-' . Str::random(6), 'V-' . Str::random(6)];

        $result = $this->putItems($client, $secret, [$this->item([
            'variation' => ['kind' => 'attribute', 'name' => $name],
            'variants' => [
                ['sku' => $skus[0], 'price' => '100', 'value' => 'Extra Large'],
                ['sku' => $skus[1], 'price' => '90', 'value' => 'M'],
            ],
        ])])->json('data.results.0');

        $this->assertTrue($result['ok'], json_encode($result));
        $product = Product::findOrFail($result['ecom_id']);
        $attribute = Attribute::where('name', $name)->firstOrFail();
        $this->assertSame(1, (int) $product->variant_product);
        $this->assertSame(90.0, (float) $product->unit_price);
        $this->assertSame([(string) $attribute->id], json_decode($product->attributes, true));
        $this->assertSame([['attribute_id' => (string) $attribute->id, 'values' => ['Extra Large', 'M']]], json_decode($product->choice_options, true));
        $this->assertEqualsCanonicalizing(['ExtraLarge', 'M'], $product->stocks()->pluck('variant')->all());
    }

    public function test_seller_cannot_create_new_attribute(): void
    {
        [$client, $secret] = $this->issueClient($this->makeUser('seller'));

        $result = $this->putItems($client, $secret, [$this->item([
            'variation' => ['kind' => 'attribute', 'name' => 'NoSuchAttr' . Str::random(6)],
            'variants' => [['sku' => 'S-' . Str::random(6), 'price' => '1', 'value' => 'A']],
        ])])->json('data.results.0');

        $this->assertSame('unknown_attribute', $result['error']['code']);
    }

    public function test_invalid_items_are_reported_per_item(): void
    {
        [$client, $secret] = $this->issueClient();

        $results = $this->putItems($client, $secret, [
            $this->item(['ref' => 'a', 'category_id' => 99999999]),
            $this->item(['ref' => 'b', 'variants' => [['sku' => '', 'price' => '1']]]),
            $this->item(['ref' => 'c']),
        ])->json('data.results');

        $this->assertSame(['unknown_category', 'missing_sku'], [$results[0]['error']['code'], $results[1]['error']['code']]);
        $this->assertTrue($results[2]['ok']);
    }

    public function test_changes_feed_pages_own_products_and_reports_deletes(): void
    {
        $seller = $this->makeUser('seller');
        $mine = [$this->makeProduct($seller), $this->makeProduct($seller), $this->makeProduct($seller)];
        $foreign = $this->makeProduct($this->makeUser('seller'));
        [$client, $secret] = $this->issueClient($seller);

        $seen = [];
        $cursor = '';
        for ($page = 0; $page < 5; $page++) {
            $response = $this->signedCall($client, $secret, 'GET', '/products/changes', array_filter(['limit' => '2', 'cursor' => $cursor]))->assertOk();
            foreach ($response->json('data.products') as $product) {
                $seen[] = $product['id'];
            }
            $cursor = $response->json('meta.next_cursor');
            if (!$response->json('meta.has_more')) {
                break;
            }
        }

        foreach ($mine as $product) {
            $this->assertContains($product->id, $seen);
        }
        $this->assertNotContains($foreign->id, $seen);

        Product::destroy($mine[0]->id);
        $deleted = $this->signedCall($client, $secret, 'GET', '/products/changes', ['cursor' => $cursor])->json('data.deleted');
        $this->assertContains($mine[0]->id, collect($deleted)->pluck('id')->all());
    }

    public function test_payload_shape(): void
    {
        $admin = $this->mainAdmin();
        $product = $this->makeProduct($admin, 55.5, 3);
        [$client, $secret] = $this->issueClient($admin);

        $data = $this->signedCall($client, $secret, 'GET', '/products/' . $product->id)->assertOk()->json('data');

        $this->assertSame($product->id, $data['id']);
        $this->assertSame('55.50', $data['unit_price']);
        $this->assertSame(['type' => 'admin', 'id' => (int) $admin->id], $data['owner']);
        $this->assertFalse($data['variant_product']);
        $this->assertNull($data['variation']);
        $this->assertSame(3, $data['variants'][0]['qty']);
        $this->assertMatchesRegularExpression('/Z$/', $data['updated_at']);
    }

    public function test_delete_only_unpublishes(): void
    {
        $admin = $this->mainAdmin();
        $product = $this->makeProduct($admin);
        [$client, $secret] = $this->issueClient($admin);

        $this->signedCall($client, $secret, 'DELETE', '/products/' . $product->id)->assertOk();

        $this->assertSame(0, (int) $product->fresh()->published);
    }
}
