<?php

use App\Http\Controllers\ShopDpaController;
use Illuminate\Support\Facades\Route;

Route::post('/panel-sklepu/{shop}/umowa-powierzenia', [ShopDpaController::class, 'accept'])
    ->whereNumber('shop')
    ->middleware(['auth', 'access:shop_panel'])
    ->name('shop.dpa.accept');
