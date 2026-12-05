<?php

use App\Http\Controllers\ShopBackofficePrintController;
use Illuminate\Support\Facades\Route;

Route::prefix('/panel-sklepu/{shop}/wydruki-magazynu')
    ->whereNumber('shop')
    ->middleware(['auth', 'access:shop_panel'])
    ->group(function (): void {
        Route::get('/etykiety', [ShopBackofficePrintController::class, 'labels'])
            ->name('shop.backoffice.labels');
        Route::get('/protokol-strat', [ShopBackofficePrintController::class, 'lossProtocol'])
            ->name('shop.backoffice.loss-protocol');
        Route::get('/wzor-dostawy-csv', [ShopBackofficePrintController::class, 'deliveryCsvTemplate'])
            ->name('shop.backoffice.delivery-csv-template');
        Route::get('/stany-csv', [ShopBackofficePrintController::class, 'stockCsv'])
            ->name('shop.backoffice.stock-csv');
        Route::get('/przeplywy-csv', [ShopBackofficePrintController::class, 'cashflowCsv'])
            ->name('shop.backoffice.cashflow-csv');
        Route::get('/przeplywy-raport', [ShopBackofficePrintController::class, 'cashflowPrint'])
            ->name('shop.backoffice.cashflow-print');
        Route::get('/spis/{stocktake}', [ShopBackofficePrintController::class, 'stocktakePrint'])
            ->whereNumber('stocktake')
            ->name('shop.backoffice.stocktake-print');
        Route::get('/spis/{stocktake}/csv', [ShopBackofficePrintController::class, 'stocktakeCsv'])
            ->whereNumber('stocktake')
            ->name('shop.backoffice.stocktake-csv');
    });
