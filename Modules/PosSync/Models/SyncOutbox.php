<?php

namespace Modules\PosSync\Models;

use Illuminate\Database\Eloquent\Model;

/** An event waiting to be pinged to the owning POS business. */
class SyncOutbox extends Model
{
    protected $table = 'sync_outbox';

    protected $fillable = [
        'owner_user_id', 'entity', 'entity_id', 'event', 'payload',
        'attempts', 'last_error', 'available_at', 'sent_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'available_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public static function enqueue(int $ownerUserId, string $entity, ?int $entityId, string $event, array $payload = []): self
    {
        return static::create([
            'owner_user_id' => $ownerUserId,
            'entity' => $entity,
            'entity_id' => $entityId,
            'event' => $event,
            'payload' => $payload,
            'available_at' => now(),
        ]);
    }

    public function scopePending($query)
    {
        return $query->whereNull('sent_at')->where('available_at', '<=', now());
    }
}
