<?php

use App\Http\Controllers\ShopTermsController;
use Illuminate\Support\Facades\Route;

Route::get('/regulamin-sklepow', ShopTermsController::class)->name('shops.terms.show');
