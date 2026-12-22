<?php

namespace Modules\PosSync\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Modules\PosSync\Services\SyncResponse;
use Modules\PosSync\Services\SyncScope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * Store customers for the calling client (Phase 6; customers are linked per vendor).
 *
 *   GET /customers/changes?cursor=&limit=   customers this owner may see, oldest change first
 *   PUT /customers  {items: [{ref, name, email, phone, address, city, state, country, postal_code}], create: bool}
 *
 * Visibility: the admin's client sees every store customer; a seller's client
 * only customers who ordered from that seller (they appear when the first
 * order is placed). The POS walk-in users of Phase 5 are never listed.
 *
 * The store owns a customer's profile: PUT only links a POS customer to the
 * store account with the same email, and creates an account (no password the
 * customer knows, not verified, no mail sent) only when "create" is true.
 * Existing accounts are never changed. Emails of non-customer accounts
 * (admin, staff, sellers) are refused.
 */
class CustomerController extends Controller
{
    public const MAX_LIMIT = 100;
    public const MAX_BATCH = 100;
    public const WALKIN_DOMAIN = '@pos-sync.invalid';

    public function changes(Request $request)
    {
        $scope = $this->scope($request);
        $limit = max(1, min(self::MAX_LIMIT, (int) $request->query('limit', 50)));
        $cursor = $this->decodeCursor((string) $request->query('cursor', ''));
        if ($cursor === false) {
            return SyncResponse::error(422, 'invalid_cursor', 'The cursor is not valid.');
        }

        $query = User::query()
            ->where('users.user_type', 'customer')
            ->where('users.email', 'not like', '%' . self::WALKIN_DOMAIN);

        if ($scope->isAdmin()) {
            $changedAt = 'COALESCE(users.updated_at, users.created_at)';
            $bindings = [];
        } else {
            // A customer becomes visible to a seller with their first order from that seller.
            $orders = '(SELECT MIN(o.created_at) FROM orders o WHERE o.user_id = users.id AND o.seller_id = ?)';
            $query->whereExists(fn ($q) => $q->from('orders as o')->whereColumn('o.user_id', 'users.id')->where('o.seller_id', $scope->ownerId()));
            $changedAt = "GREATEST(COALESCE(users.updated_at, users.created_at), COALESCE({$orders}, users.created_at))";
            $bindings = [$scope->ownerId()];
        }

        $query->select('users.*')
            ->selectRaw("{$changedAt} AS sync_changed_at", $bindings)
            ->orderByRaw("{$changedAt} ASC", $bindings)
            ->orderBy('users.id');

        if ($cursor['t'] !== null) {
            $query->whereRaw("({$changedAt} > ? OR ({$changedAt} = ? AND users.id > ?))",
                array_merge($bindings, [$cursor['t']], $bindings, [$cursor['t'], $cursor['i']]));
        }

        $users = $query->limit($limit + 1)->get();
        $hasMore = $users->count() > $limit;
        $users = $users->take($limit);

        $last = $users->last();
        $next = ['t' => $last ? (string) $last->sync_changed_at : $cursor['t'], 'i' => $last ? (int) $last->id : $cursor['i']];
        $safe = now()->subSeconds(5)->format('Y-m-d H:i:s');
        if (!$hasMore && $next['t'] !== null && $next['t'] >= $safe) {
            $next['t'] = $safe;
            $next['i'] = 0;
        }

        return SyncResponse::ok(['customers' => $users->map(fn (User $u) => $this->payload($u))->values()], [
            'next_cursor' => base64_encode(json_encode($next)),
            'has_more' => $hasMore,
            'server_time' => now()->utc()->toIso8601ZuluString(),
        ]);
    }

    public function upsert(Request $request)
    {
        $items = $request->input('items');
        if (!is_array($items) || $items === [] || count($items) > self::MAX_BATCH || !array_is_list($items)) {
            return SyncResponse::error(422, 'invalid', 'items must be a list of 1 to ' . self::MAX_BATCH . ' customers.');
        }
        $create = (bool) $request->input('create', false);

        $results = [];
        foreach ($items as $item) {
            $results[] = is_array($item) ? $this->linkOrCreate($item, $create) : ['ref' => null, 'ok' => false, 'error' => ['code' => 'invalid', 'message' => 'item must be an object']];
        }

        return SyncResponse::ok(['results' => $results]);
    }

    private function linkOrCreate(array $item, bool $create): array
    {
        $ref = isset($item['ref']) && is_scalar($item['ref']) ? mb_substr((string) $item['ref'], 0, 100) : null;
        $email = Str::lower(trim((string) ($item['email'] ?? '')));

        if (!$ref || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || Str::endsWith($email, self::WALKIN_DOMAIN)) {
            return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'invalid', 'message' => 'ref and a valid email are required.']];
        }

        $user = User::where('email', $email)->first();
        if ($user) {
            if ($user->user_type !== 'customer') {
                return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'email_in_use', 'message' => 'This email belongs to a staff or seller account.']];
            }

            return ['ref' => $ref, 'ok' => true, 'created' => false, 'ecom_id' => (int) $user->id, 'customer' => $this->payload($user)];
        }

        if (!$create) {
            return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'not_found', 'message' => 'No store customer has this email.']];
        }

        $name = trim((string) ($item['name'] ?? '')) ?: Str::before($email, '@');
        try {
            $user = DB::transaction(fn () => User::forceCreate([
                'name' => Str::limit($name, 191, ''),
                'email' => $email,
                'password' => Hash::make(Str::random(40)), // the customer sets a password via "forgot password"
                'user_type' => 'customer',
                'phone' => Str::limit(trim((string) ($item['phone'] ?? '')), 20, '') ?: null,
                'address' => Str::limit(trim((string) ($item['address'] ?? '')), 300, '') ?: null,
                'city' => Str::limit(trim((string) ($item['city'] ?? '')), 30, '') ?: null,
                'state' => Str::limit(trim((string) ($item['state'] ?? '')), 30, '') ?: null,
                'country' => Str::limit(trim((string) ($item['country'] ?? '')), 30, '') ?: null,
                'postal_code' => Str::limit(trim((string) ($item['postal_code'] ?? '')), 20, '') ?: null,
            ]));
        } catch (Throwable $e) {
            report($e);

            return ['ref' => $ref, 'ok' => false, 'error' => ['code' => 'write_failed', 'message' => Str::limit($e->getMessage(), 300)]];
        }

        return ['ref' => $ref, 'ok' => true, 'created' => true, 'ecom_id' => (int) $user->id, 'customer' => $this->payload($user)];
    }

    private function payload(User $u): array
    {
        return [
            'id' => (int) $u->id,
            'name' => (string) $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'address' => $u->address,
            'city' => $u->city,
            'state' => $u->state,
            'country' => $u->country,
            'postal_code' => $u->postal_code,
            'banned' => (bool) $u->banned,
            'updated_at' => ($u->updated_at ?? $u->created_at)?->copy()->utc()->toIso8601ZuluString(),
        ];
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
            } catch (Throwable $e) {
                return false;
            }
        }

        return ['t' => $time, 'i' => (int) ($data['i'] ?? 0)];
    }
}
