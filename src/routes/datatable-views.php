<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\DatatableViewController;

/*
|--------------------------------------------------------------------------
| Datatable Saved View Vendor Routes
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| No resource permission here: the controller checks the permission the table
| was registered with. The throttle has its own prefix: unprefixed limits share
| one counter per user.
|
*/

Route::prefix('datatable-views/{key}')
    ->name('datatable-views.')
    ->controller(DatatableViewController::class)
    ->group(function (): void {
        Route::get('/', 'list')->name('list');

        Route::middleware('throttle:60,1,datatable-views')->group(function (): void {
            Route::post('/', 'save')->name('save');
            Route::put('default', 'setDefault')->name('default');
            Route::patch('{view}', 'share')->whereNumber('view')->name('share');
            Route::delete('{view}', 'remove')->whereNumber('view')->name('remove');
        });
    });
