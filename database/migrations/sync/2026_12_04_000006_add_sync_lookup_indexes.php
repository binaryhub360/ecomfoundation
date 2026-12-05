<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes the changes feeds and SKU lookups need. shop.sql has none of them.
 * product_stocks.sku stays NON-unique here: duplicates must be cleaned first
 * (Phase 2 adds the unique index).
 */
return new class extends Migration
{
    private array $indexes = [
        ['products', 'products_updated_at_sync_index', ['updated_at']],
        ['product_stocks', 'product_stocks_updated_at_sync_index', ['updated_at']],
        ['product_stocks', 'product_stocks_sku_sync_index', ['sku']],
        ['orders', 'orders_updated_at_sync_index', ['updated_at']],
        ['orders', 'orders_seller_id_sync_index', ['seller_id']],
        ['users', 'users_updated_at_sync_index', ['updated_at']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as [$table, $name, $columns]) {
            if (!Schema::hasTable($table) || $this->indexExists($table, $name)) {
                continue;
            }
            Schema::table($table, function ($blueprint) use ($columns, $name) {
                $blueprint->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as [$table, $name]) {
            if (Schema::hasTable($table) && $this->indexExists($table, $name)) {
                Schema::table($table, function ($blueprint) use ($name) {
                    $blueprint->dropIndex($name);
                });
            }
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', DB::getTablePrefix() . $table)
            ->where('index_name', $name)
            ->exists();
    }
};
