<?php

/*
|--------------------------------------------------------------------------
| POS sync bridge
|--------------------------------------------------------------------------
|
| Settings for the signed machine-to-machine API that POS businesses
| (UltimatePOS "EcomSync" module) use to sync with this store.
| Routes: routes/api_sync.php, mounted at /api/sync/v1.
|
*/

return [

    // Master switch. When false every sync endpoint answers 503.
    'enabled' => (bool) env('SYNC_ENABLED', false),

    // API version reported by the handshake.
    'api_version' => '1',

    // Allowed difference (seconds) between X-Sync-Timestamp and server time.
    'clock_skew' => (int) env('SYNC_CLOCK_SKEW', 300),

    // How long (seconds) a used nonce is remembered. Must be >= 2 * clock_skew.
    'nonce_ttl' => (int) env('SYNC_NONCE_TTL', 900),

    // Requests per minute per sync client.
    'rate_limit' => (int) env('SYNC_RATE_LIMIT', 120),

    // Timeout (seconds) for outgoing pings to a POS business.
    'ping_timeout' => (int) env('SYNC_PING_TIMEOUT', 10),

    // Features the handshake advertises. Later phases add entities here.
    'capabilities' => ['handshake', 'reference', 'products', 'stock', 'orders', 'sales', 'customers'],
];
