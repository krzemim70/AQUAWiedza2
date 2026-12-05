<?php

use App\Http\Controllers\ShopArchiveController;
use Illuminate\Support\Facades\Route;

Route::prefix('/panel-sklepu/{shop}/archiwum-danych')
    ->whereNumber('shop')
    ->middleware(['auth', 'access:shop_panel'])
    ->name('shop.archive.')
    ->group(function (): void {
        Route::post('/generuj', [ShopArchiveController::class, 'store'])
            ->name('store');
        Route::get('/{archive}/pobierz', [ShopArchiveController::class, 'download'])
            ->whereNumber('archive')
            ->middleware('signed')
            ->name('download');
    });
