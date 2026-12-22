<?php

namespace Modules\PosSync\Tests\Feature;

use Modules\PosSync\Models\SyncClient;
use App\Models\User;
use Modules\PosSync\Services\SyncSigner;

/** Helpers for sync API tests (use with DatabaseTransactions). */
trait SyncTestHelpers
{
    protected function mainAdmin(): User
    {
        return get_admin() ?? $this->makeUser('admin');
    }

    /** @return array{0: SyncClient, 1: string} */
    protected function issueClient(?User $owner = null, array $attributes = []): array
    {
        return SyncClient::issue($owner ?? $this->mainAdmin(), 'Test POS', $attributes);
    }

    /**
     * Send a request to the sync API, signed by $client.
     * $override replaces individual headers after signing (to forge requests).
     */
    protected function signedCall(SyncClient $client, string $secret, string $method, string $endpoint, array $query = [], string $body = '', array $override = [], ?string $sentBody = null)
    {
        $headers = SyncSigner::headers($client->key, $secret, $method, $endpoint, $query, $body, 'pos');
        $headers = array_merge($headers, $override);

        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $uri = '/' . SyncSigner::API_PREFIX . '/' . ltrim($endpoint, '/');
        if ($query !== []) {
            $uri .= '?' . http_build_query($query);
        }

        return $this->call($method, $uri, [], [], [], $server, $sentBody ?? $body);
    }
}
