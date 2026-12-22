<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: POS sales become store orders (order_from 'pos').
 *
 * sync_pos_orders            POS sale (client + pos_ref) -> store order, for idempotent upserts.
 * sync_clients.walkin_user_id  store customer the client's walk-in / unknown customers are booked on.
 *
 * Run with:
 *   php artisan migrate --path=Modules/PosSync/Database/Migrations --force
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sync_pos_orders')) {
            Schema::create('sync_pos_orders', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sync_client_id');
                $table->string('pos_ref', 100);
                $table->unsignedInteger('order_id')->index();
                $table->string('content_hash', 64)->nullable();
                $table->timestamps();

                $table->unique(['sync_client_id', 'pos_ref']);
            });
        }

        if (!Schema::hasColumn('sync_clients', 'walkin_user_id')) {
            Schema::table('sync_clients', function (Blueprint $table) {
                $table->unsignedInteger('walkin_user_id')->nullable()->after('stock_since');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_pos_orders');
        if (Schema::hasColumn('sync_clients', 'walkin_user_id')) {
            Schema::table('sync_clients', fn (Blueprint $table) => $table->dropColumn('walkin_user_id'));
        }
    }
};
