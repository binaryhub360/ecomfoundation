<?php

/*
|--------------------------------------------------------------------------
| POS sync API  (/api/sync/v1)
|--------------------------------------------------------------------------
|
| Machine-to-machine API for POS businesses (UltimatePOS EcomSync module).
| Mounted by PosSyncServiceProvider::mapApiRoutes() WITHOUT the "api"
| middleware group: no System-Key, Sanctum or banned-user checks. Every
| request is authenticated by Modules\PosSync\Http\Middleware\VerifySyncSignature and
| every query must go through Modules\PosSync\Services\SyncScope.
|
*/

use Modules\PosSync\Http\Controllers\Api\HandshakeController;
use Modules\PosSync\Http\Controllers\Api\ProductController;
use Modules\PosSync\Http\Controllers\Api\ReferenceController;
use Illuminate\Support\Facades\Route;

Route::get('/handshake', HandshakeController::class)->name('sync.handshake');

// Phase 2: reference data (store is master) and products (both ways).
Route::get('/reference', ReferenceController::class)->name('sync.reference');
Route::get('/products/changes', [ProductController::class, 'changes'])->name('sync.products.changes');
Route::get('/products/{id}', [ProductController::class, 'show'])->whereNumber('id')->name('sync.products.show');
Route::put('/products', [ProductController::class, 'upsert'])->name('sync.products.upsert');
Route::delete('/products/{id}', [ProductController::class, 'destroy'])->whereNumber('id')->name('sync.products.destroy');

// Phase 3: stock (POS is master; store qty = POS Web qty - unacknowledged store orders).
Route::put('/stock', [\Modules\PosSync\Http\Controllers\Api\StockController::class, 'update'])->name('sync.stock.update');

// Phase 4: store orders become POS sales; the POS acknowledges imported orders.
Route::get('/orders/changes', [\Modules\PosSync\Http\Controllers\Api\OrderController::class, 'changes'])->name('sync.orders.changes');
Route::get('/orders/{id}', [\Modules\PosSync\Http\Controllers\Api\OrderController::class, 'show'])->whereNumber('id')->name('sync.orders.show');
Route::post('/orders/ack', [\Modules\PosSync\Http\Controllers\Api\OrderController::class, 'ack'])->name('sync.orders.ack');

// Phase 5: POS sales become store orders (order_from 'pos', no stock change, no commission).
Route::put('/sales', [\Modules\PosSync\Http\Controllers\Api\PosSaleController::class, 'upsert'])->name('sync.sales.upsert');
Route::post('/sales/cancel', [\Modules\PosSync\Http\Controllers\Api\PosSaleController::class, 'cancel'])->name('sync.sales.cancel');

// Phase 6: customers (store owns the profile; POS links, and may create accounts when asked).
Route::get('/customers/changes', [\Modules\PosSync\Http\Controllers\Api\CustomerController::class, 'changes'])->name('sync.customers.changes');
Route::put('/customers', [\Modules\PosSync\Http\Controllers\Api\CustomerController::class, 'upsert'])->name('sync.customers.upsert');
