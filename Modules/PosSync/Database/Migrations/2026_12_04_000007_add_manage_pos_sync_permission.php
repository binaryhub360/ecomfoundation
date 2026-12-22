<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff permission for the "POS Sync Clients" admin page. Super Admins have
 * every permission through Gate::before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }

        if (!DB::table('permissions')->where('name', 'manage_pos_sync')->where('guard_name', 'web')->exists()) {
            DB::table('permissions')->insert([
                'name' => 'manage_pos_sync',
                'section' => 'pos_sync',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        app()['cache']->forget(config('permission.cache.key', 'spatie.permission.cache'));
    }

    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('name', 'manage_pos_sync')->delete();
            app()['cache']->forget(config('permission.cache.key', 'spatie.permission.cache'));
        }
    }
};
