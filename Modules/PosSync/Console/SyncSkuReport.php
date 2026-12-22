<?php

namespace Modules\PosSync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SKU health check before linking products with the POS. The sync matches
 * variants by SKU, so every variant row needs one and no SKU may be used
 * twice. Read-only.
 */
class SyncSkuReport extends Command
{
    protected $signature = 'sync:sku-report {--owner= : Only products of this user id (admin or seller)} {--limit=50 : Rows to print per section}';

    protected $description = 'List store variants without a SKU and SKUs used more than once';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $owner = $this->option('owner');

        $base = DB::table('product_stocks')->join('products', 'products.id', '=', 'product_stocks.product_id');
        if ($owner) {
            $base->where('products.user_id', (int) $owner);
        }

        $missing = (clone $base)->where(fn ($q) => $q->whereNull('product_stocks.sku')->orWhereRaw("TRIM(product_stocks.sku) = ''"));
        $missingCount = (clone $missing)->count();
        $this->info("Variants without SKU: {$missingCount}");
        if ($missingCount) {
            $this->table(['product id', 'product', 'variant'], (clone $missing)
                ->limit($limit)->get(['products.id', 'products.name', 'product_stocks.variant'])
                ->map(fn ($r) => [$r->id, $r->name, $r->variant ?: '(single)'])->all());
        }

        $duplicates = (clone $base)->whereNotNull('product_stocks.sku')->whereRaw("TRIM(product_stocks.sku) <> ''")
            ->groupBy('product_stocks.sku')->havingRaw('COUNT(*) > 1')
            ->selectRaw('product_stocks.sku, COUNT(*) AS uses, GROUP_CONCAT(DISTINCT products.id) AS product_ids');
        $duplicateRows = $duplicates->limit($limit)->get();
        $this->info('SKUs used more than once: ' . $duplicateRows->count() . ($duplicateRows->count() >= $limit ? '+' : ''));
        if ($duplicateRows->isNotEmpty()) {
            $this->table(['sku', 'uses', 'product ids'], $duplicateRows->map(fn ($r) => [$r->sku, $r->uses, $r->product_ids])->all());
        }

        if (!$missingCount && $duplicateRows->isEmpty()) {
            $this->info('All variants have a unique SKU.');
        }

        return self::SUCCESS;
    }
}
