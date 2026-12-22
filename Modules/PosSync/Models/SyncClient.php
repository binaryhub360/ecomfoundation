<?php

namespace Modules\PosSync\Models;

use App\Models\User;
use App\Traits\PreventDemoModeChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A POS business allowed to call the sync API (/api/sync/v1).
 *
 * The client is owned by one user: the store admin or a seller. Everything
 * the client reads or writes is limited to that owner's records by
 * Modules\PosSync\Services\SyncScope.
 *
 * The secret is stored encrypted (not hashed) because the server needs the
 * plain value to verify request signatures. It is shown once, on issue or
 * rotation.
 */
class SyncClient extends Model
{
    use PreventDemoModeChanges;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    protected $fillable = ['owner_user_id', 'name', 'status', 'allowed_ips', 'pos_webhook_url'];

    protected $hidden = ['secret_encrypted'];

    protected $casts = [
        'allowed_ips' => 'array',
        'last_seen_at' => 'datetime',
        'stock_since' => 'datetime',
    ];

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Create a client for $owner. Returns [SyncClient, plain secret].
     *
     * @return array{0: SyncClient, 1: string}
     */
    public static function issue(User $owner, string $name, array $attributes = []): array
    {
        if (!in_array($owner->user_type, ['admin', 'seller'], true)) {
            throw new InvalidArgumentException('A sync client must belong to the admin or a seller.');
        }

        // Admin products and orders carry the id of the first admin account
        // (get_admin()), so an admin client must be owned by that account.
        if ($owner->user_type === 'admin' && (int) optional(get_admin())->id !== (int) $owner->id) {
            throw new InvalidArgumentException('An admin sync client must belong to the main admin account.');
        }

        $secret = static::generateSecret();

        $client = new static(array_merge($attributes, [
            'owner_user_id' => $owner->id,
            'name' => $name,
            'status' => self::STATUS_ACTIVE,
        ]));
        $client->key = static::generateKey();
        $client->secret_encrypted = Crypt::encryptString($secret);
        $client->save();

        return [$client, $secret];
    }

    /** Replace the secret. Returns the new plain secret. */
    public function rotateSecret(): string
    {
        $secret = static::generateSecret();
        $this->secret_encrypted = Crypt::encryptString($secret);
        $this->save();

        return $secret;
    }

    public function secret(): string
    {
        return Crypt::decryptString($this->secret_encrypted);
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public static function generateKey(): string
    {
        do {
            $key = 'eck_' . Str::random(40);
        } while (static::where('key', $key)->exists());

        return $key;
    }

    public static function generateSecret(): string
    {
        return Str::random(64);
    }
}
