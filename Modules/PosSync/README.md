# POS Sync module

This module is the store side of the POS ↔ store sync bridge. It provides the signed machine-to-machine API `/api/sync/v1` that UltimatePOS businesses (through their **EcomSync** module) use to sync products, stock, orders, POS sales and customers. It also adds the admin page **Setup & Configurations → POS Sync Clients**, where the credentials are issued.

The core store has no sync code at all. Everything lives in `Modules/PosSync`. The core loads it through `App\Providers\ModuleServiceProvider`, which reads `Modules/*/module.json`.

## Switching it on and off

Turn it on or off in **Addon Manager → POS Sync** (`addons.unique_identifier = pos_sync`).

| | Addon on | Addon off |
|---|---|---|
| `/api/sync/v1/*` | Signed sync API | Every URL answers `503 sync_disabled` (JSON), so the POS logs the reason |
| Admin page and menu entry | Shown (`manage_pos_sync` permission) | Gone |
| Observers (product deletes, order announcements) | Running | Not registered |
| Schedule (outbox delivery every minute, nonce pruning daily) | Running | Not scheduled |
| Tables and data | Kept | Kept |

`SYNC_ENABLED=false` in `.env` stays available as a server-side kill switch. It returns 503 even while the addon is on. It defaults to on.

## Install

```bash
composer dump-autoload            # picks up the Modules\ namespace (a fallback autoloader covers you until then)
php artisan migrate --path=Modules/PosSync/Database/Migrations --force
```

The last migration adds the **POS Sync** row to Addon Manager. It starts switched on when the store was already syncing (an active sync client exists, or `SYNC_ENABLED=true`). Otherwise it starts switched off. The earlier migrations keep the file names they had in `database/migrations/sync`, so a store that ran them before does not run them again.

## Layout

| Path | Contents |
|---|---|
| `Providers/PosSyncServiceProvider.php` | The on/off decision, routes, rate limiters, observers, schedule, menu |
| `Routes/api.php`, `Routes/admin.php` | Sync API and admin pages |
| `Http/Controllers/Api/*` | Handshake, reference, products, stock, orders, POS sales, customers |
| `Http/Middleware/VerifySyncSignature.php` | HMAC signature, nonce, timestamp and IP checks |
| `Services/*` | Scope, signer, payloads, writers, POS pinger |
| `Models/*`, `Observers/*`, `Jobs/*`, `Console/*` | Clients, outbox, tombstones, acks; `sync:client-create`, `sync:prune-nonces`, `sync:sku-report` |
| `Config/sync.php` | Merged as `config('sync.*')` |
| `Tests/` | Run with `vendor/bin/phpunit --testsuite Modules` |

## Core hooks a module can use

- `ModuleServiceProvider::onSchedule(fn (Schedule $s) => …)`: called from `Console\Kernel::schedule()`, before the queue worker.
- `ModuleServiceProvider::addAdminMenu('setup', 'view', ['permission'])`: an entry in the Setup & Configurations group of the admin sidebar.
