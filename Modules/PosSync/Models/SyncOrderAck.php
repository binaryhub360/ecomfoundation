<?php

namespace Modules\PosSync\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A store order the POS has taken over (imported as a POS sale). From then
 * on the POS stock includes it, so the store stops reserving its quantities.
 */
class SyncOrderAck extends Model
{
    public $timestamps = false;

    protected $fillable = ['sync_client_id', 'order_id', 'pos_ref', 'acked_at'];

    protected $casts = ['acked_at' => 'datetime'];

    public static function acknowledge(SyncClient $client, int $orderId, ?string $posRef = null): self
    {
        return static::firstOrCreate(['order_id' => $orderId], [
            'sync_client_id' => $client->id,
            'pos_ref' => $posRef,
            'acked_at' => now(),
        ]);
    }
}
