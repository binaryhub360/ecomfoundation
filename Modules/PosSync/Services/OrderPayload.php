<?php

namespace Modules\PosSync\Services;

use App\Models\Order;
use Modules\PosSync\Models\SyncOrderAck;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Store order as sent to the POS (Phase 4: web orders become POS sales).
 *
 *   id, code, created_at, updated_at (ISO-8601 UTC), order_from,
 *   delivery_status, payment_status, payment_type, shipping_type, note,
 *   customer {user_id, guest: bool, name, email, phone},
 *   shipping_address {name, email, phone, address, city, state, country, postal_code},
 *   lines [{id, product_id, variant, sku, quantity, unit_price, unit_tax,
 *           shipping_cost, coupon_discount, delivery_status}],
 *   totals {subtotal, tax, shipping, coupon_discount, grand_total},
 *   ack {pos_ref, acked_at} | null
 *
 * Line prices are per unit and exclude tax; money is a string with 2 decimals.
 */
class OrderPayload
{
    /** @param Collection<int, Order> $orders */
    public function many(Collection $orders): array
    {
        if ($orders->isEmpty()) {
            return [];
        }

        $ids = $orders->pluck('id')->all();

        $lines = DB::table('order_details as od')
            ->leftJoin('product_stocks as ps', function ($join) {
                $join->on('ps.product_id', '=', 'od.product_id')
                    ->whereRaw("ps.variant = COALESCE(od.variation, '')");
            })
            ->whereIn('od.order_id', $ids)
            ->orderBy('od.id')
            ->get(['od.id', 'od.order_id', 'od.product_id', 'od.variation', 'od.price', 'od.tax', 'od.shipping_cost',
                'od.coupon_discount', 'od.quantity', 'od.delivery_status', 'ps.sku'])
            ->unique('id')
            ->groupBy('order_id');

        $users = User::whereIn('id', $orders->pluck('user_id')->filter()->unique())->get(['id', 'name', 'email', 'phone'])->keyBy('id');
        $acks = SyncOrderAck::whereIn('order_id', $ids)->get()->keyBy('order_id');

        return $orders->map(fn (Order $order) => $this->one($order, $lines->get($order->id, collect()), $users, $acks))->values()->all();
    }

    public function single(Order $order): array
    {
        return $this->many(collect([$order]))[0];
    }

    private function one(Order $order, Collection $lines, Collection $users, Collection $acks): array
    {
        $address = json_decode((string) $order->shipping_address, true) ?: [];
        $user = $order->user_id ? $users->get($order->user_id) : null;
        $time = fn ($value) => $value ? $value->copy()->utc()->toIso8601ZuluString() : null;
        $ack = $acks->get($order->id);

        $payloadLines = $lines->map(function ($line) {
            $qty = max(1, (int) $line->quantity);

            return [
                'id' => (int) $line->id,
                'product_id' => (int) $line->product_id,
                'variant' => (string) ($line->variation ?? ''),
                'sku' => $line->sku,
                'quantity' => (int) $line->quantity,
                'unit_price' => $this->money((float) $line->price / $qty),
                'unit_tax' => $this->money((float) $line->tax / $qty),
                'shipping_cost' => $this->money($line->shipping_cost),
                'coupon_discount' => $this->money($line->coupon_discount),
                'delivery_status' => $line->delivery_status,
            ];
        })->values();

        return [
            'id' => (int) $order->id,
            'code' => (string) $order->code,
            'created_at' => $time($order->created_at),
            'updated_at' => $time($order->updated_at),
            'order_from' => $order->order_from,
            'delivery_status' => $order->delivery_status ?: 'pending',
            'payment_status' => $order->payment_status ?: 'unpaid',
            'payment_type' => $order->payment_type,
            'shipping_type' => $order->shipping_type,
            'note' => $order->order_note,
            'customer' => [
                'user_id' => $user ? (int) $user->id : null,
                'guest' => $user === null,
                'name' => $user->name ?? ($address['name'] ?? null),
                'email' => $user->email ?? ($address['email'] ?? null),
                'phone' => ($address['phone'] ?? null) ?: ($user->phone ?? null),
            ],
            'shipping_address' => [
                'name' => $address['name'] ?? null,
                'email' => $address['email'] ?? null,
                'phone' => $address['phone'] ?? null,
                'address' => $address['address'] ?? null,
                'city' => $address['city'] ?? null,
                'state' => $address['state'] ?? null,
                'country' => $address['country'] ?? null,
                'postal_code' => $address['postal_code'] ?? null,
            ],
            'lines' => $payloadLines->all(),
            'totals' => [
                'subtotal' => $this->money($lines->sum(fn ($l) => (float) $l->price)),
                'tax' => $this->money($lines->sum(fn ($l) => (float) $l->tax)),
                'shipping' => $this->money($lines->sum(fn ($l) => (float) $l->shipping_cost)),
                'coupon_discount' => $this->money($order->coupon_discount),
                'grand_total' => $this->money($order->grand_total),
            ],
            'ack' => $ack ? ['pos_ref' => $ack->pos_ref, 'acked_at' => $time($ack->acked_at)] : null,
        ];
    }

    private function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
