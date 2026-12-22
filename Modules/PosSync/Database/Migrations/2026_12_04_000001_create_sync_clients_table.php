<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credentials of POS businesses that sync with this store. Each client is
 * owned by one user (the admin or a seller) and may only touch that owner's
 * records (see Modules\PosSync\Services\SyncScope).
 *
 * Run with:
 *   php artisan migrate --path=Modules/PosSync/Database/Migrations --force
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sync_clients')) {
            return;
        }

        Schema::create('sync_clients', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('owner_user_id')->index();
            $table->string('name', 191);
            $table->string('key', 64)->unique();
            // Encrypted with APP_KEY: the server needs the plain secret to verify HMACs.
            $table->text('secret_encrypted');
            $table->string('status', 20)->default('active');
            $table->json('allowed_ips')->nullable();
            $table->string('pos_webhook_url', 500)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_seen_ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_clients');
    }
};
