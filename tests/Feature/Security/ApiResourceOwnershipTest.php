<?php

namespace Tests\Feature\Security;

use App\Models\Conversation;
use App\Models\Coupon;
use App\Models\Message;
use App\Models\Upload;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/**
 * SEC-21/22/23/24/27: remaining API endpoints that acted on any record id.
 * Assertions are on database state, so they hold whether a request is
 * rejected by validation or by the ownership check.
 */
class ApiResourceOwnershipTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;

    public function test_seller_cannot_update_another_sellers_product(): void
    {
        $product = $this->makeProduct($this->makeUser('seller'), 100);
        Sanctum::actingAs($this->makeUser('seller'));

        $this->postJson('/api/v2/seller/products/update/' . $product->id, [
            'name' => 'Hijacked', 'unit_price' => 1, 'category_id' => 1, 'category_ids' => [1],
            'unit' => 'pc', 'min_qty' => 1, 'lang' => 'en', 'current_stock' => 1,
        ], $this->apiHeaders());

        $this->assertEquals(100, (float) $product->fresh()->unit_price);
        $this->assertNotSame('Hijacked', $product->fresh()->name);
    }

    public function test_seller_cannot_delete_another_sellers_digital_product(): void
    {
        $product = $this->makeProduct($this->makeUser('seller'), 50, 1, ['digital' => 1]);
        Sanctum::actingAs($this->makeUser('seller'));

        $this->getJson('/api/v2/seller/digital-products/destroy/' . $product->id, $this->apiHeaders())->assertNotFound();

        $this->assertNotNull($product->fresh());
    }

    public function test_seller_cannot_edit_admin_coupon(): void
    {
        $admin = $this->makeUser('admin');
        $coupon = Coupon::forceCreate([
            'user_id' => $admin->id, 'type' => 'cart_base', 'code' => 'ADMIN10', 'details' => '{}',
            'discount' => 10, 'discount_type' => 'percent', 'start_date' => time(), 'end_date' => time() + 86400,
        ]);
        Sanctum::actingAs($this->makeUser('seller'));

        $this->postJson('/api/v2/seller/coupon/update/' . $coupon->id, [
            'type' => 'cart_base', 'code' => 'ADMIN10', 'discount' => 100, 'discount_type' => 'percent',
            'min_buy' => 0, 'max_discount' => 100000, 'date_range' => now()->format('m/d/Y') . ' - ' . now()->addDay()->format('m/d/Y'),
        ], $this->apiHeaders());

        $this->assertEquals(10, (float) $coupon->fresh()->discount);
    }

    public function test_users_cannot_delete_or_list_other_users_uploads(): void
    {
        $owner = $this->makeUser('customer');
        $upload = Upload::forceCreate(['user_id' => $owner->id, 'file_original_name' => 'x', 'file_name' => 'uploads/all/none.png', 'extension' => 'png', 'type' => 'image', 'file_size' => 1]);

        Sanctum::actingAs($this->makeUser('seller'));
        $this->getJson('/api/v2/file/delete/' . $upload->id, $this->apiHeaders());
        $this->assertNotNull($upload->fresh());

        Sanctum::actingAs($this->makeUser('customer'));
        $ids = collect($this->getJson('/api/v2/file-all', $this->apiHeaders())->json('data'))->pluck('id');
        $this->assertNotContains($upload->id, $ids->all());
    }

    public function test_cannot_read_or_post_into_other_peoples_conversations(): void
    {
        $sender = $this->makeUser('customer');
        $receiver = $this->makeUser('seller');
        $conversation = Conversation::forceCreate(['sender_id' => $sender->id, 'receiver_id' => $receiver->id, 'title' => 'private']);
        Message::forceCreate(['conversation_id' => $conversation->id, 'user_id' => $sender->id, 'message' => 'secret']);
        Sanctum::actingAs($this->makeUser('customer'));

        $this->getJson('/api/v2/chat/messages/' . $conversation->id, $this->apiHeaders())->assertNotFound();
        $this->postJson('/api/v2/chat/insert-message', ['conversation_id' => $conversation->id, 'message' => 'spam'], $this->apiHeaders())
            ->assertNotFound();

        $this->assertSame(1, Message::where('conversation_id', $conversation->id)->count());
    }

    public function test_invoice_download_is_owner_only(): void
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));
        Sanctum::actingAs($this->makeUser('customer'));

        $this->getJson('/api/v2/invoice/download/' . $order->id, $this->apiHeaders())->assertNotFound();
    }

    public function test_offline_payment_requires_owner_token(): void
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));

        $this->postJson('/api/v2/offline/payment/submit', ['order_id' => $order->id, 'payment_option' => 'x'], $this->apiHeaders())
            ->assertUnauthorized();

        Sanctum::actingAs($this->makeUser('customer'));
        $this->postJson('/api/v2/offline/payment/submit', ['order_id' => $order->id, 'payment_option' => 'x'], $this->apiHeaders())
            ->assertNotFound();

        $this->assertSame('cash_on_delivery', $order->fresh()->payment_type);
    }

    public function test_reorder_is_owner_only(): void
    {
        $order = $this->makeOrder($this->makeUser('customer'), $this->makeUser('seller'));
        Sanctum::actingAs($this->makeUser('customer'));

        $this->getJson('/api/v2/re-order/' . $order->id, $this->apiHeaders())->assertNotFound();
    }
}
