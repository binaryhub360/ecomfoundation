<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lists the module in Addon Manager as "POS Sync" (unique_identifier
 * pos_sync), where an admin switches it on and off.
 *
 * Stores that already ran the sync before it became a module (an active
 * sync client, or SYNC_ENABLED=true) get it switched on, so nothing changes
 * for them. On a new install it starts switched off.
 *
 *   php artisan migrate --path=Modules/PosSync/Database/Migrations --force
 */
return new class extends Migration
{
    public function up()
    {
        if (DB::table('addons')->where('unique_identifier', 'pos_sync')->exists()) {
            return;
        }

        DB::table('addons')->insert([
            'name' => 'POS Sync',
            'unique_identifier' => 'pos_sync',
            'version' => '1.0',
            'activated' => $this->wasInUse() ? 1 : 0,
            'image' => 'assets/img/placeholder.jpg',
            'purchase_code' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Cache::forget('addons');
    }

    /** An active sync client exists, or SYNC_ENABLED is on (env() is null when the config is cached). */
    private function wasInUse(): bool
    {
        return filter_var(env('SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN)
            || DB::table('sync_clients')->where('status', 'active')->exists();
    }

    public function down()
    {
        DB::table('addons')->where('unique_identifier', 'pos_sync')->delete();
        Cache::forget('addons');
    }
};
