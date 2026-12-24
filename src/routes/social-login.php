<?php

use App\Http\Middleware\EnsurePasswordNotExpired;
use Illuminate\Support\Facades\Route;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;
use Lvntr\StarterKit\Http\Controllers\Admin\SettingsController;
use Lvntr\StarterKit\Http\Controllers\SocialLoginController;

/*
|--------------------------------------------------------------------------
| Social Login Vendor Routes
|--------------------------------------------------------------------------
|
| Mounted by StarterKitServiceProvider::registerRoutes() under the panel tier.
| The settings write carries an EXPLICIT check.permission argument; its name
| avoids "update" as the last segment on purpose, like settings.definitions.*.
|
| `redirect` and `callback` serve guests, so they drop the panel tier's auth
| layers. The others act on the signed-in user's own links and need no
| permission. All five names are in
| CheckResourcePermission::PACKAGE_UNRESTRICTED_ROUTES.
|
*/

Route::put('settings/social-login', [SettingsController::class, 'updateSocialLogin'])
    ->middleware('check.permission:settings.update')
    ->name('settings.social-login.save');

Route::name('social-login.')
    ->controller(SocialLoginController::class)
    ->whereIn('provider', SocialProviders::keys())
    ->group(function (): void {
        Route::middleware('throttle:social-login')
            ->withoutMiddleware(['auth', 'verified', EnsurePasswordNotExpired::class])
            ->group(function (): void {
                Route::get('auth/{provider}/redirect', 'redirect')->name('redirect');
                Route::get('auth/{provider}/callback', 'callback')->name('callback');
            });

        Route::get('social-accounts', 'accounts')->name('accounts');

        Route::middleware('password.confirm')->group(function (): void {
            Route::post('auth/{provider}/link', 'link')
                ->middleware('throttle:social-login')
                ->name('link');
            Route::delete('auth/{provider}/link', 'unlink')->name('unlink');
        });
    });
