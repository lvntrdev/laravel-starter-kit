<?php

namespace Lvntr\StarterKit\Registrars;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Passkeys;
use Laravel\Passport\Passport;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Http\Middleware\EnsureUserIsActive;
use Lvntr\StarterKit\Support\LoginThrottleKey;
use Lvntr\StarterKit\Support\PasskeySupport;

/** @internal */
final class AuthSecurityRegistrar
{
    /**
     * Make `fortify.features` list passkeys exactly when the user model has the
     * contract and an admin switched `auth.passkeys` on.
     *
     * Fortify enables passkeys in its default config, so the entry has to be
     * removed; it has to be added as well, because a config cache never holds
     * a stored setting. No other entry is touched.
     */
    public static function gatePasskeys(): void
    {
        $features = array_values(array_diff((array) config('fortify.features', []), ['passkeys']));

        if (PasskeySupport::supported() && self::passkeysSwitchedOn()) {
            $features[] = 'passkeys';
        }

        config(['fortify.features' => $features]);

        // Fortify's route file reads the name at boot; null means no limit.
        if (config('fortify.limiters.passkeys') === null) {
            config(['fortify.limiters.passkeys' => 'passkeys']);
        }

        // Same for the password form and the two-factor code. The app's settings
        // bridge runs after this one and may still pick `login-relaxed`.
        foreach (['login', 'two-factor'] as $limiter) {
            if (config("fortify.limiters.{$limiter}") === null) {
                config(["fortify.limiters.{$limiter}" => $limiter]);
            }
        }

        // Fortify's own default is `6,1`: without a prefix every such throttle
        // counts on one key per user, so six uploads would lock this form.
        if (config('fortify.limiters.confirm-password') === null) {
            config(['fortify.limiters.confirm-password' => '6,1,confirm-password']);
        }
    }

    /**
     * A missing row or an unreadable settings store means off.
     */
    private static function passkeysSwitchedOn(): bool
    {
        if (SettingService::storedSettingsSuspended()) {
            return false;
        }

        try {
            // Not the Setting model: Eloquent has no connection before boot().
            $value = DB::table('settings')->where('group', 'auth')->where('key', 'passkeys')->value('value');
        } catch (\Throwable) {
            return false;
        }

        return (string) $value === '1';
    }

    /**
     * Passkey login never reaches the app's `authenticateUsing` closure, so the
     * "only an active account signs in" rule is enforced here as well.
     *
     * An app that calls Passkeys::authorizeLoginUsing() in its own provider
     * replaces this gate and has to repeat the rule.
     */
    public static function configurePasskeyLogin(Application $app): void
    {
        if (! class_exists(Passkeys::class)) {
            return;
        }

        // Asked again per request: cached routes and long-lived workers outlive the switch.
        Route::matched(static function (RouteMatched $event): void {
            if (str_starts_with($event->route->getActionName(), 'Laravel\\Passkeys\\')
                && ! (Features::enabled('passkeys') && self::passkeysSwitchedOn())) {
                abort(404);
            }
        });

        Passkeys::authorizeLoginUsing(
            static fn (Request $request, mixed $user): bool => EnsureUserIsActive::maySignIn($user),
        );

        // Fortify computes this in register(), before the app sets `fortify.home`.
        $app->booted(static fn () => config(['passkeys.redirect' => Fortify::redirects('login')]));
    }

    /**
     * A precognitive request must stop before the controller body on every route.
     */
    public static function keepPrecognitionFromWriting(): void
    {
        Route::matched(static function (RouteMatched $event): void {
            $route = $event->route;

            if ($event->request->isAttemptingPrecognition()
                && ! in_array(HandlePrecognitiveRequests::class, $route->middleware(), true)) {
                $route->middleware(HandlePrecognitiveRequests::class);
                $route->computedMiddleware = null;

                return;
            }

            if ($route->computedMiddleware === null || ! $event->request->isMethod('POST')) {
                return;
            }

            // Older copies of stubs/app/Providers/FortifyServiceProvider.php
            // append these guards on RouteMatched without clearing the cache.
            $guards = match ($route->getName()) {
                'register', 'register.store' => ['throttle:5,1', 'throttle:mail-trigger', 'turnstile'],
                'password.email' => ['throttle:mail-trigger', 'turnstile'],
                'verification.send', 'api.v1.auth.register' => ['throttle:mail-trigger'],
                default => [],
            };

            foreach ($guards as $guard) {
                if (! in_array($guard, $route->computedMiddleware, true)) {
                    $route->computedMiddleware = null;

                    return;
                }
            }
        });
    }

    /**
     * Configure Passport token lifetimes + optional scopes.
     */
    public static function configurePassport(): void
    {
        if (! class_exists('Laravel\Passport\Passport')) {
            return;
        }

        // Access token TTL: prefer minutes-based config, fall back to the
        // legacy `access_token_days` key when explicitly set.
        $accessMinutes = (int) config('starter-kit.passport.access_token_minutes', 60);
        $legacyAccessDays = config('starter-kit.passport.access_token_days');
        if ($legacyAccessDays !== null && $legacyAccessDays !== '') {
            $accessMinutes = (int) $legacyAccessDays * 24 * 60;
        }

        $refreshDays = (int) config('starter-kit.passport.refresh_token_days', 14);

        // Personal access tokens: prefer days-based config, fall back to
        // the legacy `personal_token_months` key when explicitly set.
        $personalDays = (int) config('starter-kit.passport.personal_token_days', 30);
        $legacyPersonalMonths = config('starter-kit.passport.personal_token_months');
        if ($legacyPersonalMonths !== null && $legacyPersonalMonths !== '') {
            $personalDays = (int) $legacyPersonalMonths * 30;
        }

        // Laravel 11 varsayılan auth.php'de 'api' guard artık yok.
        // Passport::createToken() guard'ı config'den aradığı için bulamazsa
        // LogicException fırlatır. Kullanıcı kendi guard'ını tanımlamışsa dokunma.
        if (! config('auth.guards.api')) {
            config(['auth.guards.api' => [
                'driver' => 'passport',
                'provider' => config('starter-kit.passport.provider', 'users'),
            ]]);
        }

        Passport::tokensExpireIn(now()->addMinutes($accessMinutes));
        Passport::refreshTokensExpireIn(now()->addDays($refreshDays));
        Passport::personalAccessTokensExpireIn(now()->addDays($personalDays));

        $scopes = config('starter-kit.passport.scopes', []);

        if (is_array($scopes) && $scopes !== []) {
            Passport::tokensCan($scopes);

            $defaultScopes = config('starter-kit.passport.default_scopes', []);

            if (is_array($defaultScopes) && $defaultScopes !== []) {
                Passport::setDefaultScope($defaultScopes);
            }
        }

        // The cookie this route hands out has no database row, so nothing can
        // revoke it: it would outlive a logout and a password reset.
        Route::matched(static function (RouteMatched $event): void {
            if ($event->route->getName() === 'passport.token.refresh'
                && ! config('starter-kit.passport.cookie_refresh', false)) {
                abort(404);
            }
        });
    }

    /**
     * Configure rate limiters.
     */
    public static function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Per-account limiter for POST /api/v1/auth/login
        // (stubs/routes/api/public-api.php).
        //
        // It lives HERE, in the vendor layer, and not in the published
        // FortifyServiceProvider, because the route file that names it is a
        // published stub too and `sk:update` refreshes published files
        // INDEPENDENTLY of one another: a consumer who had customised their
        // provider (preserved on a hash mismatch) but not their route file
        // (refreshed, hash matched) would end up with a route naming a limiter
        // nobody registered, and Laravel answers that with a
        // MissingRateLimiterException — a 500 on every API login. A limiter
        // shipped from vendor cannot go missing. A consumer who wants different
        // numbers still overrides it by re-declaring the same name in their own
        // provider, which boots after this one.
        //
        // A SEPARATE limiter from the web 'login' one, not a reuse, for two
        // reasons:
        //
        //   1. It can never be relaxed. The login-throttle setting rewrites
        //      config('fortify.limiters.login'), which only Fortify's own route
        //      registration reads; the API route names this limiter literally,
        //      so no admin toggle reaches it.
        //   2. It preserves the endpoint's historical 5/min-per-IP ceiling. The
        //      web 'login' limiter allows 10/min per IP — reusing it would have
        //      doubled what a single IP may spend on the API.
        //
        // The per-email limit is the actual fix: until it existed, an attacker
        // spreading attempts for one account across many IPs hit no per-account
        // cap on the API at all. A separate email+IP limit like the web
        // limiter's would be dead weight here — it can never trip before the
        // 5/min IP limit does.
        //
        // Keyed on the literal 'email' field, deliberately NOT
        // Fortify::username(): the API login contract is fixed to `email`
        // (App\Http\Requests\Api\Auth\LoginRequest, App\Domain\Auth\DTOs\LoginDTO),
        // so a consumer who repoints fortify.username at another column would
        // otherwise collapse every API attempt into one empty-email bucket and
        // lock the endpoint out for everyone at 3 requests a minute.
        RateLimiter::for('api-login', function (Request $request) {
            // The body is unvalidated here — the limiter runs BEFORE
            // LoginRequest. A non-string `email` (an array, an object) must not
            // reach a string cast: that raises "Array to string conversion",
            // which the error handler turns into a 500 on a payload that used
            // to answer 422. A missing or non-string value gets no per-email
            // limit at all rather than sharing one global empty-email bucket
            // that anyone could hold at 429; such a request is rejected by
            // validation moments later anyway.
            $account = LoginThrottleKey::for('email', $request->input('email'));

            $limits = [Limit::perMinute(5)->by('ip:'.(string) $request->ip())];

            if ($account !== '') {
                $limits[] = Limit::perMinute(3)->by('email:'.$account);
            }

            return $limits;
        });

        // Defaults of `fortify.limiters.login` and `.two-factor` (see
        // gatePasskeys()). The published FortifyServiceProvider boots later and
        // declares the same names again, so an app's own numbers win.
        RateLimiter::for('login', function (Request $request) {
            $account = LoginThrottleKey::for(Fortify::username(), $request->input(Fortify::username()));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(10)->by('ip:'.$ip),
                Limit::perMinute(5)->by('email-ip:'.$account.'|'.$ip),
                Limit::perMinute(3)->by('email:'.$account),
            ];
        });
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by(
            'login:'.($request->session()->get('login.id') ?? 'ip:'.$request->ip()),
        ));

        // `passkeys` is the default of `fortify.limiters.passkeys` (see
        // gatePasskeys()); `social-login` is named in src/routes/social-login.php.
        // Their own limiters, so the login-throttle setting cannot relax them.
        foreach (['passkeys', 'social-login'] as $limiter) {
            RateLimiter::for($limiter, function (Request $request) {
                $limits = [Limit::perMinute(10)->by('ip:'.(string) $request->ip())];

                $userId = $request->user()?->getAuthIdentifier();

                if ($userId !== null) {
                    $limits[] = Limit::perMinute(10)->by('user:'.$userId);
                }

                return $limits;
            });
        }
    }
}
