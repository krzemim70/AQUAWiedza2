<?php

use App\Http\Controllers\CspReportController;
use Illuminate\Support\Facades\Route;

// Odbiornik raportów Content-Security-Policy (bez sesji i CSRF, z limitem żądań na IP).
Route::post('/csp-raport', CspReportController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:30,1,csp-report:')
    ->name('security.csp-report');
