<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BootstrapController;
use App\Http\Controllers\Api\V1\ConsentApiController;
use App\Http\Controllers\Api\V1\MeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')
    ->name('api.v1.')
    ->group(function (): void {
        Route::get('/bootstrap', BootstrapController::class)->name('bootstrap');

        Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
        Route::post('/auth/register', [AuthController::class, 'register'])->name('auth.register');

        Route::middleware(['mobile.api.token:allow_stale_consents', 'mobile.api.rate'])->group(function (): void {
            Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::get('/auth/devices', [AuthController::class, 'devices'])->name('auth.devices.index');
            Route::delete('/auth/devices', [AuthController::class, 'revokeOtherDevices'])->name('auth.devices.destroy-others');
            Route::delete('/auth/devices/{id}', [AuthController::class, 'revokeDevice'])
                ->whereNumber('id')
                ->name('auth.devices.destroy');
            Route::post('/consents', [ConsentApiController::class, 'store'])->name('consents.store');
            Route::delete('/me', [MeController::class, 'destroy'])->name('me.destroy');
        });

        Route::middleware(['mobile.api.token', 'mobile.api.rate'])->group(function (): void {
            Route::get('/me', [MeController::class, 'show'])->name('me.show');
            Route::patch('/me', [MeController::class, 'update'])->name('me.update');
        });
    });
