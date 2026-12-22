<?php

namespace App\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Loads optional modules from Modules/<Name>/ (each with a module.json that
 * lists its service providers). The core knows no module by name: a module
 * hooks in only through what is offered here (schedule, admin menu slots)
 * and through its own provider. Whether a module does anything is its own
 * decision, usually an Addon Manager switch (see Modules/PosSync).
 *
 * module.json: {"name": "PosSync", "addon": "pos_sync", "providers": ["Modules\\PosSync\\Providers\\PosSyncServiceProvider"]}
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register()
    {
        // Works before "composer dump-autoload" has picked up the Modules\ namespace.
        spl_autoload_register(function (string $class) {
            if (strncmp($class, 'Modules\\', 8) === 0) {
                $file = base_path('Modules/' . str_replace('\\', '/', substr($class, 8)) . '.php');
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });

        foreach (static::manifests() as $manifest) {
            foreach ($manifest['providers'] ?? [] as $provider) {
                if (class_exists($provider)) {
                    $this->app->register($provider);
                }
            }
        }
    }

    /** @return array<string, array> module name => module.json */
    public static function manifests(): array
    {
        $manifests = [];
        foreach (glob(base_path('Modules/*/module.json')) ?: [] as $file) {
            $json = json_decode((string) file_get_contents($file), true);
            if (is_array($json) && !empty($json['name'])) {
                $manifests[$json['name']] = $json;
            }
        }

        return $manifests;
    }

    /** A module's scheduled work. Called from Console\Kernel::schedule() before the queue worker. */
    public static function onSchedule(callable $callback): void
    {
        $app = app();
        $callbacks = $app->bound('modules.schedule') ? $app->make('modules.schedule') : [];
        $callbacks[] = $callback;
        $app->instance('modules.schedule', $callbacks);
    }

    public static function defineSchedules(Schedule $schedule): void
    {
        $app = app();
        foreach ($app->bound('modules.schedule') ? $app->make('modules.schedule') : [] as $callback) {
            $callback($schedule);
        }
    }

    /**
     * Add a view to an admin sidebar slot ("setup" = Setup & Configurations).
     * $permissions: any of these shows the group the slot is in.
     */
    public static function addAdminMenu(string $slot, string $view, array $permissions = []): void
    {
        config()->push("modules.admin_menu.{$slot}", $view);
        foreach ($permissions as $permission) {
            config()->push("modules.admin_menu_permissions.{$slot}", $permission);
        }
    }
}
