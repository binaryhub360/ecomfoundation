<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records every gateway transaction reference that has been applied, so a
 * verified payment callback can only be processed once (replay protection).
 *
 * Run on existing installs with:
 *   php artisan migrate --path=database/migrations/security --force
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_callback_receipts')) {
            return;
        }

        Schema::create('payment_callback_receipts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('gateway', 50);
            $table->string('reference', 191);
            $table->string('purpose', 50)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->decimal('amount', 20, 2)->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_callback_receipts');
    }
};
