<?php

namespace Modules\PosSync\Jobs;

use Modules\PosSync\Models\SyncClient;
use Modules\PosSync\Models\SyncOutbox;
use Modules\PosSync\Services\PosPinger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers pending sync_outbox rows as pings to the owning POS business.
 * Failed pings are retried with exponential backoff (1, 2, 4 ... 60 min) and
 * given up after MAX_ATTEMPTS: POS still picks the change up when it polls.
 */
class DeliverSyncOutbox implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const MAX_ATTEMPTS = 10;
    public const BATCH = 100;

    public int $uniqueFor = 120;

    public function handle(PosPinger $pinger): void
    {
        $rows = SyncOutbox::pending()->orderBy('id')->limit(self::BATCH)->get();

        foreach ($rows as $row) {
            $clients = SyncClient::where('owner_user_id', $row->owner_user_id)
                ->where('status', SyncClient::STATUS_ACTIVE)
                ->whereNotNull('pos_webhook_url')
                ->get();

            if ($clients->isEmpty()) {
                // Nobody to tell; POS (if any) will see the change when it polls.
                $row->forceFill(['sent_at' => now(), 'last_error' => 'no active client with a ping URL'])->save();
                continue;
            }

            $errors = [];
            foreach ($clients as $client) {
                $result = $pinger->ping($client, $row->event, [
                    'entity' => $row->entity,
                    'id' => $row->entity_id,
                    'outbox_id' => $row->id,
                ] + (array) $row->payload);

                if (!$result['ok']) {
                    $errors[] = "client {$client->id}: " . ($result['status'] ?? '-') . ' ' . $result['error'];
                }
            }

            if ($errors === []) {
                $row->forceFill(['sent_at' => now(), 'last_error' => null])->save();
                continue;
            }

            $attempts = $row->attempts + 1;
            $row->forceFill([
                'attempts' => $attempts,
                'last_error' => implode("\n", $errors),
                // null available_at = given up (excluded from pending()).
                'available_at' => $attempts >= self::MAX_ATTEMPTS ? null : now()->addMinutes(min(2 ** ($attempts - 1), 60)),
            ])->save();
        }
    }
}
