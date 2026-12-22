<?php

namespace Modules\PosSync\Tests\Feature;

use Modules\PosSync\Models\SyncClient;
use Modules\PosSync\Services\SyncSigner;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * VerifySyncSignature: only correctly signed, fresh, non-replayed requests
 * from an active client reach the sync API.
 */
class SyncAuthenticationTest extends TestCase
{
    use DatabaseTransactions;
    use SyncTestHelpers;

    public function test_valid_request_returns_handshake_for_admin(): void
    {
        [$client, $secret] = $this->issueClient();

        $this->signedCall($client, $secret, 'GET', '/handshake')
            ->assertOk()
            ->assertJsonPath('data.api_version', '1')
            ->assertJsonPath('data.owner.type', 'admin')
            ->assertJsonPath('data.owner.id', (int) $this->mainAdmin()->id)
            ->assertJsonPath('errors', []);

        $this->assertNotNull($client->fresh()->last_seen_at);
    }

    public function test_handshake_identifies_seller_owner(): void
    {
        $seller = $this->makeUser('seller');
        [$client, $secret] = $this->issueClient($seller);

        $this->signedCall($client, $secret, 'GET', '/handshake')
            ->assertOk()
            ->assertJsonPath('data.owner.type', 'seller')
            ->assertJsonPath('data.owner.id', (int) $seller->id);
    }

    public function test_sync_routes_do_not_require_system_key_or_sanctum(): void
    {
        [$client, $secret] = $this->issueClient();

        // No System-Key header and no bearer token: still accepted.
        $this->signedCall($client, $secret, 'GET', '/handshake')->assertOk();
    }

    public function test_missing_credentials_are_rejected(): void
    {
        $this->getJson('/api/sync/v1/handshake')
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'invalid_client');
    }

    public function test_unknown_key_is_rejected(): void
    {
        [$client, $secret] = $this->issueClient();

        $this->signedCall($client, $secret, 'GET', '/handshake', [], '', [SyncSigner::HEADER_KEY => 'eck_unknown'])
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'invalid_client');
    }

    public function test_wrong_secret_is_rejected(): void
    {
        [$client] = $this->issueClient();

        $this->signedCall($client, 'not-the-secret', 'GET', '/handshake')
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'invalid_signature');
    }

    public function test_revoked_client_is_rejected(): void
    {
        [$client, $secret] = $this->issueClient();
        $client->status = SyncClient::STATUS_REVOKED;
        $client->save();

        $this->signedCall($client, $secret, 'GET', '/handshake')
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'invalid_client');
    }

    public function test_rotated_secret_invalidates_old_secret(): void
    {
        [$client, $old] = $this->issueClient();
        $new = $client->rotateSecret();

        $this->signedCall($client, $old, 'GET', '/handshake')->assertStatus(401);
        $this->signedCall($client, $new, 'GET', '/handshake')->assertOk();
    }

    public function test_stale_and_future_timestamps_are_rejected(): void
    {
        [$client, $secret] = $this->issueClient();

        foreach ([time() - 3600, time() + 3600] as $timestamp) {
            // Signed correctly, but with a timestamp outside the allowed skew.
            $headers = SyncSigner::headers($client->key, $secret, 'GET', '/handshake', [], '', 'pos', (string) $timestamp);

            $this->signedCall($client, $secret, 'GET', '/handshake', [], '', $headers)
                ->assertStatus(401)
                ->assertJsonPath('errors.0.code', 'stale_request');
        }
    }

    public function test_replayed_request_is_rejected(): void
    {
        [$client, $secret] = $this->issueClient();
        $headers = SyncSigner::headers($client->key, $secret, 'GET', '/handshake', [], '', 'pos');

        $this->signedCall($client, $secret, 'GET', '/handshake', [], '', $headers)->assertOk();
        $this->signedCall($client, $secret, 'GET', '/handshake', [], '', $headers)
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'replayed_request');
    }

    public function test_bad_signature_does_not_use_up_the_nonce(): void
    {
        [$client, $secret] = $this->issueClient();
        $headers = SyncSigner::headers($client->key, $secret, 'GET', '/handshake', [], '', 'pos');

        $this->signedCall($client, $secret, 'GET', '/handshake', [], '', [SyncSigner::HEADER_SIGNATURE => 'forged'] + $headers)
            ->assertStatus(401);

        $this->assertFalse(DB::table('sync_nonces')->where('nonce', $headers[SyncSigner::HEADER_NONCE])->exists());
        $this->signedCall($client, $secret, 'GET', '/handshake', [], '', $headers)->assertOk();
    }

    public function test_tampered_body_is_rejected(): void
    {
        [$client, $secret] = $this->issueClient();

        $this->signedCall($client, $secret, 'GET', '/handshake', [], '{"a":1}', [], '{"a":2}')
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'invalid_signature');
    }

    public function test_tampered_query_is_rejected(): void
    {
        [$client, $secret] = $this->issueClient();
        $headers = SyncSigner::headers($client->key, $secret, 'GET', '/handshake', ['limit' => '10'], '', 'pos');

        $this->signedCall($client, $secret, 'GET', '/handshake', ['limit' => '99'], '', $headers)
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'invalid_signature');
    }

    public function test_ip_allowlist_is_enforced(): void
    {
        [$client, $secret] = $this->issueClient(null, ['allowed_ips' => ['203.0.113.0/24']]);

        $this->signedCall($client, $secret, 'GET', '/handshake')
            ->assertStatus(403)
            ->assertJsonPath('errors.0.code', 'ip_not_allowed');

        $client->allowed_ips = ['127.0.0.1'];
        $client->save();

        $this->signedCall($client, $secret, 'GET', '/handshake')->assertOk();
    }

    public function test_disabled_api_answers_503(): void
    {
        config(['sync.enabled' => false]);
        [$client, $secret] = $this->issueClient();

        $this->signedCall($client, $secret, 'GET', '/handshake')
            ->assertStatus(503)
            ->assertJsonPath('errors.0.code', 'sync_disabled');
    }

    public function test_client_is_rate_limited(): void
    {
        config(['sync.rate_limit' => 2]);
        [$client, $secret] = $this->issueClient();

        $this->signedCall($client, $secret, 'GET', '/handshake')->assertOk();
        $this->signedCall($client, $secret, 'GET', '/handshake')->assertOk();
        $this->signedCall($client, $secret, 'GET', '/handshake')->assertStatus(429);
    }

    public function test_secret_is_stored_encrypted_and_hidden(): void
    {
        [$client, $secret] = $this->issueClient();
        $raw = DB::table('sync_clients')->where('id', $client->id)->value('secret_encrypted');

        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($secret, $raw);
        $this->assertSame($secret, $client->fresh()->secret());
        $this->assertArrayNotHasKey('secret_encrypted', $client->toArray());
    }

    public function test_only_admin_or_seller_can_own_a_client(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->issueClient($this->makeUser('customer'));
    }
}
