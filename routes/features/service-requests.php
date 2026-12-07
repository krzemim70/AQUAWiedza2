<?php

use App\Http\Controllers\CustomerServiceRequestController;
use App\Http\Controllers\ServiceRequestFormController;
use Illuminate\Support\Facades\Route;

// Zgłoszenia usług (formularz publiczny i strefa klienta).
// Plik dołączany automatycznie z routes/web.php.
Route::get('/usluga/{offer}/zamow', [ServiceRequestFormController::class, 'create'])
    ->whereNumber('offer')
    ->name('services.request.create');

Route::post('/usluga/{offer}/zamow', [ServiceRequestFormController::class, 'store'])
    ->whereNumber('offer')
    ->name('services.request.store');

Route::get('/usluga/zgloszenie/wyslano', [ServiceRequestFormController::class, 'sent'])
    ->name('services.request.sent');

Route::middleware(['auth', 'consents'])->group(function (): void {
    Route::get('/moje-konto/uslugi', [CustomerServiceRequestController::class, 'index'])
        ->name('account.service-requests.index');

    Route::get('/moje-konto/uslugi/{serviceRequest}', [CustomerServiceRequestController::class, 'show'])
        ->whereNumber('serviceRequest')
        ->name('account.service-requests.show');

    Route::post('/moje-konto/uslugi/{serviceRequest}/anuluj', [CustomerServiceRequestController::class, 'cancel'])
        ->whereNumber('serviceRequest')
        ->name('account.service-requests.cancel');

    Route::post('/moje-konto/uslugi/{serviceRequest}/wiadomosci', [CustomerServiceRequestController::class, 'storeMessage'])
        ->whereNumber('serviceRequest')
        ->name('account.service-requests.messages.store');

    Route::post('/moje-konto/powiadomienia-uslugi', [CustomerServiceRequestController::class, 'updatePreferences'])
        ->name('account.service-requests-preferences');
});
