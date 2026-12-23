<?php

/**
 * Database step of deploy.sh. usage: php migrate.php <site folder> <staging|production> <core migrations: yes|no>
 *
 * Only the POS Sync migrations run by default. The core tables come from
 * shop.sql, not from migrations, so a plain "migrate" is not safe here.
 */

use Illuminate\Support\Facades\DB;

[, $site, $branch, $core] = $argv;
chdir($site);
require $site . '/vendor/autoload.php';
$app = require $site . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

try {
    $kernel->bootstrap();
    $out = new Symfony\Component\Console\Output\ConsoleOutput();
    $run = function (string $command, array $args = []) use ($kernel, $out) {
        if ($kernel->call($command, $args + ['--force' => true], $out) !== 0) {
            throw new RuntimeException("$command failed");
        }
    };

    $run('migrate', ['--path' => 'Modules/PosSync/Database/Migrations']);
    if ($core === 'yes') {
        $run('migrate', ['--path' => 'database/migrations']);
    }

    // A staging database copied from live must not notify the live POS.
    if ($branch === 'staging') {
        $n = DB::table('sync_clients')->where('pos_webhook_url', 'like', '%//pos.menevatech.com%')->update(['pos_webhook_url' => null]);
        echo "Staging: removed the live POS address from $n sync client(s)\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration step failed: ' . $e->getMessage() . "\n");
    exit(1);
}
