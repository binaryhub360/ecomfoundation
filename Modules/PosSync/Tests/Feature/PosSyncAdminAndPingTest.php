<?php

namespace Modules\PosSync\Tests\Feature;

use Modules\PosSync\Jobs\DeliverSyncOutbox;
use Modules\PosSync\Models\SyncClient;
use Modules\PosSync\Models\SyncOutbox;
use Modules\PosSync\Services\PosPinger;
use Modules\PosSync\Services\SyncSigner;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Admin "POS Sync Clients" page, outgoing pings and the outbox job. */
class PosSyncAdminAndPingTest extends TestCase
{
    use DatabaseTransactions;
    use SyncTestHelpers;

    private function superAdmin()
    {
        $admin = $this->mainAdmin();
        $admin->assignRole('Super Admin');

        return $admin;
    }

    private function staffWith(array $permissions)
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::create(['name' => 'Test role ' . Str::random(8), 'guard_name' => 'web']);
        $role->givePermissionTo($permissions);

        $staff = $this->makeUser('staff');
        $staff->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $staff->fresh();
    }

    public function test_super_admin_can_create_client_and_sees_secret_once(): void
    {
        $seller = $this->makeUser('seller');

        $response = $this->actingAs($this->superAdmin())->post(route('pos_sync.store'), [
            'owner_user_id' => $seller->id,
            'name' => 'Seller shop POS',
            'pos_webhook_url' => 'https://pos.example.com/api/ecomsync/v1/ping',
            'allowed_ips' => '203.0.113.10, 198.51.100.0/24',
        ]);

        $response->assertRedirect(route('pos_sync.index'));
        $response->assertSessionHas('sync_new_secret');

        $client = SyncClient::where('owner_user_id', $seller->id)->firstOrFail();
        $this->assertSame(['203.0.113.10', '198.51.100.0/24'], $client->allowed_ips);
        $this->assertSame(session('sync_new_secret')['secret'], $client->secret());
    }

    public function test_invalid_ping_url_and_ip_are_refused(): void
    {
        $seller = $this->makeUser('seller');
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('pos_sync.store'), [
            'owner_user_id' => $seller->id, 'name' => 'x', 'pos_webhook_url' => 'https://internal.example/anything',
        ])->assertSessionHasErrors('pos_webhook_url');

        $this->actingAs($admin)->post(route('pos_sync.store'), [
            'owner_user_id' => $seller->id, 'name' => 'x', 'allowed_ips' => '999.1.1.1',
        ])->assertSessionHasErrors('allowed_ips');

        $this->assertFalse(SyncClient::where('owner_user_id', $seller->id)->exists());
    }

    // One user per test: AuthenticateSession (SEC-37) logs out when the
    // session's user changes between requests, which would mask the result.
    public function test_customers_cannot_open_the_page(): void
    {
        $this->actingAs($this->makeUser('customer'))->get(route('pos_sync.index'))->assertNotFound();
    }

    public function test_staff_without_permission_cannot_open_the_page(): void
    {
        $this->actingAs($this->staffWith(['currency_setup']))->get(route('pos_sync.index'))->assertForbidden();
    }

    public function test_staff_without_permission_cannot_create_clients(): void
    {
        $seller = $this->makeUser('seller');
        $this->actingAs($this->staffWith(['currency_setup']))->post(route('pos_sync.store'), [
            'owner_user_id' => $seller->id, 'name' => 'x',
        ])->assertForbidden();
        $this->assertFalse(SyncClient::where('owner_user_id', $seller->id)->exists());
    }

    public function test_staff_with_permission_can_open_the_page(): void
    {
        $this->actingAs($this->staffWith(['manage_pos_sync']))->get(route('pos_sync.index'))->assertOk();
    }

    public function test_revoke_and_rotate(): void
    {
        [$client, $secret] = $this->issueClient();
        $admin = $this->superAdmin();

        $this->actingAs($admin)->post(route('pos_sync.rotate', $client->id))->assertSessionHas('sync_new_secret');
        $this->assertNotSame($secret, $client->fresh()->secret());

        $this->actingAs($admin)->post(route('pos_sync.revoke', $client->id));
        $this->assertFalse($client->fresh()->isUsable());
    }

    public function test_ping_is_signed_for_the_pos_endpoint(): void
    {
        Http::fake(['pos.example.com/*' => Http::response(['data' => ['ok' => true]], 200)]);
        [$client, $secret] = $this->issueClient(null, ['pos_webhook_url' => 'https://pos.example.com/api/ecomsync/v1/ping']);

        $result = app(PosPinger::class)->ping($client, 'test', ['x' => 1]);
        $this->assertTrue($result['ok']);

        Http::assertSent(function (ClientRequest $request) use ($client, $secret) {
            $canonical = SyncSigner::canonical(
                'POST',
                '/ping',
                [],
                $request->header(SyncSigner::HEADER_TIMESTAMP)[0],
                $request->header(SyncSigner::HEADER_NONCE)[0],
                $request->body()
            );

            return $request->url() === 'https://pos.example.com/api/ecomsync/v1/ping'
                && $request->header(SyncSigner::HEADER_KEY)[0] === $client->key
                && $request->header(SyncSigner::HEADER_ORIGIN)[0] === 'ecom'
                && SyncSigner::verify($secret, $canonical, $request->header(SyncSigner::HEADER_SIGNATURE)[0]);
        });
    }

    public function test_outbox_marks_sent_and_backs_off_on_failure(): void
    {
        $seller = $this->makeUser('seller');
        $this->issueClient($seller, ['pos_webhook_url' => 'https://pos.example.com/api/ecomsync/v1/ping']);

        Http::fake(['pos.example.com/*' => Http::sequence()->push('down', 500)->push(['ok' => true], 200)]);
        // The job takes the oldest pending rows: keep rows from elsewhere out of this test (rolled back afterwards).
        SyncOutbox::whereNull('sent_at')->update(['sent_at' => now()]);
        $row = SyncOutbox::enqueue($seller->id, 'order', 123, 'created');

        (new DeliverSyncOutbox())->handle(app(PosPinger::class));
        $row->refresh();
        $this->assertNull($row->sent_at);
        $diag = SyncOutbox::selectRaw('entity, event, owner_user_id, count(*) n, min(id) min_id, sum(sent_at is null) pending, min(available_at) avail')
            ->groupBy('entity', 'event', 'owner_user_id')->get();
        $this->assertSame(1, $row->attempts, 'DIAG ' . json_encode($diag) . ' row=' . json_encode($row->toArray()) . ' now=' . now());
        $this->assertTrue($row->available_at->isFuture());

        $row->forceFill(['available_at' => now()->subSecond()])->save();
        (new DeliverSyncOutbox())->handle(app(PosPinger::class));
        $this->assertNotNull($row->fresh()->sent_at);
    }
}
