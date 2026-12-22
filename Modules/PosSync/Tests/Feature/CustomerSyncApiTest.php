<?php

namespace Modules\PosSync\Tests\Feature;

use App\Models\Order;
use App\Models\ProductStock;
use Modules\PosSync\Models\SyncClient;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/** Phase 6: GET /customers/changes, PUT /customers, and linked customers on POS sales. */
class CustomerSyncApiTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;
    use SyncTestHelpers;

    private function allCustomers(SyncClient $client, string $secret): array
    {
        $ids = [];
        $cursor = null;
        for ($i = 0; $i < 500; $i++) {
            $json = $this->signedCall($client, $secret, 'GET', '/customers/changes', array_filter(['cursor' => $cursor, 'limit' => '100']))->assertOk()->json();
            foreach ($json['data']['customers'] as $c) {
                $ids[] = $c['id'];
            }
            $cursor = $json['meta']['next_cursor'];
            if (!$json['meta']['has_more']) {
                break;
            }
        }

        return $ids;
    }

    private function putCustomers(SyncClient $client, string $secret, array $items, bool $create = false)
    {
        return $this->signedCall($client, $secret, 'PUT', '/customers', [], json_encode(['items' => $items, 'create' => $create]));
    }

    public function test_admin_sees_customers_but_not_staff_or_walkin_users(): void
    {
        [$client, $secret] = $this->issueClient();
        $customer = $this->makeUser('customer', ['phone' => '01710000000', 'city' => 'Dhaka']);
        $seller = $this->makeUser('seller');
        $walkin = $this->makeUser('customer', ['email' => 'pos-walkin-1-abc@pos-sync.invalid']);

        $ids = $this->allCustomers($client, $secret);

        $this->assertContains($customer->id, $ids);
        $this->assertNotContains($seller->id, $ids);
        $this->assertNotContains($walkin->id, $ids);
    }

    public function test_seller_sees_only_its_own_buyers(): void
    {
        $seller = $this->makeUser('seller');
        [$client, $secret] = $this->issueClient($seller);
        $buyer = $this->makeUser('customer');
        $stranger = $this->makeUser('customer');
        $this->makeOrder($buyer, $seller);
        $this->makeOrder($stranger, $this->makeUser('seller'));

        $ids = $this->allCustomers($client, $secret);

        $this->assertSame([$buyer->id], $ids);
    }

    public function test_put_links_by_email_and_never_changes_the_account(): void
    {
        [$client, $secret] = $this->issueClient();
        $customer = $this->makeUser('customer', ['name' => 'Store Name', 'phone' => '0111']);
        $staff = $this->makeUser('seller');

        $results = $this->putCustomers($client, $secret, [
            ['ref' => 'contact:1', 'name' => 'POS Name', 'email' => strtoupper($customer->email), 'phone' => '0999'],
            ['ref' => 'contact:2', 'email' => $staff->email],
            ['ref' => 'contact:3', 'email' => 'nobody-' . Str::random(8) . '@example.test'],
            ['ref' => 'contact:4', 'email' => 'not-an-email'],
        ])->assertOk()->json('data.results');

        $this->assertTrue($results[0]['ok']);
        $this->assertSame($customer->id, $results[0]['ecom_id']);
        $this->assertSame('Store Name', $results[0]['customer']['name']);
        $this->assertSame('Store Name', $customer->fresh()->name);
        $this->assertSame('0111', $customer->fresh()->phone);
        $this->assertSame(['email_in_use', 'not_found', 'invalid'], array_column(array_column(array_slice($results, 1), 'error'), 'code'));
    }

    public function test_put_creates_accounts_only_when_asked(): void
    {
        [$client, $secret] = $this->issueClient();
        $email = 'new-' . Str::lower(Str::random(8)) . '@example.test';

        $result = $this->putCustomers($client, $secret, [['ref' => 'contact:9', 'name' => 'New Buyer', 'email' => $email, 'phone' => '0123', 'city' => 'Khulna']], true)
            ->json('data.results.0');

        $this->assertTrue($result['created']);
        $user = User::find($result['ecom_id']);
        $this->assertSame('customer', $user->user_type);
        $this->assertSame('Khulna', $user->city);
        $this->assertNull($user->email_verified_at);
    }

    public function test_pos_sale_of_a_linked_contact_is_booked_on_that_customer(): void
    {
        [$client, $secret] = $this->issueClient();
        $customer = $this->makeUser('customer');
        $product = $this->makeProduct($this->mainAdmin());
        $sku = ProductStock::where('product_id', $product->id)->value('sku');

        $sale = [
            'ref' => 'sale:' . Str::random(5), 'invoice_no' => 'INV-1', 'date' => now()->utc()->toIso8601ZuluString(), 'status' => 'final',
            'customer' => ['ecom_user_id' => $customer->id, 'name' => 'Different POS name', 'email' => null],
            'lines' => [['sku' => $sku, 'quantity' => 1, 'unit_price' => '10', 'unit_tax' => '0']],
            'totals' => ['discount' => '0', 'shipping' => '0', 'grand_total' => '10'],
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ];
        $orderId = $this->signedCall($client, $secret, 'PUT', '/sales', [], json_encode(['items' => [$sale]]))->json('data.results.0.ecom_id');

        $this->assertSame($customer->id, (int) Order::find($orderId)->user_id);
    }

    public function test_invalid_batch(): void
    {
        [$client, $secret] = $this->issueClient();

        $this->putCustomers($client, $secret, [])->assertStatus(422);
        $this->signedCall($client, $secret, 'GET', '/customers/changes', ['cursor' => '%%%'])->assertStatus(422);
    }
}
