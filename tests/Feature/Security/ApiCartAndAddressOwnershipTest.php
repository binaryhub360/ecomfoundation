<?php

namespace Tests\Feature\Security;

use App\Models\Address;
use App\Models\Cart;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/**
 * SEC-19/SEC-20 (cart endpoints trusted user_id / empty temp_user_id),
 * SEC-21 (address IDOR).
 */
class ApiCartAndAddressOwnershipTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;

    private function victimWithCart(): array
    {
        $victim = $this->makeUser('customer');
        $cart = $this->makeCartItem($victim, $this->makeProduct($this->makeUser('seller')));

        return [$victim, $cart];
    }

    public function test_cart_list_ignores_spoofed_user_id(): void
    {
        [$victim] = $this->victimWithCart();

        $this->postJson('/api/v2/carts', ['user_id' => $victim->id], $this->apiHeaders())
            ->assertOk()
            ->assertJson(['data' => []]);
    }

    public function test_cart_summary_with_empty_temp_user_id_does_not_leak_registered_carts(): void
    {
        $this->victimWithCart();

        $this->postJson('/api/v2/cart-summary', ['temp_user_id' => ''], $this->apiHeaders())
            ->assertOk()
            ->assertJson(['total_items' => 0]);
    }

    public function test_cannot_delete_or_change_someone_elses_cart_row(): void
    {
        [, $cart] = $this->victimWithCart();

        $this->deleteJson('/api/v2/carts/' . $cart->id, [], $this->apiHeaders())->assertJson(['result' => false]);
        $this->postJson('/api/v2/carts/change-quantity', ['id' => $cart->id, 'quantity' => 5], $this->apiHeaders())
            ->assertJson(['result' => false]);
        $this->postJson('/api/v2/carts/process', ['cart_ids' => (string) $cart->id, 'cart_quantities' => '5'], $this->apiHeaders())
            ->assertJson(['result' => false]);

        $this->assertNotNull(Cart::find($cart->id));
        $this->assertEquals(1, Cart::find($cart->id)->quantity);
    }

    public function test_authenticated_user_sees_and_manages_own_cart(): void
    {
        [$owner, $cart] = $this->victimWithCart();
        Sanctum::actingAs($owner);

        $this->postJson('/api/v2/cart-count', [], $this->apiHeaders())->assertJson(['count' => 1]);
        $this->deleteJson('/api/v2/carts/' . $cart->id, [], $this->apiHeaders())->assertJson(['result' => true]);
        $this->assertNull(Cart::find($cart->id));
    }

    public function test_guest_cart_with_temp_user_id_still_works(): void
    {
        $guestId = bin2hex(random_bytes(10));
        $cart = $this->makeCartItem($this->makeUser('customer'), $this->makeProduct($this->makeUser('seller')), 1, [
            'user_id' => null,
            'temp_user_id' => $guestId,
        ]);

        $this->postJson('/api/v2/cart-count', ['temp_user_id' => $guestId], $this->apiHeaders())->assertJson(['count' => 1]);
        $this->deleteJson('/api/v2/carts/' . $cart->id, ['temp_user_id' => $guestId], $this->apiHeaders())->assertJson(['result' => true]);
    }

    public function test_cannot_point_own_cart_at_another_users_address(): void
    {
        $victimAddress = Address::forceCreate(['user_id' => $this->makeUser('customer')->id, 'address' => 'Victim street', 'phone' => '1']);
        [$owner, $cart] = $this->victimWithCart();
        Sanctum::actingAs($owner);

        $this->postJson('/api/v2/update-address-in-cart', ['address_id' => $victimAddress->id], $this->apiHeaders())
            ->assertJson(['result' => false]);

        $this->assertNotEquals($victimAddress->id, $cart->fresh()->address_id);
    }

    public function test_cannot_edit_another_users_address(): void
    {
        $victimAddress = Address::forceCreate(['user_id' => $this->makeUser('customer')->id, 'address' => 'Victim street', 'phone' => '1']);
        Sanctum::actingAs($this->makeUser('customer'));

        $this->postJson('/api/v2/user/shipping/update', ['id' => $victimAddress->id, 'address' => 'Hacked'], $this->apiHeaders())
            ->assertNotFound();
        $this->postJson('/api/v2/user/shipping/make_default', ['id' => $victimAddress->id], $this->apiHeaders())
            ->assertNotFound();

        $this->assertSame('Victim street', $victimAddress->fresh()->address);
    }
}
