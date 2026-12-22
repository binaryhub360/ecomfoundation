<?php

namespace Modules\PosSync\Http\Middleware;

use Modules\PosSync\Models\SyncClient;
use Modules\PosSync\Services\SyncResponse;
use Modules\PosSync\Services\SyncScope;
use Modules\PosSync\Services\SyncSigner;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Authenticates requests to the sync API (Modules/PosSync/Routes/api.php).
 *
 * Checks, in order: API enabled, client key, client active, IP allowlist,
 * timestamp within the allowed clock skew, nonce format, HMAC signature,
 * nonce not seen before. The nonce is recorded only after the signature is
 * verified, so unsigned traffic cannot use up nonces.
 *
 * On success the request carries the attributes "sync_client" and
 * "sync_scope" (Modules\PosSync\Services\SyncScope).
 */
class VerifySyncSignature
{
    public function handle(Request $request, Closure $next)
    {
        if (!config('sync.enabled')) {
            return SyncResponse::error(503, 'sync_disabled', 'The sync API is disabled.');
        }

        $key = (string) $request->header(SyncSigner::HEADER_KEY, '');
        $client = $key !== '' ? SyncClient::where('key', $key)->first() : null;

        if (!$client || !$client->isUsable()) {
            return SyncResponse::error(401, 'invalid_client', 'Unknown or revoked sync client.');
        }

        $allowedIps = array_values(array_filter((array) $client->allowed_ips));
        if ($allowedIps !== [] && !IpUtils::checkIp((string) $request->ip(), $allowedIps)) {
            return SyncResponse::error(403, 'ip_not_allowed', 'This IP address is not allowed for the sync client.');
        }

        $timestamp = (string) $request->header(SyncSigner::HEADER_TIMESTAMP, '');
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > (int) config('sync.clock_skew', 300)) {
            return SyncResponse::error(401, 'stale_request', 'Missing or out-of-range request timestamp.');
        }

        $nonce = (string) $request->header(SyncSigner::HEADER_NONCE, '');
        if (!preg_match('/^[A-Za-z0-9\-]{16,64}$/', $nonce)) {
            return SyncResponse::error(401, 'invalid_nonce', 'Missing or malformed request nonce.');
        }

        try {
            $secret = $client->secret();
        } catch (Throwable $e) {
            Log::error('Sync client secret cannot be decrypted (APP_KEY changed?)', ['client_id' => $client->id]);

            return SyncResponse::error(401, 'invalid_client', 'Unknown or revoked sync client.');
        }

        $canonical = SyncSigner::canonical(
            $request->getMethod(),
            $this->endpoint($request),
            $request->query(),
            $timestamp,
            $nonce,
            (string) $request->getContent()
        );

        if (!SyncSigner::verify($secret, $canonical, (string) $request->header(SyncSigner::HEADER_SIGNATURE, ''))) {
            return SyncResponse::error(401, 'invalid_signature', 'Request signature does not match.');
        }

        $claimed = DB::table('sync_nonces')->insertOrIgnore([
            'client_id' => $client->id,
            'nonce' => $nonce,
            'created_at' => now(),
        ]);
        if ($claimed !== 1) {
            return SyncResponse::error(401, 'replayed_request', 'This request was already processed.');
        }

        try {
            $scope = SyncScope::forClient($client);
        } catch (Throwable $e) {
            return SyncResponse::error(403, 'invalid_owner', 'The owner of this sync client is not the admin or a seller.');
        }

        $this->touch($client, (string) $request->ip());

        $request->attributes->set('sync_client', $client);
        $request->attributes->set('sync_scope', $scope);

        return $next($request);
    }

    /** Path relative to the sync API root, e.g. "/handshake". */
    private function endpoint(Request $request): string
    {
        $path = trim($request->path(), '/');
        $prefix = SyncSigner::API_PREFIX;

        if (Str::startsWith($path, $prefix)) {
            $path = substr($path, strlen($prefix));
        }

        return '/' . trim($path, '/');
    }

    /** Record last use, at most once a minute (query update: no demo-mode guard, no events). */
    private function touch(SyncClient $client, string $ip): void
    {
        if ($client->last_seen_at && $client->last_seen_at->gt(now()->subMinute()) && $client->last_seen_ip === $ip) {
            return;
        }

        SyncClient::whereKey($client->id)->update(['last_seen_at' => now(), 'last_seen_ip' => $ip]);
    }
}
