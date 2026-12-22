<?php

namespace Modules\PosSync\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The module follows its Addon Manager switch (addons.unique_identifier
 * pos_sync), read when the application boots. No DatabaseTransactions here:
 * the freshly booted application uses its own connection and must see the
 * switch, so the row is changed for real and always switched back on.
 */
class AddonSwitchTest extends TestCase
{
    private function switchAddon(bool $on): void
    {
        DB::table('addons')->where('unique_identifier', 'pos_sync')->update(['activated' => $on ? 1 : 0]);
        Cache::forget('addons');
        $this->refreshApplication();
    }

    public function test_migration_lists_the_module_in_addon_manager(): void
    {
        $this->assertDatabaseHas('addons', ['unique_identifier' => 'pos_sync', 'name' => 'POS Sync']);
    }

    public function test_switched_on_the_api_admin_page_and_menu_exist(): void
    {
        $this->assertTrue(Route::has('pos_sync.index'));
        $this->assertTrue(Route::has('sync.handshake'));
        $this->assertContains('possync::admin.menu', config('modules.admin_menu.setup', []));
        $this->assertContains('manage_pos_sync', config('modules.admin_menu_permissions.setup', []));

        // Unsigned: rejected by the signature check, not by the switch.
        $this->getJson('/api/sync/v1/handshake')->assertStatus(401);
    }

    public function test_switched_off_every_sync_url_answers_sync_disabled(): void
    {
        try {
            $this->switchAddon(false);

            $this->getJson('/api/sync/v1/handshake')
                ->assertStatus(503)
                ->assertJsonPath('errors.0.code', 'sync_disabled');
            $this->putJson('/api/sync/v1/stock', [])->assertStatus(503);
            $this->getJson('/api/sync/v1/orders/changes?since=1')->assertStatus(503);

            $this->assertFalse(Route::has('pos_sync.index'));
            $this->assertFalse(Route::has('sync.handshake'));
            $this->assertSame([], config('modules.admin_menu.setup', []));
            $this->get('/admin/pos-sync/clients')->assertNotFound();
        } finally {
            $this->switchAddon(true);
        }

        $this->assertTrue(Route::has('pos_sync.index'));
    }
}
