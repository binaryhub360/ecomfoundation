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
            $kernel->call('migrate', ['--path' => 'database/migrations/sync', '--force' => true]);
            $kernel->call('migrate', ['--path' => 'database/migrations/checkout', '--force' => true]);
            self::$securityMigrationsApplied = true;
        }

        return $app;
    }
}
