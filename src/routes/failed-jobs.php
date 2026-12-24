<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\FailedJobController;

/*
|--------------------------------------------------------------------------
| Failed Job Vendor Routes (Settings > Failed jobs)
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| Gated by role: exception texts can hold personal data, and a deleted job is
| gone for good. The names are in CheckResourcePermission::PACKAGE_ROUTE_PERMISSIONS
| for an override stub that is loaded under check.permission.
|
*/

Route::prefix('settings/failed-jobs')
    ->name('settings.failed-jobs.')
    ->controller(FailedJobController::class)
    ->middleware('role:system_admin')
    // At most 18 digits: a longer id does not fit the controller's int.
    ->where(['job' => '[0-9]{1,18}'])
    ->group(function (): void {
        Route::get('summary', 'summary')->name('summary');
        Route::get('dt', 'jobs')->name('dt');
        Route::get('{job}', 'detail')->name('detail');

        Route::middleware('throttle:30,1,failed-jobs')->group(function (): void {
            Route::post('retry-all', 'retryAll')->name('retry-all');
            Route::delete('/', 'flush')->name('flush');
            Route::post('{job}/retry', 'retry')->name('retry');
            Route::delete('{job}', 'remove')->name('remove');
        });
    });
