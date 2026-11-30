<?php

use App\Http\Controllers\ReportCatalogPhotoController;
use Illuminate\Support\Facades\Route;

Route::post('/katalog/{area}/{id}/zdjecie/{photo}/zglos', ReportCatalogPhotoController::class)
    ->whereNumber('photo')
    ->middleware('throttle:5,1,photo-report:')
    ->name('catalog.photo.report');
