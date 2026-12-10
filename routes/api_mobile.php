<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BarcodeApiController;
use App\Http\Controllers\Api\V1\BootstrapController;
use App\Http\Controllers\Api\V1\CatalogApiController;
use App\Http\Controllers\Api\V1\ConsentApiController;
use App\Http\Controllers\Api\V1\EventApiController;
use App\Http\Controllers\Api\V1\MeasurementApiController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\SupplyApiController;
use App\Http\Controllers\Api\V1\TankApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')
    ->name('api.v1.')
    ->middleware('mobile.api.payload:mobile')
    ->group(function (): void {
        Route::get('/bootstrap', BootstrapController::class)->name('bootstrap');
        Route::get('/barcodes/{code}', [BarcodeApiController::class, 'show'])
            ->where('code', '[A-Za-z0-9_-]+')
            ->name('barcodes.show');
        Route::get('/catalog/{area}/{id}', [CatalogApiController::class, 'show'])
            ->where('area', '[a-z]+')
            ->where('id', '[A-Za-z0-9_-]+')
            ->name('catalog.show');

        Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
        Route::post('/auth/register', [AuthController::class, 'register'])->name('auth.register');
        Route::post('/events', EventApiController::class)
            ->middleware(['mobile.api.token:optional', 'mobile.api.rate'])
            ->name('events.store');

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

            Route::get('/tanks', [TankApiController::class, 'index'])->name('tanks.index');
            Route::post('/tanks', [TankApiController::class, 'store'])->name('tanks.store');
            Route::get('/tanks/{tank}', [TankApiController::class, 'show'])->whereNumber('tank')->name('tanks.show');
            Route::patch('/tanks/{tank}', [TankApiController::class, 'update'])->whereNumber('tank')->name('tanks.update');
            Route::delete('/tanks/{tank}', [TankApiController::class, 'destroy'])->whereNumber('tank')->name('tanks.destroy');

            Route::get('/tanks/{tank}/measurements', [MeasurementApiController::class, 'index'])
                ->whereNumber('tank')
                ->name('tanks.measurements.index');
            Route::post('/tanks/{tank}/measurements', [MeasurementApiController::class, 'store'])
                ->whereNumber('tank')
                ->name('tanks.measurements.store');
            Route::get('/tanks/{tank}/water-hints', [MeasurementApiController::class, 'waterHints'])
                ->whereNumber('tank')
                ->name('tanks.water-hints');
            Route::get('/tanks/{tank}/trends', [MeasurementApiController::class, 'trends'])
                ->whereNumber('tank')
                ->name('tanks.trends');

            Route::get('/supplies', [SupplyApiController::class, 'index'])->name('supplies.index');
            Route::post('/supplies', [SupplyApiController::class, 'store'])->name('supplies.store');
            Route::patch('/supplies/{supply}', [SupplyApiController::class, 'update'])
                ->whereNumber('supply')
                ->name('supplies.update');
            Route::delete('/supplies/{supply}', [SupplyApiController::class, 'destroy'])
                ->whereNumber('supply')
                ->name('supplies.destroy');
            Route::post('/supplies/{supply}/events', [SupplyApiController::class, 'recordEvent'])
                ->whereNumber('supply')
                ->name('supplies.events.store');
        });
    });
