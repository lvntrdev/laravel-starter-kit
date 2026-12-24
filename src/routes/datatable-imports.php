<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\DatatableImportController;

/*
|--------------------------------------------------------------------------
| Datatable CSV Import Vendor Routes
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| No resource permission here: the controller checks the permission the import
| was registered with. The throttle has its own prefix: unprefixed limits share
| one counter per user.
|
*/

Route::prefix('datatable-imports')
    ->name('datatable-imports.')
    ->controller(DatatableImportController::class)
    ->group(function (): void {
        Route::get('{key}', 'columns')->name('columns');
        Route::get('{key}/template', 'template')->name('template');

        Route::middleware('throttle:30,1,datatable-imports')->group(function (): void {
            Route::post('{key}/preview', 'preview')->name('preview');
            Route::post('{key}', 'run')->name('run');
        });
    });
