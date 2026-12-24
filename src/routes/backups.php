<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\BackupController;

/*
|--------------------------------------------------------------------------
| Backup Vendor Routes (Settings > Backups)
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| Gated by role, and download and delete by a recent password as well: an
| archive holds the database and the .env file. The names are in
| CheckResourcePermission::PACKAGE_ROUTE_PERMISSIONS for an override stub that
| is loaded under check.permission.
|
*/

Route::prefix('settings/backups')
    ->name('settings.backups.')
    ->controller(BackupController::class)
    ->middleware('role:system_admin')
    // BackupArchive::id()
    ->where(['archive' => '[0-9a-f]{64}'])
    ->group(function (): void {
        Route::get('/', 'index')->name('index');

        Route::middleware('throttle:10,1,backups')->group(function (): void {
            Route::post('/', 'start')->name('start');

            Route::middleware('password.confirm')->group(function (): void {
                Route::get('{archive}/download', 'download')->name('download');
                Route::delete('{archive}', 'remove')->name('remove');
            });
        });
    });
