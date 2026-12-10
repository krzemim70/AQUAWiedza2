<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\ProTrialController;
use Illuminate\Support\Facades\Route;

// Okres próbny Pro bez karty oraz Asystent (wspólne reguły domenowe z API v1).
Route::middleware(['auth', 'consents'])->group(function (): void {
    Route::post('/moje-konto/pro-proba', [ProTrialController::class, 'start'])
        ->middleware('throttle:10,1,pro-trial-start:')
        ->name('account.pro-trial.start');

    Route::post('/moje-konto/pro-proba/rezygnuj', [ProTrialController::class, 'cancel'])
        ->middleware('throttle:10,1,pro-trial-cancel:')
        ->name('account.pro-trial.cancel');

    Route::middleware('access:assistant_query')->group(function (): void {
        Route::get('/doradca/asystent', [AssistantController::class, 'show'])->name('advisor.assistant');
        Route::post('/doradca/asystent', [AssistantController::class, 'parse'])->name('advisor.assistant.parse');
    });
});
