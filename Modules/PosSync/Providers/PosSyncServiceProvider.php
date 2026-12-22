<?php

namespace Modules\PosSync\Providers;

use App\Models\Order;
use App\Models\Product;
use App\Providers\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\PosSync\Http\Middleware\VerifySyncSignature;
use Modules\PosSync\Services\SyncResponse;
use Modules\PosSync\Services\SyncSigner;
use Throwable;

/**
 * POS Sync: the signed API (/api/sync/v1) that UltimatePOS businesses (the
 * EcomSync module) sync with, plus the "POS Sync Clients" admin page.
 *
 * Switched on and off in Addon Manager (addon "pos_sync"). While it is off,
 * only the migrations are known and every sync URL answers
 * 503 sync_disabled, so a POS sees why instead of a 404. Nothing else of the
 * module runs: no observers, schedule, admin page or menu entry. SYNC_ENABLED
 * stays as a server-side kill switch (default on).
 */
class PosSyncServiceProvider extends ServiceProvider
{
    public const ADDON = 'pos_sync';

    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../Config/sync.php', 'sync');
    }

    public function boot()
    {
        // Always: "migrate" must be able to create the tables and the addon row.
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');
        $this->loadViewsFrom(__DIR__ . '/../Resources/views', 'possync');

        if (!static::isActive()) {
            $this->mapDisabledApi();
            return;
        }

        $this->commands([
            \Modules\PosSync\Console\SyncClientCreate::class,
            \Modules\PosSync\Console\SyncPruneNonces::class,
            \Modules\PosSync\Console\SyncSkuReport::class,
        ]);

        // Product deletes feed the changes feed; store orders are announced to the POS.
        Product::observe(\Modules\PosSync\Observers\SyncProductObserver::class);
        Order::observe(\Modules\PosSync\Observers\SyncOrderObserver::class);

        $this->configureRateLimiting();
        if (!$this->app->routesAreCached()) {
            $this->mapApiRoutes();
            $this->loadRoutesFrom(__DIR__ . '/../Routes/admin.php');
        }

        ModuleServiceProvider::onSchedule(function (Schedule $schedule) {
            if (config('sync.enabled')) {
                $schedule->job(new \Modules\PosSync\Jobs\DeliverSyncOutbox())->everyMinute();
                $schedule->command('sync:prune-nonces')->daily();
            }
        });

        ModuleServiceProvider::addAdminMenu('setup', 'possync::admin.menu', ['manage_pos_sync']);
    }

    /** The "POS Sync" addon is active in Addon Manager. False without a database (installer, package discovery). */
    public static function isActive(): bool
    {
        try {
            return addon_is_activated(self::ADDON);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * POS sync API (/api/sync/v1). Deliberately NOT in the "api" middleware
     * group: requests are signed by a sync client instead of using System-Key
     * and Sanctum. See Routes/api.php.
     */
    protected function mapApiRoutes(): void
    {
        Route::prefix(SyncSigner::API_PREFIX)
            ->middleware([
                'throttle:sync-ip',
                VerifySyncSignature::class,
                'throttle:sync',
                \Illuminate\Routing\Middleware\SubstituteBindings::class,
            ])
            ->group(__DIR__ . '/../Routes/api.php');
    }

    /** Addon off: every sync URL answers like SYNC_ENABLED=false, so the POS logs a clear reason. */
    protected function mapDisabledApi(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::prefix(SyncSigner::API_PREFIX)
            ->middleware(['throttle:sync-ip'])
            ->group(function () {
                Route::any('/{any?}', fn () => SyncResponse::error(503, 'sync_disabled', 'The sync API is switched off on this store (Addon Manager: POS Sync).'))
                    ->where('any', '.*');
            });
        $this->configureRateLimiting();
    }

    /**
     * "sync-ip" runs before authentication and caps unauthenticated noise per
     * IP (all vendors of one POS install share an IP, hence the high value);
     * "sync" runs after authentication and limits each sync client.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('sync-ip', function (Request $request) {
            return Limit::perMinute(1200)->by('sync-ip:' . $request->ip());
        });

        RateLimiter::for('sync', function (Request $request) {
            $client = $request->attributes->get('sync_client');

            return Limit::perMinute((int) config('sync.rate_limit', 120))
                ->by($client ? 'sync-client:' . $client->id : 'sync-ip:' . $request->ip());
        });
    }
}
