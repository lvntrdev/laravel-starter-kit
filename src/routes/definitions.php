<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\DefinitionManagementController;

/*
|--------------------------------------------------------------------------
| Definition Management Vendor Routes (Settings > Definitions)
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| Every route carries an EXPLICIT check.permission argument. The names avoid
| store/update/destroy on purpose: CheckResourcePermission would read those as
| the unseeded "definitions.*" permission.
|
| The read endpoint the forms use (/definitions) is separate and unchanged.
|
*/

Route::prefix('settings/definitions')
    ->name('settings.definitions.')
    ->controller(DefinitionManagementController::class)
    ->group(function (): void {
        Route::get('/', 'list')->middleware('check.permission:settings.read')->name('list');

        Route::middleware('check.permission:settings.update')->group(function (): void {
            Route::post('/', 'add')->name('add');
            Route::put('order', 'reorder')->name('reorder');
            Route::put('{definition}', 'save')->whereNumber('definition')->name('save');
            Route::delete('{definition}', 'remove')->whereNumber('definition')->name('remove');
        });
    });
