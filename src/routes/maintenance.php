<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\MaintenanceController;

/*
|--------------------------------------------------------------------------
| Maintenance Mode Vendor Routes (Settings > Maintenance Mode)
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| Gated by role. Only closing the site asks for a recent password: opening it
| again must stay easy. The names are in
| CheckResourcePermission::PACKAGE_ROUTE_PERMISSIONS for an override stub that
| is loaded under check.permission.
|
*/

Route::prefix('settings/maintenance')
    ->name('settings.maintenance.')
    ->controller(MaintenanceController::class)
    ->middleware('role:system_admin')
    ->group(function (): void {
        Route::get('/', 'show')->name('show');

        Route::middleware('throttle:10,1,maintenance')->group(function (): void {
            Route::post('/', 'enable')->middleware('password.confirm')->name('enable');
            Route::delete('/', 'disable')->name('disable');
        });
    });
