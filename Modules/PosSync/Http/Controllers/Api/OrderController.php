<?php

namespace Modules\PosSync\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Modules\PosSync\Models\SyncOrderAck;
use Modules\PosSync\Services\OrderPayload;
use Modules\PosSync\Services\SyncResponse;
use Modules\PosSync\Services\SyncScope;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Store orders of the calling client's owner (Phase 4: web orders become POS sales).
 *
 *   GET  /orders/changes?cursor=&limit=  changed orders, oldest first
 *   GET  /orders/{id}                    one order
 *   POST /orders/ack  {items: [{order_id, pos_ref}]}  the POS has imported these orders
 *
 * Only orders placed since the client's first stock push (sync_clients.stock_since)
 * are listed: exactly the orders whose units the store holds back (see
 * StockWriter). Older orders were handled before the sync and are never
 * imported. Orders created by the POS (order_from 'pos') are never listed.
 */
class OrderController extends Controller
{
    public const MAX_LIMIT = 100;
    public const MAX_ACK = 200;

    public function changes(Request $request, OrderPayload $payload)
    {
        $scope = $this->scope($request);
        $since = $scope->client()->stock_since;
        $limit = max(1, min(self::MAX_LIMIT, (int) $request->query('limit', 50)));
        $cursor = $this->decodeCursor((string) $request->query('cursor', ''));
        if ($cursor === false) {
            return SyncResponse::error(422, 'invalid_cursor', 'The cursor is not valid.');
        }

        if ($since === null) {
            // No stock push yet: nothing is reserved, so nothing to import.
            return SyncResponse::ok(['orders' => []], [
                'next_cursor' => $request->query('cursor') ?: null,
                'has_more' => false,
                'server_time' => now()->utc()->toIso8601ZuluString(),
                'notice' => 'stock_not_started',
            ]);
        }

        $changedAt = 'GREATEST(COALESCE(orders.updated_at, orders.created_at), '
            . 'COALESCE((SELECT MAX(od.updated_at) FROM order_details od WHERE od.order_id = orders.id), COALESCE(orders.updated_at, orders.created_at)))';

        $query = $this->listable($scope, $since)
            ->select('orders.*')
            ->selectRaw("{$changedAt} AS sync_changed_at")
            ->orderByRaw("{$changedAt} ASC")
            ->orderBy('orders.id');

        if ($cursor['t'] !== null) {
            $query->whereRaw("({$changedAt} > ? OR ({$changedAt} = ? AND orders.id > ?))", [$cursor['t'], $cursor['t'], $cursor['i']]);
        }

        $orders = $query->limit($limit + 1)->get();
        $hasMore = $orders->count() > $limit;
        $orders = $orders->take($limit);

        $last = $orders->last();
        $next = [
            't' => $last ? (string) $last->sync_changed_at : $cursor['t'],
            'i' => $last ? (int) $last->id : $cursor['i'],
        ];

        // Same-second safety on the last page (see ProductController::changes).
        $safe = now()->subSeconds(5)->format('Y-m-d H:i:s');
        if (!$hasMore && $next['t'] !== null && $next['t'] >= $safe) {
            $next['t'] = $safe;
            $next['i'] = 0;
        }

        return SyncResponse::ok(['orders' => $payload->many($orders)], [
            'next_cursor' => base64_encode(json_encode($next)),
            'has_more' => $hasMore,
            'server_time' => now()->utc()->toIso8601ZuluString(),
        ]);
    }

    public function show(Request $request, OrderPayload $payload, $id)
    {
        $scope = $this->scope($request);
        $order = $scope->orders()->find((int) $id);

        return $order
            ? SyncResponse::ok($payload->single($order))
            : SyncResponse::error(404, 'not_found', 'Order does not exist or belongs to another owner.');
    }

    /** The POS imported these orders (as sales): stop reserving their units. Idempotent. */
    public function ack(Request $request)
    {
        $scope = $this->scope($request);
        $items = $request->input('items');
        if (!is_array($items) || $items === [] || count($items) > self::MAX_ACK || !array_is_list($items)) {
            return SyncResponse::error(422, 'invalid', 'items must be a list of 1 to ' . self::MAX_ACK . ' acknowledgements.');
        }

        $ids = collect($items)->map(fn ($i) => is_array($i) ? (int) ($i['order_id'] ?? 0) : 0)->filter()->unique()->values();
        $owned = $scope->orders()->whereIn('orders.id', $ids)->pluck('orders.id')->flip();

        $results = [];
        foreach ($items as $item) {
            $orderId = is_array($item) ? (int) ($item['order_id'] ?? 0) : 0;
            if (!$orderId || !isset($owned[$orderId])) {
                $results[] = ['order_id' => $orderId ?: null, 'ok' => false, 'error' => ['code' => 'not_found', 'message' => 'Order does not exist or belongs to another owner.']];
                continue;
            }
            $posRef = isset($item['pos_ref']) ? mb_substr((string) $item['pos_ref'], 0, 191) : null;
            $ack = SyncOrderAck::acknowledge($scope->client(), $orderId, $posRef);
            $results[] = ['order_id' => $orderId, 'ok' => true, 'acked_at' => $ack->acked_at->copy()->utc()->toIso8601ZuluString()];
        }

        return SyncResponse::ok(['results' => $results]);
    }

    private function listable(SyncScope $scope, Carbon $since)
    {
        return $scope->orders()
            ->where('orders.created_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('orders.order_from')->orWhere('orders.order_from', '!=', 'pos'));
    }

    private function scope(Request $request): SyncScope
    {
        return $request->attributes->get('sync_scope');
    }

    /** @return array{t: ?string, i: int}|false */
    private function decodeCursor(string $raw)
    {
        if ($raw === '') {
            return ['t' => null, 'i' => 0];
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

        return ['t' => $time, 'i' => (int) ($data['i'] ?? 0)];
    }
}
