<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\DatatableExportController;

/*
|--------------------------------------------------------------------------
| Queued Datatable Export Vendor Routes
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| No resource permission here: the controller checks the permission the export
| was registered with. The throttle has its own prefix: unprefixed limits share
| one counter per user.
|
*/

Route::prefix('datatable-exports')
    ->name('datatable-exports.')
    ->controller(DatatableExportController::class)
    ->group(function (): void {
        Route::post('{key}', 'store')
            ->middleware('throttle:10,1,datatable-exports')
            ->name('start');

        Route::get('{key}/{id}', 'download')
            ->whereUuid('id')
            ->name('download');
    });
