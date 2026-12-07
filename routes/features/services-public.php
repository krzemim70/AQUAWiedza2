<?php

use App\Http\Controllers\ServiceCatalogController;
use Illuminate\Support\Facades\Route;

// Publiczny katalog usług (/sklep/uslugi, /sklep/uslugi/{kategoria}) oraz karta usługi (/usluga/{id}-{slug}).
// Plik dołączany automatycznie z routes/web.php (przed shop-catalog.php w kolejności alfabetycznej).
Route::middleware('access:public_offers')->group(function (): void {
    Route::get('/sklep/uslugi', [ServiceCatalogController::class, 'index'])
        ->name('services.index');

    Route::get('/sklep/uslugi/{category}', [ServiceCatalogController::class, 'category'])
        ->where('category', '[a-z0-9-]+')
        ->name('services.category');

    Route::get('/usluga/{id}-{slug}', [ServiceCatalogController::class, 'show'])
        ->whereNumber('id')
        ->where('slug', '[^/]+')
        ->name('services.show');
});
