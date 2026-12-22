<?php

namespace Modules\PosSync\Models;

use Illuminate\Database\Eloquent\Model;

/** A hard-deleted synced record, published through the changes feeds. */
class SyncTombstone extends Model
{
    public $timestamps = false;

    protected $fillable = ['owner_user_id', 'entity', 'entity_id', 'natural_key', 'deleted_at'];

    protected $casts = ['deleted_at' => 'datetime'];

    public static function record(int $ownerUserId, string $entity, int $entityId, ?string $naturalKey = null): self
    {
        return static::create([
            'owner_user_id' => $ownerUserId,
            'entity' => $entity,
            'entity_id' => $entityId,
            'natural_key' => $naturalKey,
            'deleted_at' => now(),
        ]);
    }
}
