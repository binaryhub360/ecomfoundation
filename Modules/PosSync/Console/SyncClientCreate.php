<?php

namespace Modules\PosSync\Console;

use Modules\PosSync\Models\SyncClient;
use App\Models\User;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Issue POS sync credentials from the command line (same as the admin page
 * "POS Sync Clients"). The secret is printed once.
 */
class SyncClientCreate extends Command
{
    protected $signature = 'sync:client-create
                            {owner : User id of the admin or seller that owns the POS business}
                            {name : Label, e.g. "Head office POS"}
                            {--ping-url= : POS ping endpoint, e.g. https://pos.example.com/api/ecomsync/v1/ping}';

    protected $description = 'Create a POS sync client (key + secret) for the admin or a seller';

    public function handle(): int
    {
        $owner = User::find($this->argument('owner'));
        if (!$owner) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        try {
            [$client, $secret] = SyncClient::issue($owner, (string) $this->argument('name'), array_filter([
                'pos_webhook_url' => $this->option('ping-url'),
            ]));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Sync client #{$client->id} created for {$owner->user_type} \"{$owner->name}\".");
        $this->line('Key:    ' . $client->key);
        $this->line('Secret: ' . $secret);
        $this->warn('Store the secret now: it will not be shown again.');

        return self::SUCCESS;
    }
}
