<?php

use App\Http\Controllers\ShopReviewController;
use Illuminate\Support\Facades\Route;

Route::prefix('zamowienia/{order}/opinia')->whereNumber('order')
    ->middleware(['auth', 'consents', 'access:shop_cart'])->name('orders.review.')->group(function () {
        Route::get('/', [ShopReviewController::class, 'create'])->name('create');
        Route::post('/', [ShopReviewController::class, 'store'])->name('store');
    });

Route::prefix('moje-konto/uslugi/{serviceRequest}/opinia')->whereNumber('serviceRequest')
    ->middleware(['auth', 'consents', 'access:shop_cart'])->name('account.service-requests.review.')->group(function () {
        Route::get('/', [ShopReviewController::class, 'createForService'])->name('create');
        Route::post('/', [ShopReviewController::class, 'storeForService'])->name('store');
    });

Route::middleware('access:public_offers')->group(function (): void {
    Route::get('/sklepy/{id}/opinie', [ShopReviewController::class, 'redirectLegacy'])
        ->whereNumber('id')->name('shops.reviews.legacy');
    Route::get('/sklepy/{shop:slug}/opinie', [ShopReviewController::class, 'index'])
        ->where('shop', '[a-z0-9-]+')->name('shops.reviews.index');
});
