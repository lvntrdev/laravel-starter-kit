<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\NotificationController;

/*
|--------------------------------------------------------------------------
| Notification Center Vendor Routes
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() via the
| moduleRouteRegistry() descriptor under the panel tier. No resource
| permission: every query is scoped to $request->user()'s own notifications
| (see NotificationController). The names are listed in
| CheckResourcePermission::PACKAGE_UNRESTRICTED_ROUTES so a consumer override
| stub loaded under check.permission is not denied as unresolved.
|
*/

Route::prefix('notifications')
    ->name('notifications.')
    ->controller(NotificationController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('list');
        Route::get('unread-count', 'unreadCount')->name('unread-count');
        Route::get('preferences', 'preferences')->name('preferences');

        Route::middleware('throttle:60,1')->group(function (): void {
            Route::post('read-all', 'markAllRead')->name('mark-all-read');
            Route::post('{id}/read', 'markRead')->name('mark-read');
            Route::put('preferences', 'savePreferences')->name('preferences.save');
        });
    });
