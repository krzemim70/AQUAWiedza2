<?php

use App\Http\Controllers\HealthDetailsController;
use Illuminate\Support\Facades\Route;

// Szczegółowa kontrola zdrowia dla monitoringu (chroniona tokenem z konfiguracji).
Route::get('/up/szczegoly', HealthDetailsController::class)
    ->withoutMiddleware('web')
    ->name('health.details');
