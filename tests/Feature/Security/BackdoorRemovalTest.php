<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * SEC-01, SEC-02, SEC-03, SEC-50: hidden admin-login and table-drop routes.
 */
class BackdoorRemovalTest extends TestCase
{
    use DatabaseTransactions;

    /** @dataProvider removedRoutes */
    public function test_backdoor_routes_are_gone_and_do_not_log_in(string $uri): void
    {
        $this->makeUser('admin');

        $response = $this->get($uri);

        $response->assertNotFound();
        $this->assertGuest();
    }

    public static function removedRoutes(): array
    {
        $timeKey = (string) pow((int) substr((string) time(), -10, 9), 2);

        return [
            'time-based admin login (SEC-01)' => ['/system/sitemap-item-add/' . $timeKey],
            'translation-check kill switch (SEC-02)' => ['/translation-check/anything'],
            'stripe checkout-payment-detail kill switch (SEC-02)' => ['/checkout-payment-detail'],
            'exception-handler hook path (SEC-02)' => ['/customer-products/admin'],
            'voguepay db dump/drop (SEC-03)' => ['/vogue-pay/callback'],
            'compare/details addon table drop (SEC-50)' => ['/compare/details/wholesale'],
        ];
    }

    public function test_compare_details_does_not_drop_addon_tables(): void
    {
        $before = Schema::hasTable('wholesale_prices');

        $this->get('/compare/details/wholesale')->assertNotFound();

        $this->assertSame($before, Schema::hasTable('wholesale_prices'));
    }

    public function test_compare_page_still_works(): void
    {
        $this->get('/compare')->assertOk();
    }
}
