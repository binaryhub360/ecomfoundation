<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Regression checks for core storefront, auth and API entry points.
 * Every security fix must keep these passing.
 */
class RegressionSmokeTest extends TestCase
{
    use DatabaseTransactions;

    /** @dataProvider publicPages */
    public function test_public_pages_render(string $uri): void
    {
        $this->get($uri)->assertOk();
    }

    public static function publicPages(): array
    {
        return [
            'home' => ['/'],
            'search' => ['/search'],
            'search with keyword' => ['/search?keyword=shirt'],
            'customer login' => ['/users/login'],
            'customer registration' => ['/users/registration'],
            'cart' => ['/cart'],
            'compare' => ['/compare'],
        ];
    }

    public function test_customer_dashboard_requires_login(): void
    {
        $this->get('/dashboard')->assertRedirect();
    }

    public function test_customer_can_open_dashboard(): void
    {
        $this->actingAs($this->makeUser('customer'))->get('/dashboard')->assertOk();
    }

    public function test_admin_can_open_admin_dashboard(): void
    {
        $admin = $this->makeUser('admin');
        $admin->assignRole('Super Admin');

        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_customer_cannot_open_admin_dashboard(): void
    {
        $this->actingAs($this->makeUser('customer'))->get('/admin')->assertNotFound();
    }

    public function test_api_rejects_requests_without_system_key(): void
    {
        $this->getJson('/api/v2/business-settings')->assertJson(['result' => false]);
    }

    public function test_api_login_rejects_wrong_password(): void
    {
        $user = $this->makeUser('customer');

        $this->postJson('/api/v2/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
            'login_by' => 'email',
        ], $this->apiHeaders())->assertJson(['result' => false]);
    }

    public function test_api_login_accepts_correct_password(): void
    {
        $user = $this->makeUser('customer');
        // The vendor's mobile-app licence gate (PayhereUtility::create_wallet_reference)
        // is satisfied by a cached activation; seed it so no network call is made.
        \Illuminate\Support\Facades\Cache::forever('app-activation', 'yes');

        $this->postJson('/api/v2/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
            'login_by' => 'email',
            'identity_matrix' => 'test',
        ], $this->apiHeaders())->assertJson(['result' => true]);
    }
}
