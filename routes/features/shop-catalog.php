<?php

use App\Http\Controllers\ShopCatalogController;
use Illuminate\Support\Facades\Route;

// Publiczny katalog ofert sklepu (/sklep, /sklep/{dzial}, /sklep/{dzial}/{podkategoria}; bramka access:public_offers).
Route::middleware('access:public_offers')->group(function (): void {
    Route::get('/sklep', [ShopCatalogController::class, 'index'])->name('shop.index');
    Route::get('/sklep/{department}', [ShopCatalogController::class, 'department'])
        ->where('department', '[a-z0-9-]+')
        ->name('shop.department');
    Route::get('/sklep/{department}/{subcategory}', [ShopCatalogController::class, 'subcategory'])
        ->where('department', '[a-z0-9-]+')
        ->where('subcategory', '[a-z0-9-]+')
        ->name('shop.subcategory');
});
