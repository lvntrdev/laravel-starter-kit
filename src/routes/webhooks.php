<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\Admin\WebhookController;

/*
|--------------------------------------------------------------------------
| Webhook Vendor Routes (Settings > Webhooks)
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| Gated by role, like the API clients: deliveries hold personal data, and
| whoever adds an endpoint can send data out of the app. The names are in
| CheckResourcePermission::PACKAGE_ROUTE_PERMISSIONS for an override stub that
| is loaded under check.permission.
|
*/

Route::prefix('settings/webhooks')
    ->name('settings.webhooks.')
    ->controller(WebhookController::class)
    ->middleware('role:system_admin')
    ->whereNumber(['endpoint', 'delivery'])
    ->group(function (): void {
        Route::get('dt', 'endpoints')->name('dt');
        Route::get('form/{endpoint?}', 'form')->name('form');
        Route::get('deliveries/dt', 'deliveries')->name('deliveries.dt');
        Route::get('deliveries/{delivery}', 'delivery')->name('deliveries.detail');

        Route::middleware('throttle:30,1,webhooks')->group(function (): void {
            Route::post('/', 'add')->name('add');
            Route::put('{endpoint}', 'save')->name('save');
            Route::delete('{endpoint}', 'remove')->name('remove');
            Route::post('{endpoint}/secret', 'renewSecret')->name('secret');
            Route::post('{endpoint}/test', 'sendTest')->name('test');
            Route::post('deliveries/{delivery}/retry', 'retry')->name('deliveries.retry');
        });
    });
