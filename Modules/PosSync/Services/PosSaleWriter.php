<?php

namespace Modules\PosSync\Services;

use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\ProductStock;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes a POS sale as a store order (decision D6; Phase 5).
 *
 * - order_from 'pos', seller = the client's owner, delivered on the spot.
 * - No stock change: the POS is the stock master and pushes its stock.
 * - No commission, affiliate or club points (N1): commission_calculated = 1.
 * - The customer is the linked store customer (ecom_user_id), else one with the same email, otherwise the
 *   client's "POS walk-in" store user; the POS contact details are kept in
 *   the order's shipping address.
 * - Lines are matched by SKU among the owner's products; lines without a
 *   store product are left out and reported back.
 * - Idempotent by (client, ref): a resend updates the same order; status
 *   "cancelled" cancels it.
 *
 * Item: {ref, invoice_no, date, status: final|cancelled,
 *        customer {ecom_user_id?, name, email, phone, address, city, state, country, postal_code},
 *        lines [{sku, quantity, unit_price, unit_tax}],
 *        totals {discount, shipping, grand_total},
 *        payment_status: paid|due|partial, payment_method, note}
 */
class PosSaleWriter
{
    public function __construct(private SyncScope $scope)
    {
    }

    public function upsert(array $item): array
    {
        $ref = isset($item['ref']) ? mb_substr((string) $item['ref'], 0, 100) : null;

        if ($error = $this->validate($item)) {
            return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'invalid', 'message' => $error]];
        }

        $hash = hash('sha256', json_encode($item));
        $link = DB::table('sync_pos_orders')->where('sync_client_id', $this->scope->client()->id)->where('pos_ref', $ref)->first();
        if ($link && $link->content_hash === $hash && Order::whereKey($link->order_id)->exists()) {
            return ['ref' => $ref, 'ok' => true, 'created' => false, 'unchanged' => true, 'ecom_id' => (int) $link->order_id, 'skipped_lines' => []];
        }

        [$lines, $skipped] = $this->resolveLines($item['lines']);
        if ($lines === []) {
            return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'no_store_products', 'message' => 'None of the sold items is a product of this owner in the store.'], 'skipped_lines' => $skipped];
        }

        try {
            return DB::transaction(function () use ($item, $ref, $hash, $link, $lines, $skipped) {
                $order = $link ? Order::find($link->order_id) : null;
                $created = $order === null;
                $order = $this->writeOrder($order, $item, $lines, $skipped);

                DB::table('sync_pos_orders')->updateOrInsert(
                    ['sync_client_id' => $this->scope->client()->id, 'pos_ref' => $ref],
                    ['order_id' => $order->id, 'content_hash' => $hash, 'updated_at' => now(), 'created_at' => $link->created_at ?? now()]
                );

                return ['ref' => $ref, 'ok' => true, 'created' => $created, 'ecom_id' => (int) $order->id, 'code' => $order->code, 'skipped_lines' => $skipped];
            });
        } catch (Throwable $e) {
            report($e);

            return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'write_failed', 'message' => Str::limit($e->getMessage(), 300)]];
        }
    }

    /** The POS sale was deleted: cancel its store order. Unknown refs are reported, not errors for the batch. */
    public function cancel(string $ref): array
    {
        $link = DB::table('sync_pos_orders')->where('sync_client_id', $this->scope->client()->id)->where('pos_ref', $ref)->first();
        $order = $link ? Order::where('seller_id', $this->scope->ownerId())->find($link->order_id) : null;
        if (!$order) {
            return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'not_found', 'message' => 'No store order for this POS sale.']];
        }

        DB::transaction(function () use ($order, $link) {
            $order->delivery_status = 'cancelled';
            $order->save();
            OrderDetail::where('order_id', $order->id)->update(['delivery_status' => 'cancelled']);
            DB::table('sync_pos_orders')->where('id', $link->id)->update(['content_hash' => null, 'updated_at' => now()]);
        });

        return ['ref' => $ref, 'ok' => true, 'ecom_id' => (int) $order->id];
    }

    private function validate(array $item): ?string
    {
        if (empty($item['ref']) || !is_scalar($item['ref'])) {
            return 'ref is required.';
        }
        if (!in_array($item['status'] ?? null, ['final', 'cancelled'], true)) {
            return 'status must be final or cancelled.';
        }
        if (empty($item['lines']) || !is_array($item['lines']) || !array_is_list($item['lines'])) {
            return 'lines must be a non-empty list.';
        }
        foreach ($item['lines'] as $line) {
            if (!is_array($line) || empty($line['sku']) || !is_numeric($line['quantity'] ?? null) || (float) $line['quantity'] <= 0
                || !is_numeric($line['unit_price'] ?? null) || !is_numeric($line['unit_tax'] ?? 0)) {
                return 'each line needs sku, quantity > 0, unit_price and unit_tax.';
            }
        }
        if (!is_numeric($item['totals']['grand_total'] ?? null)) {
            return 'totals.grand_total is required.';
        }
        try {
            Carbon::parse((string) ($item['date'] ?? ''));
        } catch (Throwable $e) {
            return 'date must be an ISO-8601 time.';
        }

        return null;
    }

    /** @return array{0: array, 1: array} [lines with product_stock, skipped skus] */
    private function resolveLines(array $lines): array
    {
        $skus = collect($lines)->pluck('sku')->map(fn ($s) => trim((string) $s))->unique()->values();
        $stocks = ProductStock::query()
            ->whereIn('sku', $skus)
            ->whereIn('product_id', $this->scope->products()->select('products.id'))
            ->get()
            ->groupBy(fn ($s) => mb_strtolower($s->sku));

        $resolved = [];
        $skipped = [];
        foreach ($lines as $line) {
            $matches = $stocks->get(mb_strtolower(trim((string) $line['sku'])), collect());
            if ($matches->count() !== 1) {
                $skipped[] = (string) $line['sku'];
                continue;
            }
            $resolved[] = $line + ['_stock' => $matches->first()];
        }

        return [$resolved, array_values(array_unique($skipped))];
    }

    private function writeOrder(?Order $order, array $item, array $lines, array $skipped): Order
    {
        $client = $this->scope->client();
        $ownerId = $this->scope->ownerId();
        $customer = $this->customer($item['customer'] ?? []);
        $cancelled = $item['status'] === 'cancelled';
        $paid = ($item['payment_status'] ?? 'due') === 'paid';
        $date = Carbon::parse((string) $item['date'])->setTimezone(config('app.timezone'));
        $address = json_encode($this->address($item['customer'] ?? []));
        $grand = round((float) $item['totals']['grand_total'], 2);

        $note = trim(implode(' ', array_filter([
            'POS sale ' . ($item['invoice_no'] ?? $item['ref']) . '.',
            $skipped ? 'Items not in the store: ' . implode(', ', $skipped) . '.' : null,
            isset($item['note']) ? Str::limit((string) $item['note'], 150) : null,
        ])));

        if (!$order) {
            $combined = new CombinedOrder;
            $combined->user_id = $customer->id;
            $combined->shipping_address = $address;
            $combined->grand_total = $grand;
            $combined->save();

            $order = new Order;
            $order->combined_order_id = $combined->id;
            $order->code = $this->code($item);
            $order->date = $date->timestamp;
            $order->created_at = $date;
        }

        $order->user_id = $customer->id;
        $order->seller_id = $ownerId;
        $order->shipping_address = $address;
        $order->shipping_type = 'home_delivery';
        $order->order_from = 'pos';
        $order->delivery_status = $cancelled ? 'cancelled' : 'delivered';
        $order->payment_type = Str::limit('pos_' . Str::snake((string) ($item['payment_method'] ?? 'cash')), 20, '');
        $order->payment_status = $paid ? 'paid' : 'unpaid';
        $order->grand_total = $grand;
        $order->coupon_discount = round((float) ($item['totals']['discount'] ?? 0), 2);
        $order->order_note = Str::limit($note, 250, '');
        $order->commission_calculated = 1; // N1: POS sales earn no commission / affiliate / club points
        $order->viewed = 1;
        $order->delivery_viewed = 1;
        $order->payment_status_viewed = 1;
        $order->save();

        // Replace the lines (a POS sale edit may add, remove or change items).
        OrderDetail::where('order_id', $order->id)->delete();
        $shipping = round((float) ($item['totals']['shipping'] ?? 0), 2);
        foreach (array_values($lines) as $i => $line) {
            $qty = (float) $line['quantity'];
            $detail = new OrderDetail;
            $detail->order_id = $order->id;
            $detail->seller_id = $ownerId;
            $detail->product_id = $line['_stock']->product_id;
            $detail->variation = (string) $line['_stock']->variant;
            $detail->price = round((float) $line['unit_price'] * $qty, 2);
            $detail->tax = round((float) ($line['unit_tax'] ?? 0) * $qty, 2);
            $detail->shipping_cost = $i === 0 ? $shipping : 0;
            $detail->quantity = (int) ceil($qty);
            $detail->payment_status = $paid ? 'paid' : 'unpaid';
            $detail->delivery_status = $cancelled ? 'cancelled' : 'delivered';
            $detail->shipping_type = 'home_delivery';
            $detail->save();
        }

        if ($order->combined_order_id) {
            CombinedOrder::whereKey($order->combined_order_id)->update(['grand_total' => $grand, 'user_id' => $customer->id, 'shipping_address' => $address]);
        }

        return $order;
    }

    /** Store customer with the POS contact's email, else the client's walk-in user. */
    private function customer(array $c): User
    {
        // Linked by the POS (Phase 6): that store customer.
        if (!empty($c['ecom_user_id'])) {
            $linked = User::where('user_type', 'customer')->find((int) $c['ecom_user_id']);
            if ($linked && !Str::endsWith((string) $linked->email, '@pos-sync.invalid')) {
                return $linked;
            }
        }

        $email = trim((string) ($c['email'] ?? ''));
        if ($email !== '') {
            $user = User::where('email', $email)->where('user_type', 'customer')->first();
            if ($user) {
                return $user;
            }
        }

        $client = $this->scope->client();
        $walkin = $client->walkin_user_id ? User::find($client->walkin_user_id) : null;
        if (!$walkin) {
            $walkin = User::forceCreate([
                'name' => 'POS walk-in customer (' . Str::limit($client->name, 60, '') . ')',
                'email' => 'pos-walkin-' . $client->id . '-' . Str::lower(Str::random(6)) . '@pos-sync.invalid',
                'password' => Hash::make(Str::random(40)),
                'user_type' => 'customer',
                'banned' => 1, // never logs in
            ]);
            $client->walkin_user_id = $walkin->id;
            $client->save();
        }

        return $walkin;
    }

    /** All keys the store's order pages read from shipping_address. */
    private function address(array $c): array
    {
        $value = fn ($k, $default = '') => Str::limit(trim((string) ($c[$k] ?? '')), 191, '') ?: $default;

        return [
            'name' => $value('name', 'Walk-in customer'),
            'email' => $value('email'),
            'phone' => $value('phone'),
            'address' => $value('address', 'POS sale'),
            'country' => $value('country'),
            'state' => $value('state'),
            'city' => $value('city'),
            'postal_code' => $value('postal_code'),
        ];
    }

    private function code(array $item): string
    {
        $base = 'POS' . $this->scope->client()->id . '-' . preg_replace('/[^A-Za-z0-9\-]/', '', (string) ($item['invoice_no'] ?? $item['ref']));
        $code = $base;
        for ($i = 2; Order::where('code', $code)->exists(); $i++) {
            $code = $base . '-' . $i;
        }

        return $code;
    }
}
