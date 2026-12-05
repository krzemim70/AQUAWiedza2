<?php

use App\Domain\Shops\OnlinePayments;
use App\Http\Controllers\CustomerOrderController;
use App\Http\Controllers\PaymentWebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::post('/webhooki/platnosci/{provider}', [PaymentWebhookController::class, 'handle'])
    ->whereAlphaNumeric('provider')
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:60,1,payment-webhook:')
    ->name('payments.webhook');

Route::post('/zamowienia/{order}/oplac', [CustomerOrderController::class, 'pay'])
    ->whereNumber('order')
    ->middleware(['auth', 'consents', 'access:shop_cart', 'throttle:10,1,order-pay:'])
    ->name('orders.pay');

if (OnlinePayments::fakeAllowed()) {
    Route::get('/_symulator-platnosci/{providerTxId}', [PaymentWebhookController::class, 'simulator'])
        ->middleware(['auth', 'consents', 'access:shop_cart'])
        ->name('payments.simulator');
}
