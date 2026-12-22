<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Events waiting to be announced to a POS business ("ping"), e.g. a new
 * order. Written inside the business transaction, delivered by a queued job,
 * so a failed ping never blocks checkout and is retried.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sync_outbox')) {
            return;
        }

        Schema::create('sync_outbox', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('owner_user_id');
            $table->string('entity', 50);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('event', 50);
            $table->json('payload')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['sent_at', 'available_at']);
            $table->index('owner_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_outbox');
    }
};
