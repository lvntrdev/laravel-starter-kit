<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\GlobalSearchController;

/*
|--------------------------------------------------------------------------
| Global Search Vendor Route (Cmd+K record search)
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| The /admin prefix keeps it clear of an app's own public /search page. The
| throttle has its own prefix: unprefixed limits share one counter per user.
|
*/

Route::get('admin/search', GlobalSearchController::class)
    ->middleware('throttle:60,1,global-search')
    ->name('global-search.query');
