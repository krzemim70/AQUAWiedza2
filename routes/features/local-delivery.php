<?php

use App\Http\Controllers\CartController;
use Illuminate\Support\Facades\Route;

// Dowóz lokalny z placówki: wyszukiwanie miejscowości dostawy w koszyku.
Route::middleware(['auth', 'consents', 'access:shop_cart'])->group(function (): void {
    Route::get('/koszyk/miejscowosci', [CartController::class, 'localities'])->name('cart.localities');
});
