<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products, orders and users are hard-deleted in this application, so a
 * changes feed cannot see deletes by looking at updated_at. Deletes of synced
 * entities are recorded here (filled from Phase 2 on).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sync_tombstones')) {
            return;
        }

        Schema::create('sync_tombstones', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('owner_user_id');
            $table->string('entity', 50);
            $table->unsignedBigInteger('entity_id');
            $table->string('natural_key', 191)->nullable();
            $table->timestamp('deleted_at')->nullable();

            $table->index(['owner_user_id', 'entity', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_tombstones');
    }
};
