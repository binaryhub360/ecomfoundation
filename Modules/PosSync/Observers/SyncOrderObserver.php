<?php

namespace Modules\PosSync\Observers;

use App\Models\Order;
use Modules\PosSync\Models\SyncClient;
use Modules\PosSync\Models\SyncOutbox;
use Throwable;

/**
 * Tells the owning POS business about new store orders and order status
 * changes, so it imports them right away instead of at its next scheduled
 * run (Phase 4). Only for owners with a client whose stock sync started:
 * other orders are never imported.
 */
class SyncOrderObserver
{
    public function created(Order $order): void
    {
        $this->announce($order, 'order.created');
    }

    public function updated(Order $order): void
    {
        if ($order->wasChanged(['delivery_status', 'payment_status'])) {
            $this->announce($order, 'order.updated');
        }
    }

    private function announce(Order $order, string $event): void
    {
        if (!config('sync.enabled') || $order->order_from === 'pos' || empty($order->seller_id)) {
            return;
        }

        try {
            $syncing = SyncClient::where('owner_user_id', $order->seller_id)
                ->where('status', SyncClient::STATUS_ACTIVE)
                ->whereNotNull('stock_since')
                ->whereNotNull('pos_webhook_url')
                ->exists();

            if ($syncing) {
                SyncOutbox::enqueue((int) $order->seller_id, 'order', (int) $order->id, $event);
            }
        } catch (Throwable $e) {
            report($e); // never block an order because of the sync bridge
        }
    }
}
