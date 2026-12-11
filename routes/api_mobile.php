<?php

use App\Http\Controllers\Api\V1\AdvisorApiController;
use App\Http\Controllers\Api\V1\AssistantParseController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BarcodeApiController;
use App\Http\Controllers\Api\V1\BootstrapController;
use App\Http\Controllers\Api\V1\CalculatorApiController;
use App\Http\Controllers\Api\V1\CartApiController;
use App\Http\Controllers\Api\V1\CatalogApiController;
use App\Http\Controllers\Api\V1\ConsentApiController;
use App\Http\Controllers\Api\V1\CustomerOrderApiController;
use App\Http\Controllers\Api\V1\EventApiController;
use App\Http\Controllers\Api\V1\JournalApiController;
use App\Http\Controllers\Api\V1\KnowledgeBundleController;
use App\Http\Controllers\Api\V1\MeasurementApiController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\NotificationPreferencesApiController;
use App\Http\Controllers\Api\V1\PlanApiController;
use App\Http\Controllers\Api\V1\PrivacyApiController;
use App\Http\Controllers\Api\V1\ProTrialApiController;
use App\Http\Controllers\Api\V1\PushDeviceApiController;
use App\Http\Controllers\Api\V1\ReminderApiController;
use App\Http\Controllers\Api\V1\SupplyApiController;
use App\Http\Controllers\Api\V1\TankApiController;
use App\Http\Controllers\Api\V1\WatchApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')
    ->name('api.v1.')
    ->middleware('mobile.api.payload:mobile')
    ->group(function (): void {
        Route::get('/bootstrap', BootstrapController::class)->name('bootstrap');
        Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
        Route::post('/auth/social', [AuthController::class, 'social'])->name('auth.social');
        Route::post('/auth/register', [AuthController::class, 'register'])->name('auth.register');
        Route::post('/events', EventApiController::class)
            ->middleware(['mobile.api.token:optional', 'mobile.api.rate'])
            ->name('events.store');

        Route::middleware(['mobile.api.token:optional', 'mobile.api.rate'])->group(function (): void {
            Route::get('/kb/bundle', [KnowledgeBundleController::class, 'manifest'])->name('kb.bundle.manifest');
            Route::get('/catalog/{area}/{id}', [CatalogApiController::class, 'show'])
                ->where('area', '[a-z]+')
                ->name('catalog.show');
        });

        // Kosztowne trasy: dla gości dodatkowy, ostrzejszy limit (`guest_expensive_per_minute`).
        Route::middleware(['mobile.api.token:optional', 'mobile.api.rate:expensive'])->group(function (): void {
            Route::get('/barcodes/{code}', [BarcodeApiController::class, 'show'])
                ->where('code', '[A-Za-z0-9_-]+')
                ->name('barcodes.show');
            Route::get('/kb/bundle/{version}', [KnowledgeBundleController::class, 'show'])
                ->where('version', '[a-z0-9-]+')
                ->name('kb.bundle.show');

            Route::get('/catalog/search', [CatalogApiController::class, 'search'])->name('catalog.search');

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
            Route::post('/privacy/export', [PrivacyApiController::class, 'export'])->name('privacy.export');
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
            Route::post('/supplies/proposals/{proposal}/confirm', [SupplyApiController::class, 'confirmProposal'])
                ->whereNumber('proposal')
                ->name('supplies.proposals.confirm');
            Route::post('/supplies/proposals/{proposal}/dismiss', [SupplyApiController::class, 'dismissProposal'])
                ->whereNumber('proposal')
                ->name('supplies.proposals.dismiss');
            Route::patch('/supplies/{supply}', [SupplyApiController::class, 'update'])
                ->whereNumber('supply')
                ->name('supplies.update');
            Route::delete('/supplies/{supply}', [SupplyApiController::class, 'destroy'])
                ->whereNumber('supply')
                ->name('supplies.destroy');
            Route::post('/supplies/{supply}/events', [SupplyApiController::class, 'recordEvent'])
                ->whereNumber('supply')
                ->name('supplies.events.store');

            Route::get('/plans', [PlanApiController::class, 'index'])->name('plans.index');
            Route::post('/plans', [PlanApiController::class, 'store'])->name('plans.store');
            Route::get('/plans/{plan}', [PlanApiController::class, 'show'])->whereNumber('plan')->name('plans.show');
            Route::patch('/plans/{plan}', [PlanApiController::class, 'update'])->whereNumber('plan')->name('plans.update');
            Route::delete('/plans/{plan}', [PlanApiController::class, 'destroy'])->whereNumber('plan')->name('plans.destroy');
            Route::post('/plans/{plan}/items', [PlanApiController::class, 'changeItem'])
                ->whereNumber('plan')
                ->name('plans.items.store');
            Route::post('/plans/{plan}/simulate', [PlanApiController::class, 'simulate'])
                ->whereNumber('plan')
                ->name('plans.simulate');
            Route::get('/plans/{plan}/shopping-list', [PlanApiController::class, 'shoppingList'])
                ->whereNumber('plan')
                ->name('plans.shopping-list');
            Route::post('/plans/{plan}/convert', [PlanApiController::class, 'convert'])
                ->whereNumber('plan')
                ->name('plans.convert');

            Route::get('/cart', [CartApiController::class, 'show'])->name('cart.show');
            Route::post('/cart/items', [CartApiController::class, 'addItem'])->name('cart.items.store');
            Route::patch('/cart/items/{offer}', [CartApiController::class, 'updateItem'])
                ->whereNumber('offer')
                ->name('cart.items.update');
            Route::delete('/cart/items/{offer}', [CartApiController::class, 'removeItem'])
                ->whereNumber('offer')
                ->name('cart.items.destroy');
            Route::post('/cart/accept-prices', [CartApiController::class, 'acceptPrices'])->name('cart.accept-prices');
            Route::post('/cart/submit', [CartApiController::class, 'submit'])->name('cart.submit');

            Route::get('/orders', [CustomerOrderApiController::class, 'index'])->name('orders.index');
            Route::get('/orders/{order}', [CustomerOrderApiController::class, 'show'])
                ->whereNumber('order')
                ->name('orders.show');
            Route::post('/orders/{order}/close', [CustomerOrderApiController::class, 'close'])
                ->whereNumber('order')
                ->name('orders.close');
            Route::post('/orders/{order}/accept-adjustment', [CustomerOrderApiController::class, 'acceptAdjustment'])
                ->whereNumber('order')
                ->name('orders.accept-adjustment');
            Route::post('/orders/{order}/reorder', [CustomerOrderApiController::class, 'reorder'])
                ->whereNumber('order')
                ->name('orders.reorder');
            Route::post('/orders/{order}/review', [CustomerOrderApiController::class, 'review'])
                ->whereNumber('order')
                ->name('orders.review');

            Route::get('/watches', [WatchApiController::class, 'index'])->name('watches.index');
            Route::post('/watches', [WatchApiController::class, 'store'])->name('watches.store');
            Route::delete('/watches/{watch}', [WatchApiController::class, 'destroy'])
                ->whereNumber('watch')
                ->name('watches.destroy');
            Route::delete('/watches/{area}/{id}', [WatchApiController::class, 'destroyByRecord'])
                ->where('area', '[a-z]+')
                ->name('watches.destroy-record');
        });
    });
