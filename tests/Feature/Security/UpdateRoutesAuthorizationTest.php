<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * SEC-05: the web updater must require an admin with system_update permission.
 */
class UpdateRoutesAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public static function updateEndpoints(): array
    {
        return [
            ['POST', '/update'],
            ['GET', '/update/step1'],
            ['GET', '/update/step2'],
            ['GET', '/update/step3'],
            ['POST', '/purchase_code'],
        ];
    }

    /** @dataProvider updateEndpoints */
    public function test_guest_is_redirected_to_login(string $method, string $uri): void
    {
        $response = $this->call($method, $uri);

        $response->assertRedirect();
        $this->assertStringNotContainsString('update', (string) $response->headers->get('Location'));
    }

    /** @dataProvider updateEndpoints */
    public function test_customer_and_seller_are_rejected(string $method, string $uri): void
    {
        foreach (['customer', 'seller'] as $type) {
            // Fresh session per identity (AuthenticateSession ends a session
            // whose stored password hash belongs to another user).
            $this->flushSession();
            $this->actingAs($this->makeUser($type))->call($method, $uri)->assertNotFound();
        }
    }

    /** @dataProvider updateEndpoints */
    public function test_staff_without_permission_is_rejected(string $method, string $uri): void
    {
        $response = $this->actingAs($this->makeUser('staff'))->call($method, $uri);

        $this->assertContains($response->getStatusCode(), [403]);
    }

    public function test_super_admin_reaches_updater(): void
    {
        $admin = $this->makeUser('admin');
        $admin->assignRole('Super Admin');

        // No update_zip given, so step0 just renders the upload form.
        $this->actingAs($admin)->post('/update')->assertOk();
    }
}
