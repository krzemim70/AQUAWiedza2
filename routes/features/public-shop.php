<?php

use App\Http\Controllers\PublicShopController;
use Illuminate\Support\Facades\Route;

// Publiczna strona sklepu `/sklepy/{slug}` oraz przekierowanie 301 ze starego `/sklepy/{id}` (bramka access:public_offers).
Route::middleware('access:public_offers')->group(function (): void {
    Route::get('/sklepy/{id}', [PublicShopController::class, 'redirectLegacy'])
        ->whereNumber('id')
        ->name('shops.show.legacy');
    Route::get('/sklepy/{shop:slug}', [PublicShopController::class, 'show'])
        ->where('shop', '[a-z0-9-]+')
        ->name('shops.show');
});
