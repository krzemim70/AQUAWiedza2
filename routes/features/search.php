<?php

use App\Http\Controllers\PublicSearchController;
use Illuminate\Support\Facades\Route;

// Publiczna wyszukiwarka katalogu i kodów kreskowych (/szukaj).
Route::get('/szukaj', PublicSearchController::class)->name('catalog.search');
