<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;

trait CreatesApplication
{
    private static bool $securityMigrationsApplied = false;

    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();

        // The base schema comes from shop.sql (loaded into the test database by
        // docker-compose.test.yml). Apply the hardening migrations once, before
        // any test opens a transaction (DDL would implicitly commit it).
        if (!self::$securityMigrationsApplied) {
            $kernel->call('migrate', ['--path' => 'database/migrations/security', '--force' => true]);
            $kernel->call('migrate', ['--path' => 'database/migrations/checkout', '--force' => true]);
            // Modules (Modules/*/Database/Migrations), e.g. POS Sync and its Addon Manager row.
            foreach (glob(__DIR__ . '/../Modules/*/Database/Migrations', GLOB_ONLYDIR) ?: [] as $path) {
                $kernel->call('migrate', ['--path' => 'Modules/' . basename(dirname($path, 2)) . '/Database/Migrations', '--force' => true]);
            }
            self::$securityMigrationsApplied = true;

            // Modules decide at boot whether they are active (Addon Manager),
            // which needs the rows just migrated: boot a fresh application.
            return $this->createApplication();
        }

        return $app;
    }
}
