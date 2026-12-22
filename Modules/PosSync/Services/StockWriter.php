<?php

namespace Modules\PosSync\Services;

use App\Models\ProductStock;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Applies POS stock to the store (decision D2: the POS is the stock master,
 * store stock = quantity at the POS "Web" location).
 *
 *   store qty = max(0, floor(POS qty) - reserved)
 *
 * reserved = quantities of store orders the POS does not know yet: not
 * cancelled, not created by the POS (order_from 'pos'), placed since the
 * client's first stock push, and not acknowledged by the POS before the
 * moment the POS read its stock (as_of). Without this, every stock push would
 * put units sold online back on sale until the order reaches the POS.
 *
 * Stock writes do not touch updated_at, so they don't make the product show
 * up in the product changes feed again.
 */
class StockWriter
{
    public function __construct(private SyncScope $scope)
    {
    }

    /**
     * @param  array<int, array{sku: string, qty: numeric}>  $items
     * @return array<int, array>
     */
    public function apply(array $items, Carbon $asOf): array
    {
        $client = $this->scope->client();
        if ($client->stock_since === null) {
            $client->stock_since = now();
            $client->save();
        }

        $skus = collect($items)->pluck('sku')->filter(fn ($s) => is_string($s) && trim($s) !== '')->map(fn ($s) => trim($s))->unique()->values();

        // Only stock rows of this owner's products.
        $rows = ProductStock::query()
            ->join('products', 'products.id', '=', 'product_stocks.product_id')
            ->whereIn('product_stocks.sku', $skus)
            ->whereIn('product_stocks.product_id', $this->scope->products()->select('products.id'))
            ->get(['product_stocks.id', 'product_stocks.product_id', 'product_stocks.variant', 'product_stocks.sku', 'product_stocks.qty', 'products.digital'])
            ->groupBy(fn ($row) => mb_strtolower($row->sku));

        $reserved = $this->reserved($rows->flatten()->pluck('product_id')->unique()->all(), $client->stock_since, $asOf);

        $results = [];
        foreach ($items as $item) {
            $sku = is_array($item) && isset($item['sku']) && is_string($item['sku']) ? trim($item['sku']) : '';
            $qty = is_array($item) ? ($item['qty'] ?? null) : null;

            if ($sku === '' || !is_numeric($qty)) {
                $results[] = ['sku' => $sku ?: null, 'ok' => false, 'error' => ['code' => 'invalid', 'message' => 'sku and numeric qty are required.']];
                continue;
            }

            $matches = $rows->get(mb_strtolower($sku), collect());
            if ($matches->isEmpty()) {
                $results[] = ['sku' => $sku, 'ok' => false, 'error' => ['code' => 'unknown_sku', 'message' => 'No variant of this owner has this SKU.']];
                continue;
            }
            if ($matches->count() > 1) {
                $results[] = ['sku' => $sku, 'ok' => false, 'error' => ['code' => 'duplicate_sku', 'message' => 'Several variants of this owner share this SKU.']];
                continue;
            }

            $row = $matches->first();
            $held = (int) ($reserved[$row->product_id . '|' . (string) $row->variant] ?? 0);
            $new = max(0, (int) floor((float) $qty) - $held);

            if ((int) $row->qty !== $new) {
                DB::table('product_stocks')->where('id', $row->id)->update(['qty' => $new]);
            }

            $results[] = ['sku' => $sku, 'ok' => true, 'qty' => $new, 'previous_qty' => (int) $row->qty, 'reserved' => $held];
        }

        return $results;
    }

    /** @return array<string, int> "product_id|variant" => reserved quantity */
    private function reserved(array $productIds, Carbon $since, Carbon $asOf): array
    {
        if ($productIds === []) {
            return [];
        }

        return DB::table('order_details as od')
            ->join('orders as o', 'o.id', '=', 'od.order_id')
            ->whereIn('od.product_id', $productIds)
            ->where('o.created_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('o.order_from')->orWhere('o.order_from', '!=', 'pos'))
            ->where(fn ($q) => $q->whereNull('od.delivery_status')->orWhere('od.delivery_status', '!=', 'cancelled'))
            ->where(fn ($q) => $q->whereNull('o.delivery_status')->orWhere('o.delivery_status', '!=', 'cancelled'))
            ->whereNotExists(fn ($q) => $q->from('sync_order_acks as a')
                ->whereColumn('a.order_id', 'o.id')
                ->where('a.acked_at', '<=', $asOf))
            ->groupBy('od.product_id', DB::raw("COALESCE(od.variation, '')"))
            ->selectRaw("od.product_id, COALESCE(od.variation, '') AS variant, SUM(od.quantity) AS qty")
            ->get()
            ->mapWithKeys(fn ($r) => [$r->product_id . '|' . $r->variant => (int) $r->qty])
            ->all();
    }
}
