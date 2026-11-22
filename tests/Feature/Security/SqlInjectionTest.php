<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * SEC-06 (uploader preview), SEC-07 (storefront search, admin dashboard).
 */
class SqlInjectionTest extends TestCase
{
    use DatabaseTransactions;

    private const PAYLOAD_MARKER = 'SLEEP(';

    private function executedSql(): string
    {
        return implode("\n", array_column(DB::getQueryLog(), 'query'));
    }

    public function test_uploader_preview_requires_login(): void
    {
        $response = $this->post('/aiz-uploader/get_file_by_ids', ['ids' => '1,2']);

        $this->assertContains($response->getStatusCode(), [302, 401]);
    }

    public function test_uploader_preview_binds_integer_ids_only(): void
    {
        $this->actingAs($this->makeUser('customer'));
        DB::enableQueryLog();

        $this->post('/aiz-uploader/get_file_by_ids', ['ids' => '1,(SELECT SLEEP(5)),2'])->assertOk();

        $this->assertStringNotContainsString(self::PAYLOAD_MARKER, $this->executedSql());
        $this->assertMatchesRegularExpression('/FIELD\(id, \?,\s*\?\)/', $this->executedSql());
    }

    public function test_uploader_preview_with_no_valid_ids_returns_empty(): void
    {
        $this->actingAs($this->makeUser('customer'));

        $this->post('/aiz-uploader/get_file_by_ids', ['ids' => 'abc,-1'])->assertOk()->assertExactJson([]);
    }

    /** @dataProvider searchPayloads */
    public function test_search_keyword_is_bound_not_concatenated(string $uri): void
    {
        DB::enableQueryLog();

        $this->get($uri)->assertOk();

        $this->assertStringNotContainsString(self::PAYLOAD_MARKER, $this->executedSql());
    }

    public static function searchPayloads(): array
    {
        $payload = urlencode('a" THEN 1 ELSE (SELECT SLEEP(5)) END, "');

        return [
            'search' => ["/search?keyword=$payload"],
            'search2' => ["/search2?keyword=$payload"],
            'quote only' => ['/search?keyword=' . urlencode('men"s shirt')],
        ];
    }

    public function test_ajax_search_keyword_is_bound(): void
    {
        DB::enableQueryLog();

        $this->post('/ajax-search', ['search' => 'a" THEN 1 ELSE (SELECT SLEEP(5)) END, "'])->assertOk();

        $this->assertStringNotContainsString(self::PAYLOAD_MARKER, $this->executedSql());
    }

    /** @dataProvider dashboardSections */
    public function test_admin_dashboard_interval_is_allow_listed(string $uri): void
    {
        $admin = $this->makeUser('admin');
        $admin->assignRole('Super Admin');
        DB::enableQueryLog();

        $this->actingAs($admin)
            ->post($uri, ['interval_type' => 'DAY) OR (SELECT SLEEP(5)) OR (1'])
            ->assertOk();

        $this->assertStringNotContainsString(self::PAYLOAD_MARKER, $this->executedSql());
    }

    /** @dataProvider dashboardSections */
    public function test_admin_dashboard_valid_intervals_still_work(string $uri): void
    {
        $admin = $this->makeUser('admin');
        $admin->assignRole('Super Admin');

        foreach (['all', 'DAY', 'WEEK', 'MONTH'] as $interval) {
            $this->actingAs($admin)->post($uri, ['interval_type' => $interval])->assertOk();
        }
    }

    public static function dashboardSections(): array
    {
        return [
            ['/admin/dashboard/inhouse-top-brands'],
            ['/admin/dashboard/inhouse-top-categories'],
            ['/admin/dashboard/top-sellers-products-section'],
            ['/admin/dashboard/top-brands-products-section'],
        ];
    }
}
