<?php

use App\Http\Controllers\NotificationPreferencesController;
use App\Http\Middleware\RequireActiveSession;
use Illuminate\Support\Facades\Route;

Route::prefix('moje-konto/powiadomienia')
    ->middleware(['auth', 'consents', 'access:own_data'])
    ->group(function (): void {
        Route::get('/', [NotificationPreferencesController::class, 'show'])->name('account.notifications');
        Route::post('/', [NotificationPreferencesController::class, 'update'])->name('account.notifications.update');
        Route::post('/zgoda', [NotificationPreferencesController::class, 'decideContextual'])->name('account.notifications.consent');
    });

Route::get('/powiadomienia/wypisz/{user}/{topic}', [NotificationPreferencesController::class, 'unsubscribe'])
    ->whereNumber('user')
    ->where('topic', '[a-z_]{1,32}')
    ->middleware(['signed', 'throttle:20,1'])
    ->withoutMiddleware(RequireActiveSession::class)
    ->name('notifications.unsubscribe');

Route::post('/powiadomienia/wypisz/{user}/{topic}', [NotificationPreferencesController::class, 'unsubscribe'])
    ->whereNumber('user')
    ->where('topic', '[a-z_]{1,32}')
    ->middleware(['signed', 'throttle:20,1'])
    ->withoutMiddleware(RequireActiveSession::class)
    ->name('notifications.unsubscribe.confirm');
