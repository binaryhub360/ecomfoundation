<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manual bKash / Nagad / Rocket payments (one-page checkout) record the
 * Transaction ID on the order. These columns normally come with the Offline
 * Payment addon, which shop.sql does not include; skipped where they exist.
 *
 *   php artisan migrate --path=database/migrations/checkout --force
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['orders'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                if (!Schema::hasColumn($table, 'manual_payment')) {
                    $blueprint->tinyInteger('manual_payment')->default(0);
                }
                if (!Schema::hasColumn($table, 'manual_payment_data')) {
                    $blueprint->text('manual_payment_data')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        // Left in place: the Offline Payment addon uses the same columns.
    }
};
