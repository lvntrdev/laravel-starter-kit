<?php

use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Http\Controllers\ImpersonationController;

/*
|--------------------------------------------------------------------------
| Impersonation Vendor Routes
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() via the
| moduleRouteRegistry() descriptor under web + auth + verified. No resource
| permission: StartImpersonationAction authorizes through
| CanImpersonateQuery (feature flag, actor role, hierarchy), and `leave` must
| be reachable by whoever the session currently is — the impersonated user.
| Both names are listed in CheckResourcePermission::PACKAGE_UNRESTRICTED_ROUTES
| so a consumer override stub loaded under check.permission is not denied as
| unresolved.
|
| ORDER IS LOAD-BEARING: `leave` is registered before `{user}`. Both are POST
| under the same prefix and routes match in registration order, so the
| wildcard would otherwise capture "leave" as a user key.
|
| `leave` drops `verified`: the session belongs to the TARGET while
| impersonating, and an unverified target must not lock the impersonator out
| of their own account.
|
*/

Route::prefix('impersonation')
    ->name('impersonation.')
    ->controller(ImpersonationController::class)
    ->group(function (): void {
        Route::post('leave', 'leave')
            ->name('leave')
            ->withoutMiddleware(['verified']);

        Route::post('{user}', 'start')
            ->name('start')
            ->middleware('throttle:10,1');
    });
