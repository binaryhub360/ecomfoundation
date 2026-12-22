<?php

namespace Modules\PosSync\Services;

use App\Models\Order;
use App\Models\Product;
use Modules\PosSync\Models\SyncClient;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * The only source of queries for sync controllers. Every query is limited to
 * the records of the calling client's owner:
 *
 *   admin owner  -> products added_by 'admin', orders whose seller is the admin
 *   seller owner -> products of that seller, orders whose seller is that seller
 *
 * A sync controller must never query Product / Order / ProductStock directly.
 */
class SyncScope
{
    public function __construct(private SyncClient $client, private User $owner)
    {
    }

    public static function forClient(SyncClient $client): self
    {
        $owner = $client->owner;

        if (!$owner || !in_array($owner->user_type, ['admin', 'seller'], true)) {
            throw new RuntimeException('Sync client owner is missing or is not the admin or a seller.');
        }

        return new self($client, $owner);
    }

    public function client(): SyncClient
    {
        return $this->client;
    }

    public function owner(): User
    {
        return $this->owner;
    }

    public function ownerId(): int
    {
        return (int) $this->owner->id;
    }

    public function isAdmin(): bool
    {
        return $this->owner->user_type === 'admin';
    }

    public function products(): Builder
    {
        $query = Product::query();

        return $this->isAdmin()
            ? $query->where('products.added_by', 'admin')
            : $query->where('products.added_by', 'seller')->where('products.user_id', $this->ownerId());
    }

    public function orders(): Builder
    {
        return Order::query()->where('orders.seller_id', $this->ownerId());
    }

    public function ownsProduct(Product $product): bool
    {
        return $this->isAdmin()
            ? $product->added_by === 'admin'
            : $product->added_by === 'seller' && (int) $product->user_id === $this->ownerId();
    }

    public function ownsOrder(Order $order): bool
    {
        return (int) $order->seller_id === $this->ownerId();
    }
}
