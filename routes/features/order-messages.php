<?php

use App\Http\Controllers\OrderMessageController;
use Illuminate\Support\Facades\Route;

// Wiadomości w zamówieniu i preferencje powiadomień o wiadomościach.
// Plik dołączany automatycznie z routes/web.php.
Route::post('/zamowienia/{order}/wiadomosci', [OrderMessageController::class, 'store'])
    ->whereNumber('order')
    ->middleware(['auth', 'consents', 'access:shop_cart'])
    ->name('orders.messages.store');

Route::post('/moje-konto/powiadomienia-zamowienia', [OrderMessageController::class, 'updatePreferences'])
    ->middleware(['auth', 'consents'])
    ->name('account.order-messages-preferences');
