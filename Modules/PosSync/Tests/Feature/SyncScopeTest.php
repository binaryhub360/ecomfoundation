<?php

namespace Modules\PosSync\Tests\Feature;

use Modules\PosSync\Services\SyncScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\BuildsCommerceData;
use Tests\TestCase;

/**
 * Cross-vendor isolation: a sync client sees only its owner's products and
 * orders. Every later sync endpoint builds on these queries.
 */
class SyncScopeTest extends TestCase
{
    use DatabaseTransactions;
    use BuildsCommerceData;
    use SyncTestHelpers;

    public function test_seller_scope_sees_only_own_products_and_orders(): void
    {
        $admin = $this->mainAdmin();
        $sellerA = $this->makeUser('seller');
        $sellerB = $this->makeUser('seller');
        $customer = $this->makeUser('customer');

        $adminProduct = $this->makeProduct($admin);
        $productA = $this->makeProduct($sellerA);
        $productB = $this->makeProduct($sellerB);
        $orderA = $this->makeOrder($customer, $sellerA);
        $orderB = $this->makeOrder($customer, $sellerB);

        [$client] = $this->issueClient($sellerA);
        $scope = SyncScope::forClient($client);

        $productIds = $scope->products()->pluck('id')->all();
        $this->assertContains($productA->id, $productIds);
        $this->assertNotContains($productB->id, $productIds);
        $this->assertNotContains($adminProduct->id, $productIds);

        $orderIds = $scope->orders()->pluck('id')->all();
        $this->assertContains($orderA->id, $orderIds);
        $this->assertNotContains($orderB->id, $orderIds);

        $this->assertTrue($scope->ownsProduct($productA));
        $this->assertFalse($scope->ownsProduct($productB));
        $this->assertFalse($scope->ownsProduct($adminProduct));
        $this->assertTrue($scope->ownsOrder($orderA));
        $this->assertFalse($scope->ownsOrder($orderB));
    }

    public function test_admin_scope_sees_only_admin_products_and_orders(): void
    {
        $admin = $this->mainAdmin();
        $seller = $this->makeUser('seller');
        $customer = $this->makeUser('customer');

        $adminProduct = $this->makeProduct($admin);
        $sellerProduct = $this->makeProduct($seller);
        $adminOrder = $this->makeOrder($customer, $admin);
        $sellerOrder = $this->makeOrder($customer, $seller);

        [$client] = $this->issueClient($admin);
        $scope = SyncScope::forClient($client);

        $this->assertTrue($scope->isAdmin());
        $productIds = $scope->products()->pluck('id')->all();
        $this->assertContains($adminProduct->id, $productIds);
        $this->assertNotContains($sellerProduct->id, $productIds);

        $orderIds = $scope->orders()->pluck('id')->all();
        $this->assertContains($adminOrder->id, $orderIds);
        $this->assertNotContains($sellerOrder->id, $orderIds);
    }

    public function test_admin_client_must_belong_to_the_main_admin(): void
    {
        $this->mainAdmin();
        $secondAdmin = $this->makeUser('admin');

        $this->expectException(\InvalidArgumentException::class);
        $this->issueClient($secondAdmin);
    }
}
