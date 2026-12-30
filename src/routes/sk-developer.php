<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\DeveloperSettingsController;

Route::middleware('role:system_admin')
    ->prefix('sk-developer')
    ->name('sk-developer.')
    ->controller(DeveloperSettingsController::class)
    ->group(function (): void {
        Route::get('links', 'links')->name('links');
        Route::post('clear-cache', 'clearCache')->middleware('throttle:3,1,sk-developer')->name('clear-cache');
    });
