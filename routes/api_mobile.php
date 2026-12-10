<?php

use App\Http\Controllers\Api\V1\AdvisorApiController;
use App\Http\Controllers\Api\V1\AssistantParseController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BarcodeApiController;
use App\Http\Controllers\Api\V1\BootstrapController;
use App\Http\Controllers\Api\V1\CalculatorApiController;
use App\Http\Controllers\Api\V1\CatalogApiController;
use App\Http\Controllers\Api\V1\ConsentApiController;
use App\Http\Controllers\Api\V1\EventApiController;
use App\Http\Controllers\Api\V1\JournalApiController;
use App\Http\Controllers\Api\V1\KnowledgeBundleController;
use App\Http\Controllers\Api\V1\MeasurementApiController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\NotificationPreferencesApiController;
use App\Http\Controllers\Api\V1\ProTrialApiController;
use App\Http\Controllers\Api\V1\PushDeviceApiController;
use App\Http\Controllers\Api\V1\ReminderApiController;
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

        Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
        Route::post('/auth/register', [AuthController::class, 'register'])->name('auth.register');
        Route::post('/events', EventApiController::class)
            ->middleware(['mobile.api.token:optional', 'mobile.api.rate'])
            ->name('events.store');

        Route::middleware(['mobile.api.token:optional', 'mobile.api.rate'])->group(function (): void {
            Route::get('/kb/bundle', [KnowledgeBundleController::class, 'manifest'])->name('kb.bundle.manifest');
            Route::get('/kb/bundle/{version}', [KnowledgeBundleController::class, 'show'])
                ->where('version', '[a-z0-9-]+')
                ->name('kb.bundle.show');

            Route::get('/catalog/search', [CatalogApiController::class, 'search'])->name('catalog.search');
            Route::get('/catalog/{area}/{id}', [CatalogApiController::class, 'show'])
                ->where('area', '[a-z]+')
                ->name('catalog.show');

            Route::post('/calculators/{name}', [CalculatorApiController::class, 'calculate'])
                ->where('name', '[a-z0-9_-]+')
                ->name('calculators.calculate');
        });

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
            Route::post('/pro/trial', [ProTrialApiController::class, 'start'])->name('pro.trial.start');
            Route::delete('/pro/trial', [ProTrialApiController::class, 'cancel'])->name('pro.trial.cancel');
            Route::get('/notification-preferences', [NotificationPreferencesApiController::class, 'show'])
                ->name('notification-preferences.show');
            Route::patch('/notification-preferences', [NotificationPreferencesApiController::class, 'update'])
                ->name('notification-preferences.update');

            Route::post('/advisor/check', [AdvisorApiController::class, 'check'])->name('advisor.check');
            Route::post('/assistant/parse', [AssistantParseController::class, 'parse'])->name('assistant.parse');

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

            Route::get('/reminders', [ReminderApiController::class, 'indexAll'])
                ->name('reminders.index');
            Route::post('/reminders', [ReminderApiController::class, 'storeForTank'])
                ->name('reminders.store');
            Route::get('/reminders/suggestions', [ReminderApiController::class, 'suggestions'])
                ->name('reminders.suggestions');
            Route::get('/tanks/{tank}/reminders', [ReminderApiController::class, 'index'])
                ->whereNumber('tank')
                ->name('tanks.reminders.index');
            Route::post('/tanks/{tank}/reminders', [ReminderApiController::class, 'store'])
                ->whereNumber('tank')
                ->name('tanks.reminders.store');
            Route::get('/tanks/{tank}/reminder-suggestions', [ReminderApiController::class, 'tankSuggestions'])
                ->whereNumber('tank')
                ->name('tanks.reminder-suggestions');
            Route::patch('/reminders/{reminder}', [ReminderApiController::class, 'update'])
                ->whereNumber('reminder')
                ->name('reminders.update');
            Route::post('/reminders/{reminder}/complete', [ReminderApiController::class, 'completeByReminder'])
                ->whereNumber('reminder')
                ->name('reminders.complete');
            Route::post('/reminders/occurrences/{occurrence}/complete', [ReminderApiController::class, 'complete'])
                ->whereNumber('occurrence')
                ->name('reminders.occurrences.complete');
            Route::delete('/reminders/{reminder}', [ReminderApiController::class, 'destroy'])
                ->whereNumber('reminder')
                ->name('reminders.destroy');

            Route::get('/tanks/{tank}/journal', [JournalApiController::class, 'index'])
                ->whereNumber('tank')
                ->name('tanks.journal.index');
            Route::post('/tanks/{tank}/journal', [JournalApiController::class, 'store'])
                ->whereNumber('tank')
                ->name('tanks.journal.store');
            Route::delete('/tanks/{tank}/journal/{entry}', [JournalApiController::class, 'destroy'])
                ->whereNumber(['tank', 'entry'])
                ->name('tanks.journal.destroy');

            Route::get('/push/devices', [PushDeviceApiController::class, 'index'])
                ->name('push.devices.index');
            Route::post('/push/devices', [PushDeviceApiController::class, 'store'])
                ->name('push.devices.store');
            Route::delete('/push/devices', [PushDeviceApiController::class, 'destroyByToken'])
                ->name('push.devices.destroy-by-token');
            Route::delete('/push/devices/{device}', [PushDeviceApiController::class, 'destroy'])
                ->whereNumber('device')
                ->name('push.devices.destroy');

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
