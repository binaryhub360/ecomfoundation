<?php

namespace Modules\PosSync\Observers;

use App\Models\Product;
use Modules\PosSync\Models\SyncTombstone;
use Throwable;

/**
 * Products are hard-deleted (Product::destroy in the admin, seller and seller
 * API controllers), so the sync changes feed cannot see a delete by polling.
 * Record a tombstone the POS picks up through GET /products/changes.
 */
class SyncProductObserver
{
    public function deleted(Product $product): void
    {
        if (!config('sync.enabled')) {
            return;
        }

        try {
            $ownerId = $product->added_by === 'admin'
                ? (int) optional(get_admin())->id
                : (int) $product->user_id;

            if ($ownerId > 0) {
                SyncTombstone::record($ownerId, 'product', (int) $product->id);
            }
        } catch (Throwable $e) {
            // Never block a delete because of the sync bridge.
            report($e);
        }
    }
}
