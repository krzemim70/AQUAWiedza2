<?php

use App\Http\Controllers\PromotionsController;
use Illuminate\Support\Facades\Route;

// Promocje i kampanie (/promocje, /promocje/{kampania}; publiczne; bramka access:public_offers).
// Plik dołączany automatycznie z routes/web.php; trasy dopisuje pakiet tej funkcji.
Route::middleware('access:public_offers')->group(function (): void {
    Route::get('/promocje', [PromotionsController::class, 'index'])->name('promotions.index');
    Route::get('/promocje/{campaign}', [PromotionsController::class, 'show'])
        ->where('campaign', '[a-z0-9-]+')
        ->name('promotions.show');
});
