<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: stock sync.
 *
 * sync_clients.stock_since  first stock push of the client. Store orders
 *                           placed before it are not reserved (the first push
 *                           takes POS stock as the truth).
 * sync_order_acks           store orders the POS has taken over (imported as
 *                           a sale, Phase 4). Until then their quantities stay
 *                           reserved: store stock = POS Web stock - reserved.
 *
 * Run with:
 *   php artisan migrate --path=Modules/PosSync/Database/Migrations --force
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('sync_clients', 'stock_since')) {
            Schema::table('sync_clients', function (Blueprint $table) {
                $table->timestamp('stock_since')->nullable()->after('pos_webhook_url');
            });
        }

        if (!Schema::hasTable('sync_order_acks')) {
            Schema::create('sync_order_acks', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sync_client_id')->index();
                $table->unsignedInteger('order_id')->unique();
                $table->string('pos_ref', 191)->nullable();
                $table->timestamp('acked_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_order_acks');
        if (Schema::hasColumn('sync_clients', 'stock_since')) {
            Schema::table('sync_clients', fn (Blueprint $table) => $table->dropColumn('stock_since'));
        }
    }
};
