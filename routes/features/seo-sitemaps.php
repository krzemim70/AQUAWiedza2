<?php

use App\Http\Controllers\SeoController;
use Illuminate\Support\Facades\Route;

// Podmapy witryny wskazywane przez indeks /sitemap.xml.
Route::get('/sitemap-static.xml', [SeoController::class, 'sitemapStatic'])->name('sitemap.static');
Route::get('/sitemap-pages.xml', [SeoController::class, 'sitemapPages'])->name('sitemap.pages');
Route::get('/sitemap-categories.xml', [SeoController::class, 'sitemapCategories'])->name('sitemap.categories');
Route::get('/sitemap-shops.xml', [SeoController::class, 'sitemapShops'])->name('sitemap.shops');
Route::get('/sitemap-offers.xml', [SeoController::class, 'sitemapOffers'])->name('sitemap.offers');
Route::get('/sitemap-services.xml', [SeoController::class, 'sitemapServices'])->name('sitemap.services');
Route::get('/sitemap-promotions.xml', [SeoController::class, 'sitemapPromotions'])->name('sitemap.promotions');
Route::get('/sitemap-catalog-{area}.xml', [SeoController::class, 'sitemapCatalog'])
    ->whereIn('area', ['fauna', 'flora', 'equipment', 'care', 'decorations'])
    ->name('sitemap.catalog');
