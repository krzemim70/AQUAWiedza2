<?php

use App\Http\Controllers\OfferController;
use Illuminate\Support\Facades\Route;

// Publiczna karta pojedynczej oferty sklepu (/oferta/{id}-{slug}; bramka access:public_offers).
Route::middleware('access:public_offers')->group(function (): void {
    Route::get('/oferta/{id}-{slug}', [OfferController::class, 'show'])
        ->whereNumber('id')
        ->where('slug', '[^/]+')
        ->name('offers.show');
});
