<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nonces of accepted sync requests (replay protection). The unique index
 * makes concurrent replays of the same request fail. Pruned by
 * `php artisan sync:prune-nonces`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sync_nonces')) {
            return;
        }

        Schema::create('sync_nonces', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('client_id');
            $table->string('nonce', 64);
            $table->timestamp('created_at')->nullable()->index();

            $table->unique(['client_id', 'nonce']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_nonces');
    }
};
