<?php

use App\Http\Controllers\CustomerOrderController;
use Illuminate\Support\Facades\Route;

Route::post('/zamowienia/{order}/akceptuj-korekte', [CustomerOrderController::class, 'acceptAdjustment'])
    ->whereNumber('order')
    ->middleware(['auth', 'consents', 'access:shop_cart'])
    ->name('orders.accept-adjustment');
