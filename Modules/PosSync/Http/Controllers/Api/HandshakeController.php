<?php

namespace Modules\PosSync\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Modules\PosSync\Services\SyncResponse;
use Modules\PosSync\Services\SyncScope;
use Illuminate\Http\Request;
use Throwable;

/**
 * GET /api/sync/v1/handshake
 *
 * Lets a POS business check its credentials and learn who it syncs as
 * (admin or which seller), the store currency, server time and which sync
 * capabilities this store offers.
 */
class HandshakeController extends Controller
{
    public function __invoke(Request $request)
    {
        /** @var SyncScope $scope */
        $scope = $request->attributes->get('sync_scope');
        $owner = $scope->owner();
        $client = $scope->client();

        try {
            $currency = get_system_default_currency();
            $currencyData = ['code' => $currency->code, 'symbol' => $currency->symbol];
        } catch (Throwable $e) {
            $currencyData = null;
        }

        return SyncResponse::ok([
            'api_version' => (string) config('sync.api_version'),
            'server_time' => now()->utc()->toIso8601ZuluString(),
            'store' => [
                'name' => get_setting('website_name') ?: config('app.name'),
                'url' => config('app.url'),
            ],
            'owner' => [
                'id' => (int) $owner->id,
                'type' => $scope->isAdmin() ? 'admin' : 'seller',
                'name' => $owner->name,
                'shop_name' => $scope->isAdmin() ? null : optional($owner->shop)->name,
            ],
            'currency' => $currencyData,
            'client' => [
                'name' => $client->name,
                'ping_url' => $client->pos_webhook_url,
            ],
            'capabilities' => array_values((array) config('sync.capabilities', [])),
        ]);
    }
}
