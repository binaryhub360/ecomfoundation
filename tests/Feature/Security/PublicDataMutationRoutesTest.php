<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * SEC-04: unauthenticated /import-data ran uploaded SQL and unzipped into the web root.
 * SEC-18: public DemoController routes rewrote catalogue data.
 */
class PublicDataMutationRoutesTest extends TestCase
{
    use DatabaseTransactions;

    public function test_public_import_data_route_is_gone(): void
    {
        $response = $this->post('/import-data', [
            'uploaded_file' => UploadedFile::fake()->create('a.zip', 1, 'application/zip'),
            'sql_file' => UploadedFile::fake()->create('b.zip', 1, 'application/zip'),
        ]);

        // 419 would mean the route still exists but CSRF now blocks it; we
        // require the route itself to be gone.
        $this->assertContains($response->getStatusCode(), [404, 405]);
    }

    public function test_import_data_is_no_longer_csrf_exempt(): void
    {
        $except = (new \ReflectionClass(\App\Http\Middleware\VerifyCsrfToken::class))
            ->getDefaultProperties()['except'];

        $this->assertNotContains('/import-data', $except);
    }

    /** @dataProvider demoRoutes */
    public function test_demo_maintenance_routes_are_gone(string $uri): void
    {
        $this->get($uri)->assertNotFound();
    }

    public static function demoRoutes(): array
    {
        return [
            ['/demo/cron_1'],
            ['/demo/cron_2'],
            ['/convert_assets'],
            ['/convert_category'],
            ['/convert_tax'],
            ['/set-category'],
            ['/insert_product_variant_forcefully'],
            ['/update_seller_id_in_orders/1/100'],
            ['/migrate_attribute_values'],
        ];
    }

    public function test_admin_demo_import_remains_admin_only(): void
    {
        $this->actingAs($this->makeUser('customer'))
            ->post('/admin/import-data')
            ->assertNotFound();
    }
}
