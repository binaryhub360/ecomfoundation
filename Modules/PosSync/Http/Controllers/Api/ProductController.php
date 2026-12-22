<?php

namespace Modules\PosSync\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Modules\PosSync\Models\SyncTombstone;
use Modules\PosSync\Services\ProductPayload;
use Modules\PosSync\Services\ProductWriter;
use Modules\PosSync\Services\SyncResponse;
use Modules\PosSync\Services\SyncScope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Products of the calling client's owner.
 *
 *   GET    /products/changes?cursor=&limit=   changed products + deletions, oldest first
 *   GET    /products/{id}                     one product
 *   PUT    /products                          batch upsert {items: [...]} (max 50)
 *   DELETE /products/{id}                     unpublish (never hard-deletes)
 */
class ProductController extends Controller
{
    public const MAX_LIMIT = 100;
    public const MAX_BATCH = 50;

    /**
     * A product counts as changed when the product row or any of its
     * variant rows (price, SKU, stock) changed. Order: change time, id.
     * The cursor is opaque: base64(json{t: time, i: last product id, d: last tombstone id}).
     */
    public function changes(Request $request, ProductPayload $payload)
    {
        $scope = $this->scope($request);
        $limit = max(1, min(self::MAX_LIMIT, (int) $request->query('limit', 50)));
        $cursor = $this->decodeCursor((string) $request->query('cursor', ''));
        if ($cursor === false) {
            return SyncResponse::error(422, 'invalid_cursor', 'The cursor is not valid.');
        }

        $changedAt = 'GREATEST(COALESCE(products.updated_at, products.created_at), '
            . 'COALESCE((SELECT MAX(ps.updated_at) FROM product_stocks ps WHERE ps.product_id = products.id), COALESCE(products.updated_at, products.created_at)))';

        $query = $scope->products()
            ->select('products.*')
            ->selectRaw("{$changedAt} AS sync_changed_at")
            ->orderByRaw("{$changedAt} ASC")
            ->orderBy('products.id');

        if ($cursor['t'] !== null) {
            $query->whereRaw("({$changedAt} > ? OR ({$changedAt} = ? AND products.id > ?))", [$cursor['t'], $cursor['t'], $cursor['i']]);
        }

        $products = $query->limit($limit + 1)->get();
        $hasMore = $products->count() > $limit;
        $products = $products->take($limit);

        $tombstones = SyncTombstone::where('owner_user_id', $scope->ownerId())
            ->where('entity', 'product')
            ->where('id', '>', $cursor['d'])
            ->orderBy('id')
            ->limit(self::MAX_LIMIT)
            ->get();

        $last = $products->last();
        $next = [
            't' => $last ? (string) $last->sync_changed_at : $cursor['t'],
            'i' => $last ? (int) $last->id : $cursor['i'],
            'd' => $tombstones->isNotEmpty() ? (int) $tombstones->last()->id : $cursor['d'],
        ];

        // On the last page, step the cursor back a few seconds: a product saved
        // in the same second as the last one, but with a lower id, would
        // otherwise be skipped. Re-reading is harmless (the POS compares hashes).
        $safe = now()->subSeconds(5)->format('Y-m-d H:i:s');
        if (!$hasMore && $next['t'] !== null && $next['t'] >= $safe) {
            $next['t'] = $safe;
            $next['i'] = 0;
        }

        return SyncResponse::ok([
            'products' => $payload->many($products),
            'deleted' => $tombstones->map(fn ($t) => [
                'id' => (int) $t->entity_id,
                'natural_key' => $t->natural_key,
                'deleted_at' => $t->deleted_at ? $t->deleted_at->copy()->utc()->toIso8601ZuluString() : null,
            ])->values(),
        ], [
            'next_cursor' => base64_encode(json_encode($next)),
            'has_more' => $hasMore || $tombstones->count() === self::MAX_LIMIT,
            'server_time' => now()->utc()->toIso8601ZuluString(),
        ]);
    }

    public function show(Request $request, ProductPayload $payload, $id)
    {
        $product = $this->scope($request)->products()->find((int) $id);

        return $product
            ? SyncResponse::ok($payload->single($product))
            : SyncResponse::error(404, 'not_found', 'Product does not exist or belongs to another owner.');
    }

    public function upsert(Request $request, ProductPayload $payload)
    {
        $items = $request->input('items');
        if (!is_array($items) || $items === [] || count($items) > self::MAX_BATCH) {
            return SyncResponse::error(422, 'invalid', 'items must be a list of 1 to ' . self::MAX_BATCH . ' products.');
        }

        $writer = new ProductWriter($this->scope($request), $payload);
        $results = array_map(fn ($item) => is_array($item) ? $writer->upsert($item) : ['ref' => null, 'ok' => false, 'error' => ['code' => 'invalid', 'message' => 'item must be an object']], array_values($items));

        return SyncResponse::ok(['results' => $results]);
    }

    public function destroy(Request $request, $id)
    {
        $product = $this->scope($request)->products()->find((int) $id);
        if (!$product) {
            return SyncResponse::error(404, 'not_found', 'Product does not exist or belongs to another owner.');
        }

        $product->published = 0;
        $product->save();

        return SyncResponse::ok(['id' => (int) $product->id, 'published' => false]);
    }

    private function scope(Request $request): SyncScope
    {
        return $request->attributes->get('sync_scope');
    }

    /** @return array{t: ?string, i: int, d: int}|false */
    private function decodeCursor(string $raw)
    {
        if ($raw === '') {
            return ['t' => null, 'i' => 0, 'd' => 0];
        }

        $data = json_decode((string) base64_decode($raw, true), true);
        if (!is_array($data) || !array_key_exists('t', $data)) {
            return false;
        }

        $time = $data['t'];
        if ($time !== null) {
            try {
                $time = Carbon::parse((string) $time)->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                return false;
            }
        }

        return ['t' => $time, 'i' => (int) ($data['i'] ?? 0), 'd' => (int) ($data['d'] ?? 0)];
    }
}
