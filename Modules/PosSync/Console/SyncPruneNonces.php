<?php

namespace Modules\PosSync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncPruneNonces extends Command
{
    protected $signature = 'sync:prune-nonces';

    protected $description = 'Delete sync request nonces older than the replay window';

    public function handle(): int
    {
        // Keep at least twice the clock skew: a nonce must outlive every
        // timestamp that could still be accepted with it.
        $ttl = max((int) config('sync.nonce_ttl', 900), 2 * (int) config('sync.clock_skew', 300));

        $deleted = DB::table('sync_nonces')->where('created_at', '<', now()->subSeconds($ttl))->delete();
        $this->info("Deleted {$deleted} expired sync nonces.");

        return self::SUCCESS;
    }
}
