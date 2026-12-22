<?php

/*
|--------------------------------------------------------------------------
| POS Sync admin pages
|--------------------------------------------------------------------------
|
| Sync client credentials for the POS <-> store sync bridge. Same middleware
| as the admin group in routes/admin.php. Mounted only while the "POS Sync"
| addon is active.
|
*/

use Illuminate\Support\Facades\Route;
use Modules\PosSync\Http\Controllers\PosSyncClientController;

Route::middleware(['web', 'auth', 'admin', 'prevent-back-history', 'staff_write_permissions'])
    ->prefix('admin')
    ->controller(PosSyncClientController::class)
    ->group(function () {
        Route::get('/pos-sync/clients', 'index')->name('pos_sync.index');
        Route::post('/pos-sync/clients', 'store')->name('pos_sync.store');
        Route::post('/pos-sync/clients/{id}/update', 'update')->name('pos_sync.update');
        Route::post('/pos-sync/clients/{id}/revoke', 'revoke')->name('pos_sync.revoke');
        Route::post('/pos-sync/clients/{id}/activate', 'activate')->name('pos_sync.activate');
        Route::post('/pos-sync/clients/{id}/rotate', 'rotate')->name('pos_sync.rotate');
        Route::post('/pos-sync/clients/{id}/test-ping', 'testPing')->name('pos_sync.test_ping');
    });
