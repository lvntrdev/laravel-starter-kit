<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\SettingsController;

/*
|--------------------------------------------------------------------------
| Announcement Banner Vendor Route (Settings > Announcement)
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| The write carries an EXPLICIT check.permission argument; its name avoids
| "update" as the last segment on purpose, like settings.definitions.*.
|
*/

Route::put('settings/system-banner', [SettingsController::class, 'updateSystemBanner'])
    ->middleware('check.permission:settings.update')
    ->name('settings.system-banner.save');
