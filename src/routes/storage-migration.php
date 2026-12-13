<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\StorageMigrationController;

/*
|--------------------------------------------------------------------------
| Storage Migration Vendor Routes
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() via the
| moduleRouteRegistry() descriptor under web + auth + verified. Every route
| carries an EXPLICIT `check.permission:settings.update` — status included,
| it exposes the storage layout and disk names. The explicit argument is what
| makes these names pass CheckResourcePermission's parameterless group pass
| and sk:doctor's unresolved-route audit when a consumer override stub is
| loaded under check.permission; they are deliberately NOT in
| PACKAGE_UNRESTRICTED_ROUTES.
|
| Names follow the settings routes (`settings.update.storage`): no `admin.`
| prefix — routes/web.php is mounted without a name or URL prefix.
| Purge is CLI-only by design and has no route.
|
*/

Route::prefix('settings/storage-migration')
    ->name('settings.storage-migration.')
    ->controller(StorageMigrationController::class)
    ->middleware('check.permission:settings.update')
    ->group(function (): void {
        Route::get('status', 'status')->name('status');

        Route::middleware('throttle:6,1')->group(function (): void {
            Route::post('start', 'start')->name('start');
            Route::post('verify', 'verify')->name('verify');
        });
    });
