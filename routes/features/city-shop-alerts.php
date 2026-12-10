<?php

use App\Http\Controllers\CityShopAlertController;
use Illuminate\Support\Facades\Route;

// Prośby o powiadomienie po pojawieniu się sklepu w mieście (tylko zalogowani).
Route::middleware('auth')->group(function (): void {
    Route::post('/powiadomienia-miasto', [CityShopAlertController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('city-alerts.store');
    Route::delete('/moje-konto/powiadomienia-miasto/{alertId}', [CityShopAlertController::class, 'destroy'])
        ->whereNumber('alertId')
        ->name('city-alerts.destroy');
});
