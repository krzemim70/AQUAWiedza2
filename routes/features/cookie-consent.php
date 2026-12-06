<?php

use App\Http\Controllers\CookieConsentController;
use Illuminate\Support\Facades\Route;

// Zgoda na ciasteczka (formularz banera i ponowne ustawienia ze stopki).
Route::post('/zgoda-ciasteczka', [CookieConsentController::class, 'store'])
    ->middleware('throttle:30,1,cookie-consent:')
    ->name('cookie-consent.store');
