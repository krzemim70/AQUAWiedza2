<?php

use App\Http\Controllers\CustomerOrderController;
use App\Http\Controllers\PaymentWebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::post('/webhooki/platnosci/{provider}', [PaymentWebhookController::class, 'handle'])
    ->whereAlphaNumeric('provider')
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:60,1')
    ->name('payments.webhook');

Route::post('/zamowienia/{order}/oplac', [CustomerOrderController::class, 'pay'])
    ->whereNumber('order')
    ->middleware(['auth', 'consents', 'access:shop_cart'])
    ->name('orders.pay');

if (app()->environment(['local', 'testing'])) {
    Route::get('/_symulator-platnosci/{providerTxId}', [PaymentWebhookController::class, 'simulator'])
        ->middleware(['auth', 'consents', 'access:shop_cart'])
        ->name('payments.simulator');
}
