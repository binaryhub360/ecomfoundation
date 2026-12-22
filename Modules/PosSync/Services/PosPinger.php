<?php

namespace Modules\PosSync\Services;

use Modules\PosSync\Models\SyncClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends a signed "ping" to a POS business (EcomSync module), telling it that
 * something changed so it can pull right away instead of at its next run.
 * Pings are hints only: POS also polls on its schedule, so a lost ping
 * delays a sync but never loses data.
 *
 * The POS endpoint is POST {pos}/api/ecomsync/v1/ping, signed with the
 * client's own key/secret and X-Sync-Origin: ecom.
 */
class PosPinger
{
    /** Route prefix of the POS EcomSync API; the signed endpoint is relative to it. */
    public const POS_API_PREFIX = 'api/ecomsync/v1';

    /**
     * @return array{ok: bool, status: int|null, error: string|null}
     */
    public function ping(SyncClient $client, string $event, array $data = []): array
    {
        $url = (string) $client->pos_webhook_url;
        if ($url === '') {
            return ['ok' => false, 'status' => null, 'error' => 'No POS ping URL is configured for this client.'];
        }

        $body = json_encode([
            'event' => $event,
            'sent_at' => now()->utc()->toIso8601ZuluString(),
            'data' => (object) $data,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        try {
            $headers = SyncSigner::headers(
                $client->key,
                $client->secret(),
                'POST',
                self::endpointFromUrl($url),
                $query,
                $body,
                'ecom'
            );

            $response = Http::withHeaders($headers + ['Accept' => 'application/json'])
                ->timeout((int) config('sync.ping_timeout', 10))
                ->withBody($body, 'application/json')
                ->post($url);

            if ($response->successful()) {
                return ['ok' => true, 'status' => $response->status(), 'error' => null];
            }

            return ['ok' => false, 'status' => $response->status(), 'error' => Str::limit((string) $response->body(), 500)];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => null, 'error' => Str::limit($e->getMessage(), 500)];
        }
    }

    /** "https://pos.example/sub/api/ecomsync/v1/ping" -> "/ping" */
    public static function endpointFromUrl(string $url): string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $position = strpos($path, self::POS_API_PREFIX);

        if ($position !== false) {
            $path = substr($path, $position + strlen(self::POS_API_PREFIX));
        }

        return '/' . trim($path, '/');
    }
}
