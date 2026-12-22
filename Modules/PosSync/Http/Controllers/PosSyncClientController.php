<?php

namespace Modules\PosSync\Http\Controllers;

use Modules\PosSync\Models\SyncClient;
use App\Http\Controllers\Controller;
use App\Models\User;
use Modules\PosSync\Services\PosPinger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Admin page "POS Sync Clients": issue, edit, revoke and rotate the
 * credentials POS businesses use for the sync API.
 */
class PosSyncClientController extends Controller
{
    public function __construct()
    {
        $this->middleware(['permission:manage_pos_sync']);
    }

    public function index()
    {
        $clients = SyncClient::with('owner')->orderByDesc('id')->paginate(20);
        $admin = get_admin();
        $sellers = User::where('user_type', 'seller')->with('shop')->orderBy('name')->get(['id', 'name', 'email']);

        return view('possync::admin.clients', compact('clients', 'admin', 'sellers'));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, true);
        $owner = User::findOrFail($data['owner_user_id']);

        try {
            [$client, $secret] = SyncClient::issue($owner, $data['name'], [
                'pos_webhook_url' => $data['pos_webhook_url'] ?? null,
                'allowed_ips' => $data['allowed_ips'],
            ]);
        } catch (InvalidArgumentException $e) {
            flash(translate($e->getMessage()))->error();

            return back()->withInput();
        }

        flash(translate('Sync client created. Copy the secret now: it is shown only once.'))->success();

        return redirect()->route('pos_sync.index')->with('sync_new_secret', ['key' => $client->key, 'secret' => $secret, 'name' => $client->name]);
    }

    public function update(Request $request, $id)
    {
        $client = SyncClient::findOrFail($id);
        $data = $this->validated($request, false);

        $client->name = $data['name'];
        $client->pos_webhook_url = $data['pos_webhook_url'] ?? null;
        $client->allowed_ips = $data['allowed_ips'];
        $client->save();

        flash(translate('Sync client updated.'))->success();

        return redirect()->route('pos_sync.index');
    }

    public function revoke($id)
    {
        $client = SyncClient::findOrFail($id);
        $client->status = SyncClient::STATUS_REVOKED;
        $client->save();

        flash(translate('Sync client revoked. The POS business can no longer sync.'))->success();

        return redirect()->route('pos_sync.index');
    }

    public function activate($id)
    {
        $client = SyncClient::findOrFail($id);
        $client->status = SyncClient::STATUS_ACTIVE;
        $client->save();

        flash(translate('Sync client activated.'))->success();

        return redirect()->route('pos_sync.index');
    }

    public function rotate($id)
    {
        $client = SyncClient::findOrFail($id);
        $secret = $client->rotateSecret();

        flash(translate('Secret rotated. Update it in the POS business now: the old secret no longer works.'))->success();

        return redirect()->route('pos_sync.index')->with('sync_new_secret', ['key' => $client->key, 'secret' => $secret, 'name' => $client->name]);
    }

    public function testPing($id, PosPinger $pinger)
    {
        $client = SyncClient::findOrFail($id);
        $result = $pinger->ping($client, 'test', ['message' => 'Test ping from the store admin']);

        if ($result['ok']) {
            flash(translate('Ping delivered to the POS business.'))->success();
        } else {
            flash(translate('Ping failed') . ': ' . ($result['status'] ? 'HTTP ' . $result['status'] . ' ' : '') . e((string) $result['error']))->error();
        }

        return redirect()->route('pos_sync.index');
    }

    private function validated(Request $request, bool $creating): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:191'],
            'pos_webhook_url' => ['nullable', 'url', 'max:500', 'regex:#/api/ecomsync/v1/ping/?$#'],
            'allowed_ips' => ['nullable', 'string', 'max:2000'],
        ];

        if ($creating) {
            $rules['owner_user_id'] = ['required', 'integer', Rule::exists('users', 'id')->whereIn('user_type', ['admin', 'seller'])];
        }

        $data = $request->validate($rules, [
            'pos_webhook_url.regex' => translate('The ping URL must end with /api/ecomsync/v1/ping'),
        ]);

        $ips = collect(preg_split('/[\s,]+/', (string) ($data['allowed_ips'] ?? ''), -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($ip) => trim($ip))
            ->unique()
            ->values();

        foreach ($ips as $ip) {
            // Single address or CIDR range (what IpUtils::checkIp accepts).
            [$address, $mask] = array_pad(explode('/', $ip, 2), 2, null);
            $maxMask = str_contains($address, ':') ? 128 : 32;
            $validMask = $mask === null || (ctype_digit($mask) && (int) $mask <= $maxMask);
            if (!filter_var($address, FILTER_VALIDATE_IP) || !$validMask) {
                throw ValidationException::withMessages(['allowed_ips' => translate('Invalid IP address or range') . ': ' . $ip]);
            }
        }

        $data['allowed_ips'] = $ips->isEmpty() ? null : $ips->all();

        return $data;
    }
}
