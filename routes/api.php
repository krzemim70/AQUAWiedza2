<?php

use App\Http\Controllers\Api\V1\Shop\ShopOfferController;
use App\Http\Controllers\Api\V1\Shop\ShopOrderController;
use App\Http\Controllers\Api\V1\Shop\ShopStatusController;
use App\Http\Controllers\Api\V1\Shop\ShopStockController;
use App\Http\Controllers\Api\V1\Shop\ShopWebhookController;
use App\Http\Controllers\Api\V1\Shop\StockBatchController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/shop')
    ->name('api.v1.shop.')
    ->middleware(['shop.api.token', 'shop.api.payload'])
    ->group(function (): void {
        Route::get('/status', ShopStatusController::class)
            ->middleware('shop.api.rate:default')
            ->name('status');

        Route::middleware(['shop.api.ability:stock:read', 'shop.api.rate:default'])->group(function (): void {
            Route::get('/stock/by-code/{code}', [ShopStockController::class, 'byCode'])
                ->where('code', '[A-Za-z0-9_-]+')
                ->name('stock.by-code');
        });

        Route::middleware('shop.api.ability:stock:write')->group(function (): void {
            Route::get('/offers', [ShopOfferController::class, 'index'])
                ->middleware('shop.api.rate:default')
                ->name('offers.index');

            Route::patch('/offers/{offerId}/mapping', [ShopOfferController::class, 'updateMapping'])
                ->whereNumber('offerId')
                ->middleware('shop.api.rate:default')
                ->name('offers.mapping');

            Route::post('/stock/batch', StockBatchController::class)
                ->middleware(['shop.api.rate:stock_batch', 'shop.api.idempotency'])
                ->name('stock.batch');
        });

        Route::middleware(['shop.api.ability:orders:read', 'shop.api.rate:default'])->group(function (): void {
            Route::get('/orders', [ShopOrderController::class, 'index'])
                ->name('orders.index');

            Route::get('/orders/{publicId}', [ShopOrderController::class, 'show'])
                ->where('publicId', '[A-Za-z0-9_-]+')
                ->name('orders.show');
        });

        Route::middleware(['shop.api.ability:orders:write', 'shop.api.rate:default', 'shop.api.idempotency'])->group(function (): void {
            Route::post('/orders/{publicId}/prepare', [ShopOrderController::class, 'prepare'])
                ->where('publicId', '[A-Za-z0-9_-]+')
                ->name('orders.prepare');

            Route::post('/orders/{publicId}/ready', [ShopOrderController::class, 'ready'])
                ->where('publicId', '[A-Za-z0-9_-]+')
                ->name('orders.ready');

            Route::post('/orders/{publicId}/confirm-pickup', [ShopOrderController::class, 'confirmPickup'])
                ->where('publicId', '[A-Za-z0-9_-]+')
                ->name('orders.confirm-pickup');

            Route::post('/orders/{publicId}/cancel', [ShopOrderController::class, 'cancel'])
                ->where('publicId', '[A-Za-z0-9_-]+')
                ->name('orders.cancel');

            Route::post('/orders/{publicId}/approve', [ShopOrderController::class, 'approve'])
                ->where('publicId', '[A-Za-z0-9_-]+')
                ->name('orders.approve');

            Route::post('/orders/{publicId}/reject', [ShopOrderController::class, 'reject'])
                ->where('publicId', '[A-Za-z0-9_-]+')
                ->name('orders.reject');
        });

        Route::middleware(['shop.api.ability:webhooks:manage', 'shop.api.rate:default'])->group(function (): void {
            Route::get('/webhooks/endpoint', [ShopWebhookController::class, 'showEndpoint'])
                ->name('webhooks.endpoint.show');

            Route::put('/webhooks/endpoint', [ShopWebhookController::class, 'updateEndpoint'])
                ->name('webhooks.endpoint.update');

            Route::post('/webhooks/rotate-secret', [ShopWebhookController::class, 'rotateSecret'])
                ->middleware('shop.api.idempotency')
                ->name('webhooks.rotate-secret');

            Route::post('/webhooks/ping', [ShopWebhookController::class, 'ping'])
                ->middleware('shop.api.idempotency')
                ->name('webhooks.ping');

            Route::get('/webhooks/deliveries', [ShopWebhookController::class, 'deliveries'])
                ->name('webhooks.deliveries');
        });
    });

require __DIR__.'/api_mobile.php';
