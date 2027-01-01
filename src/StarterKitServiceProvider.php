<?php

namespace Lvntr\StarterKit;

use App\Enums\RoleEnum;
use App\Models\User;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Log\ContextLogProcessor;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\ConfigCacheCommand;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\FileLoader;
use Inertia\Inertia;
use Lvntr\ApiDock\ApiDockServiceProvider;
use Lvntr\StarterKit\Domain\DatatableExport\DatatableExportRegistry;
use Lvntr\StarterKit\Domain\DatatableImport\DatatableImportRegistry;
use Lvntr\StarterKit\Domain\DatatableView\DatatableViewRegistry;
use Lvntr\StarterKit\Domain\FileManager\Policies\MediaPolicy;
use Lvntr\StarterKit\Domain\GlobalSearch\GlobalSearchRegistry;
use Lvntr\StarterKit\Domain\GlobalSearch\KitSearchProviders;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Domain\Impersonation\Queries\CanImpersonateQuery;
use Lvntr\StarterKit\Domain\Notification\NotificationTypeRegistry;
use Lvntr\StarterKit\Domain\Setting\SystemBanner;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\PendingSocialIdentity;
use Lvntr\StarterKit\Domain\SocialLogin\SocialProviders;
use Lvntr\StarterKit\Domain\Webhook\WebhookEventRegistry;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Http\Middleware\EnsureUserIsActive;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Lvntr\StarterKit\Http\Responses\DatatableQueryBuilder;
use Lvntr\StarterKit\Registrars\AuthSecurityRegistrar;
use Lvntr\StarterKit\Registrars\BackwardCompatAliasRegistrar;
use Lvntr\StarterKit\Registrars\DataEncryptionRegistrar;
use Lvntr\StarterKit\Registrars\KitEventRegistrar;
use Lvntr\StarterKit\Registrars\ModuleRouteRegistrar;
use Lvntr\StarterKit\Support\CaptchaProvider;
use Lvntr\StarterKit\Support\DeferredDeleteMediaFilesystem;
use Lvntr\StarterKit\Support\MaskingLogProcessor;
use Lvntr\StarterKit\Support\MediaPathGenerator;
use Lvntr\StarterKit\Support\PersonalDataMasker;
use Lvntr\StarterKit\Support\Scramble\ApiResponseExtension;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\Filesystem as MediaFilesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class StarterKitServiceProvider extends ServiceProvider
{
    /**
     * Whether the Scramble document transformers have been registered in this
     * process (Scramble's configure() state is process-global, so appending
     * the bearer transformer twice would duplicate it). Extensions are NOT
     * guarded by this — see applyScrambleDocumentWiring().
     */
    private static bool $scrambleTransformersRegistered = false;

    /**
     * Register package services.
     */
    public function register(): void
    {
        // Helper autoload order: load the consumer-published copy FIRST (when
        // present) so its function declarations register before the vendor
        // helper's `function_exists` guards run. The vendor file then fills in
        // any helper the consumer did not override.
        //
        // We load helpers here (instead of via `autoload.files` in
        // composer.json) because Composer would load the vendor copy before
        // the consumer's, and the symlinked `vendor/lvntr/laravel-starter-kit`
        // path makes a `dirname(__DIR__, 4)` walk inside the helper file
        // unreliable for locating the consumer copy. Loading from the
        // ServiceProvider lets us use `base_path()` directly.
        $userHelpers = base_path('app/Helpers/sk-helpers.php');
        if (is_file($userHelpers)) {
            require_once $userHelpers;
        }

        require_once __DIR__.'/sk-helpers.php';

        $this->mergeConfigFrom(__DIR__.'/../config/starter-kit.php', 'starter-kit');

        // Keeps decrypted settings out of bootstrap/cache/config.php.
        $this->app->extend(
            ConfigCacheCommand::class,
            static fn (ConfigCacheCommand $command, $app): ConfigCacheCommand => new Console\Commands\ConfigCacheCommand($app->make('files')),
        );

        // Task 6/7 hook: file-manager config will live at
        // config/file-manager.php in the package once that domain is moved
        // vendor-first. Guard with file_exists() so we can land this hook
        // in Task 1 without breaking anything until the file ships.
        $fileManagerConfig = __DIR__.'/../config/file-manager.php';
        if (file_exists($fileManagerConfig)) {
            $this->mergeConfigFrom($fileManagerConfig, 'file-manager');
        }

        // Backward-compatibility aliases: consumer apps generated before
        // v13.5.1 still import these classes from the `App\` namespace; the
        // aliases make those imports resolve to the vendor classes so consumer
        // code keeps working. New installs should import directly from
        // `Lvntr\StarterKit\*`. The tiering (unconditional vs. consumer-
        // overridable) lives in backwardCompatAliasPlan().
        //
        // `base_path()` can be unavailable mid-bootstrap, so fall back to the
        // application instance when the helper is missing.
        $basePath = function_exists('base_path') ? base_path() : $this->app->basePath();

        BackwardCompatAliasRegistrar::register($this->resolveBackwardCompatAliases($basePath));

        // Make the vendor `sk-*` PHP lang files resolvable WITHOUT a namespace
        // (e.g. __('sk-bulk.result')), so the 21 vendor src/ callers keep working
        // after the lang bulk-copy is cut (v15.x Faz 5). Registered in register()
        // — before the translator resolves on the first __() call — by extending
        // the framework's `translation.loader` so the vendor lang dir is inserted
        // BETWEEN the framework defaults and the consumer's app/lang path.
        $this->registerNamespacelessKitTranslations();

        DataEncryptionRegistrar::register($this->app);

        $this->registerLogMasking();

        // A refused settings form is flashed to the session with its input;
        // Laravel only leaves out fields named like a password.
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if (method_exists($handler, 'dontFlash')) {
                $handler->dontFlash(array_map(
                    static fn (string $key): string => "{$key}_client_secret",
                    SocialProviders::keys(),
                ));
            }
        });

        $this->registerMediaFilesystem();

        // The kit's own providers go in while the registry is built, so an app
        // registering the same key later always wins.
        $this->app->singleton(GlobalSearchRegistry::class, static function (): GlobalSearchRegistry {
            $registry = new GlobalSearchRegistry;
            KitSearchProviders::register($registry);

            return $registry;
        });

        $this->app->singleton(DatatableExportRegistry::class, static function (): DatatableExportRegistry {
            $registry = new DatatableExportRegistry;

            // The App\ name on purpose (aliased to the vendor class unless the app
            // ships its own copy): the queued file must hold what the table shows,
            // and the Users controller resolves the query by that name.
            $registry->register(
                'users',
                'users.export',
                static fn (User $user): DatatableQueryBuilder => app('App\Domain\User\Queries\UserDatatableQuery')->builder($user),
            );

            return $registry;
        });

        $this->app->singleton(DatatableImportRegistry::class, static function (): DatatableImportRegistry {
            $registry = new DatatableImportRegistry;

            // The App\ name for the same reason: an app's own copy must win.
            $registry->register('users', 'users.import', 'App\Domain\User\Actions\ImportUsersAction');

            return $registry;
        });

        $this->app->singleton(DatatableViewRegistry::class, static function (): DatatableViewRegistry {
            $registry = new DatatableViewRegistry;
            $registry->register('users', 'users.read');

            return $registry;
        });

        $this->app->singleton(NotificationTypeRegistry::class);
        $this->app->singleton(WebhookEventRegistry::class);

        // The kit's documentation UI is api-dock (`api-dock`, `api-dock/spec`),
        // which documents the SAME `default` Scramble API. Scramble's own
        // `docs/api` + `docs/api.json` routes would serve a second, unstyled
        // copy of that document, so they are switched off.
        //
        // MUST run in register(): `Scramble::ignoreDefaultRoutes()` only flips
        // the `Scramble::$defaultRoutesIgnored` static, which ScrambleServiceProvider
        // reads in its own `bootingPackage()` (it calls `expose(false)` there).
        // Every provider's register() precedes every provider's boot(), so this
        // is the only phase that is order-independent — from boot() it would be a
        // coin flip on provider order and the routes would often still register.
        //
        // Both class_exists() checks are load-bearing. Scramble's guards an
        // install that removed it. api-dock's guards the window where the
        // replacement is NOT there: a consumer who pulled this version's source
        // without letting Composer resolve its new requirement (a path/VCS
        // repository on `dev-main`, a vendor dir restored from an older lock, an
        // install that pinned api-dock away). Switching `docs/api` off in that
        // window would leave the app with NO documentation surface at all —
        // `api-dock` is not registered either — and the API Routes screen hides
        // its panel button on the same missing route. Never retire the old
        // surface unless the new one is actually there to take over.
        if (class_exists(Scramble::class) && class_exists(ApiDockServiceProvider::class)) {
            Scramble::ignoreDefaultRoutes();
        }

        $this->secureApiDockDefaults();

        // booting(): after every register() (Fortify has merged its config) and
        // before any boot() (Fortify has not built its routes yet).
        $this->app->booting(AuthSecurityRegistrar::gatePasskeys(...));
    }

    /**
     * Close the api-dock surface when the consumer has not published
     * `config/api-dock.php` yet.
     *
     * api-dock ships `enabled => true`, `middleware => ['web']` and
     * `gate.enabled => false`, so its panel, `/spec` and the try-it proxy are
     * ANONYMOUS on the package defaults. The kit's gated stack lives in
     * `stubs/config/api-dock.php`, which only reaches the app through
     * `sk:install` / `sk:update` — an existing consumer that runs `composer
     * update` alone (or upgrades and postpones `sk:update`) would serve the
     * whole internal API surface, and an outbound request proxy, to the public
     * in that window. Authorization must not depend on a scaffold step.
     *
     * Only the untouched package default (`['web']`) is replaced, so a consumer
     * who published the config and edited the stack keeps their own decision —
     * this is a safe default, not a lock. Runs in register(): api-dock builds
     * its route middleware from this config when it loads its route file during
     * boot.
     *
     * If `App\Http\Middleware\CheckApiDocsAccess` is absent (the kit was never
     * installed into this app), there is no gate to install, so the surface is
     * switched off entirely rather than left open — fail closed either way.
     */
    private function secureApiDockDefaults(): void
    {
        if (! class_exists(ApiDockServiceProvider::class)) {
            return;
        }

        if (config('api-dock.middleware') !== ['web']) {
            return;
        }

        $gate = 'App\Http\Middleware\CheckApiDocsAccess';

        if (! class_exists($gate)) {
            config(['api-dock.enabled' => false]);

            return;
        }

        config(['api-dock.middleware' => ['web', 'auth', $gate]]);
    }

    /**
     * Make the physical removal of a media object wait for the commit of the
     * transaction that removed its row.
     *
     * Spatie deletes the file from `MediaObserver::deleted()`, i.e. INSIDE the
     * caller's transaction. Every kit force-delete path opens one (folder
     * cascade, bulk delete, empty trash), so a rollback anywhere in that
     * transaction used to restore the rows while leaving the already-removed
     * files gone — a row pointing at bytes that no longer exist, which nothing
     * can undo. {@see DeferredDeleteMediaFilesystem} moves the removal behind
     * `afterCommit()`.
     *
     * Bound at the ONE choke point every removal goes through
     * (`Filesystem::removeAllFiles()`), so no delete action, observer or
     * command has to remember the ordering.
     *
     * `bind`, not `singleton`: Spatie does not bind this class at all, so
     * `app(Filesystem::class)` builds a fresh instance per resolve today, and
     * this keeps that lifecycle byte-for-byte. An app that bound the class
     * itself is left alone — its binding is the one Spatie must keep using,
     * and the guard also covers the reverse order (an app provider registers
     * after this one and simply wins).
     */
    private function registerMediaFilesystem(): void
    {
        if ($this->app->bound(MediaFilesystem::class)) {
            return;
        }

        $this->app->bind(
            MediaFilesystem::class,
            static fn ($app): MediaFilesystem => new DeferredDeleteMediaFilesystem($app->make(FilesystemFactory::class)),
        );
    }

    /** Clear the cached data encrypter so the next use reads the current keys. */
    public static function flushDataEncrypter(): void
    {
        DataEncryptionRegistrar::flush();
    }

    /**
     * Insert the vendor `resources/lang` directory into the translation loader's
     * namespace-less path list so `__('sk-*')` group keys resolve from the package
     * without a `starter-kit::` prefix.
     *
     * Precedence (override invariant): the framework's default loader is built with
     * paths `[frameworkDefaults, app/lang]` and `FileLoader::loadPaths()` merges them
     * with `array_replace_recursive` — LAST path wins. We rebuild the loader with
     * `[frameworkDefaults, vendor/resources/lang, app/lang]`, so a consumer's own
     * `app/lang/{locale}/sk-*.php` override still wins over the vendor copy, while
     * the vendor copy wins over (and falls back to) the framework defaults. Missing
     * app keys fall back to vendor; missing vendor keys fall back to framework.
     *
     * This is the PHP half of the two-consumer lang invariant (the Vite/i18n half
     * lives in stubs/resources/js/app.ts). `validation.php` is intentionally NOT
     * vendor-resident — it stays a consumer-owned framework-default override stub —
     * and the existing `starter-kit::` namespace + JSON registration in
     * registerTranslations() is left untouched.
     */
    private function registerNamespacelessKitTranslations(): void
    {
        $vendorLangPath = __DIR__.'/../resources/lang';

        $this->app->extend('translation.loader', function ($loader, $app) use ($vendorLangPath) {
            // Only reorder a FileLoader (the framework default). Custom loaders are
            // left as-is so we never break a consumer's replacement.
            if (! $loader instanceof FileLoader) {
                return $loader;
            }

            $paths = $loader->paths();

            // Skip if already present (idempotent — defensive against double-extend).
            if (in_array($vendorLangPath, $paths, true)) {
                return $loader;
            }

            // Insert the vendor path just before the LAST entry (the app/lang path),
            // so app overrides keep winning. If the shape is unexpected (no app path),
            // fall back to appending — vendor still resolves, app override unaffected.
            if (count($paths) >= 1) {
                array_splice($paths, count($paths) - 1, 0, [$vendorLangPath]);
            } else {
                $paths[] = $vendorLangPath;
            }

            return new FileLoader($app['files'], $paths);
        });
    }

    /** @return array<string, string> */
    protected function backwardCompatAliasPlan(string $basePath): array
    {
        return BackwardCompatAliasRegistrar::plan($basePath);
    }

    /** @return array<string, string> */
    protected function resolveBackwardCompatAliases(string $basePath): array
    {
        if (! $this->backwardCompatAliasCacheEnabled()) {
            return $this->backwardCompatAliasPlan($basePath);
        }

        return BackwardCompatAliasRegistrar::resolve(
            $this->aliasManifestPath(),
            fn (): array => $this->backwardCompatAliasPlan($basePath),
            $this->aliasInvalidationSignals(...),
        );
    }

    /**
     * Whether the resolved alias plan may be cached to disk.
     *
     * Disabled in `local`/`testing`: override files change frequently there and
     * a stale manifest would silently shadow (or drop) a consumer override.
     */
    protected function backwardCompatAliasCacheEnabled(): bool
    {
        return ! $this->app->environment('local', 'testing');
    }

    /**
     * Absolute path of the cached alias manifest (bootstrap/cache).
     */
    protected function aliasManifestPath(): string
    {
        return $this->app->bootstrapPath(BackwardCompatAliasRegistrar::MANIFEST_RELATIVE);
    }

    /**
     * Files whose modification means the override surface may have changed, so
     * the cached alias manifest must be recomputed. Newer-than-manifest ⇒ stale.
     *
     * @return array<int, string>
     */
    protected function aliasInvalidationSignals(): array
    {
        $base = $this->app->basePath();

        return [
            // Rewritten by every `composer dump-autoload` (install/eject/upgrade
            // and any manual override add/remove under an optimized autoloader).
            $base.'/vendor/composer/autoload_classmap.php',
            // Bumped by composer update/require/remove (package version changes
            // that could alter the alias set).
            $base.'/composer.lock',
        ];
    }

    /** Clear the alias manifest so the next boot scans for app override files. */
    public static function flushBackwardCompatAliasCache(): void
    {
        BackwardCompatAliasRegistrar::flush();
    }

    /**
     * Bootstrap package services.
     */
    public function boot(): void
    {
        $this->applyVendorConfigDefaults();
        $this->app->booted(fn () => $this->configureDataEncryption());
        ModuleRouteRegistrar::registerRouteModelBindings();
        $this->configureModels();
        AuthSecurityRegistrar::configurePassport();
        $this->configureGates();
        $this->configurePolicies();
        $this->configureRateLimiting();
        AuthSecurityRegistrar::configurePasskeyLogin($this->app);
        AuthSecurityRegistrar::keepPrecognitionFromWriting();
        $this->configureScramble();
        $this->passCspNonceToApiDock();
        $this->registerCommands();
        KitEventRegistrar::registerListeners($this->app);
        KitEventRegistrar::registerWebhookEvents($this->app);
        $this->registerTranslations();
        $this->registerPublishables();
        $this->registerMigrations();
        $this->registerViews();

        // Middleware aliases — registered here so new vendor-first installs
        // resolve both alias names to the same vendor class. ServiceProvider
        // boot() runs AFTER bootstrap/app.php's withMiddleware() closure, so
        // even when consumer apps call Bootstrap::middleware() and register
        // 'check.permission' with their own App\Http\Middleware\CheckResourcePermission,
        // the vendor alias re-registration here wins last. Functionally this
        // is safe: the consumer's CheckResourcePermission and the vendor's
        // implementation both delegate to the same Spatie permission table.
        // Consumers needing a true override should bind the vendor class to
        // their own subclass via the container, not via alias re-registration.
        /** @var Router $router */
        $router = $this->app['router'];
        $router->aliasMiddleware('check.permission', CheckResourcePermission::class);
        $router->aliasMiddleware('check.resource.permission', CheckResourcePermission::class);
        $router->aliasMiddleware('sk.active', EnsureUserIsActive::class);
        $router->aliasMiddleware('sk.impersonation', PreventDuringImpersonation::class);

        // The maintenance check runs before cookies are decrypted, so it can
        // only read the bypass cookie of Settings > Maintenance Mode as it is.
        // The cookie is signed by the framework and holds no secret.
        EncryptCookies::except('laravel_maintenance');

        $this->app->booted(function () use ($router): void {
            $this->attachActiveUserMiddleware($router);
            $this->attachSessionAuthenticationMiddleware($router);
            $this->attachImpersonationGuardMiddleware($router);
        });

        $this->registerRoutes();
        $this->shareInertiaData();
    }

    /**
     * Append EnsureUserIsActive to the `web` and `api` middleware groups.
     *
     * Done here rather than in Bootstrap::middleware() so an EXISTING install
     * picks the guard up on `composer update` without editing bootstrap/app.php.
     *
     * TIMING — deferred to `booted()`, deliberately. EVERY kernel middleware
     * setter (setMiddlewareGroups, appendMiddlewareToGroup, …) ends in
     * Kernel::syncMiddlewareToRouter(), which calls Router::middlewareGroup()
     * and REPLACES a group wholesale, so anything that touches the kernel after
     * us would silently drop this append. The normal path — withMiddleware()'s
     * `afterResolving(HttpKernel)` hook — fires when the kernel is resolved,
     * strictly before BootProviders, so boot() would already be safe; running
     * on `booted()` additionally puts us after every OTHER provider's boot(),
     * which is the only window a package could still reach the kernel. Groups
     * are expanded by the router at dispatch time, so being late costs nothing
     * and stays correct under `route:cache`.
     *
     * Two defensive rules, both about never surprising a consumer:
     *
     *   1. A group the app does not define is SKIPPED, not created.
     *      Router::pushMiddlewareToGroup() would happily invent an `api` group
     *      on an app that deliberately has none; a phantom group is a config
     *      the operator never wrote.
     *   2. A group that already carries the middleware — by class OR by the
     *      `sk.active` alias, which pushMiddlewareToGroup()'s own in_array()
     *      dedupe cannot see — is left alone, so a consumer who wired it by
     *      hand does not get it twice.
     */
    private function attachActiveUserMiddleware(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();

        foreach (['web', 'api'] as $group) {
            if (! array_key_exists($group, $groups)) {
                continue;
            }

            $existing = (array) $groups[$group];

            if (in_array(EnsureUserIsActive::class, $existing, true)
                || in_array('sk.active', $existing, true)) {
                continue;
            }

            $router->pushMiddlewareToGroup($group, EnsureUserIsActive::class);
        }
    }

    /**
     * Append Laravel's AuthenticateSession to the `web` middleware group.
     *
     * WHY — a session is only as dead as its store says it is. The `database`
     * driver can delete rows by user, but file/redis/memcached/cookie stores
     * have no index from user to session, so "log out other devices" and a
     * password change used to leave those sessions working until they expired.
     * AuthenticateSession stamps every authenticated session with an HMAC of
     * the password hash and logs the session out the moment the two disagree,
     * so a purge (which rehashes the password) or ANY password change ends
     * every other session on every driver on its next request. Remember-me
     * cookies carry the same hash, so they die with it.
     *
     * WHY `web` ONLY — token guards (Passport, the `api` group) have no
     * session to stamp; their credentials are revoked elsewhere.
     *
     * UPGRADE SAFETY — a session that has no stored hash yet (every session
     * opened before this release) is STAMPED on its first request, not logged
     * out, so `composer update` signs nobody out.
     *
     * REDIRECT — a mismatch throws AuthenticationException with the target
     * from AuthenticateSession::redirectUsing(), which Bootstrap::middleware()'s
     * `redirectTo(guests: '/login')` already registers.
     *
     * Same timing and the same two defensive rules as
     * attachActiveUserMiddleware(): deferred to `booted()`; a missing `web`
     * group is SKIPPED, never created; a group that already lists the class
     * or the `auth.session` alias is left alone.
     */
    private function attachSessionAuthenticationMiddleware(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();

        if (! array_key_exists('web', $groups)) {
            return;
        }

        $existing = (array) $groups['web'];

        if (in_array(AuthenticateSession::class, $existing, true)
            || in_array('auth.session', $existing, true)) {
            return;
        }

        $router->pushMiddlewareToGroup('web', AuthenticateSession::class);
    }

    /**
     * Append PreventDuringImpersonation to the `web` middleware group.
     *
     * Vendor-side for the same reason as the two attaches above: an existing
     * install gets the impersonation route block on `composer update`, with no
     * bootstrap/app.php edit. `web` only — impersonation is a web-session
     * feature; token guards never carry the session keys.
     *
     * Same timing and the same two defensive rules as
     * attachActiveUserMiddleware(): deferred to `booted()`; a missing `web`
     * group is SKIPPED, never created; a group that already lists the class
     * or the `sk.impersonation` alias is left alone.
     */
    private function attachImpersonationGuardMiddleware(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();

        if (! array_key_exists('web', $groups)) {
            return;
        }

        $existing = (array) $groups['web'];

        if (in_array(PreventDuringImpersonation::class, $existing, true)
            || in_array('sk.impersonation', $existing, true)) {
            return;
        }

        $router->pushMiddlewareToGroup('web', PreventDuringImpersonation::class);
    }

    /**
     * Share file-manager settings with Inertia so Vue components can read them
     * without explicit prop passing.
     */
    private function shareInertiaData(): void
    {
        if (! class_exists(Inertia::class)) {
            return;
        }

        Inertia::share('fileManagerSettings', fn () => [
            'enable_trash' => (bool) config('file-manager.settings.enable_trash', true),
        ]);

        // Vendor-side, so a consumer's customised HandleInertiaRequests copy
        // still carries it. Lazy: resolved per response.
        Inertia::share('impersonation', fn () => $this->impersonationProp());

        // The profile page shows its notifications tab only when the app
        // registered a type the user can switch off.
        Inertia::share('hasNotificationPreferences', fn () => ! app(NotificationTypeRegistry::class)->isEmpty());

        // Which CAPTCHA widget the auth pages render: 'turnstile' | 'recaptcha',
        // never null. Server-resolved (settings → config → turnstile), the same
        // decision TurnstileRule verifies against.
        Inertia::share('captchaProvider', fn () => CaptchaProvider::current());

        // The deploy sub-path ('/panel', '' at the web root) for withBasePath():
        // Inertia's page URL already contains it, so the client cannot derive
        // it by comparing that URL with location.pathname.
        Inertia::share('basePath', fn () => request()->getBaseUrl());

        // The announcement from Settings > Announcement; signed-in users only.
        Inertia::share('systemBanner', fn () => request()->user() === null ? null : SystemBanner::current());

        // Sign-in buttons, and the provider account the register form is for.
        Inertia::share('socialLogin', fn () => $this->socialLoginProp());
    }

    /**
     * The `socialLogin` shared prop. `pending` carries personal data and is only
     * filled on the register page; opening the login page drops it, so the next
     * person at a shared computer does not find it.
     *
     * @return array{providers: list<array{key: string, label: string, icon: string, url: string}>, pending: array{label: string, email: string|null, first_name: string, last_name: string, token: string}|null, can_manage: bool}
     */
    private function socialLoginProp(): array
    {
        $request = request();
        $pending = null;

        if ($request->hasSession()) {
            if ($request->routeIs('login')) {
                PendingSocialIdentity::forget($request->session());
            } elseif ($request->routeIs('register')) {
                $pending = PendingSocialIdentity::forForm($request->session());
            }
        }

        $enabled = SocialProviders::enabled();

        return [
            'providers' => array_map(static fn (string $key): array => [
                'key' => $key,
                'label' => SocialProviders::label($key),
                'icon' => SocialProviders::icon($key),
                // Root-relative: the client puts a deploy sub-path in front.
                'url' => "/auth/{$key}/redirect",
            ], $enabled),
            'pending' => $pending,
            'can_manage' => $enabled !== [] || $this->hasSocialAccounts($request),
        ];
    }

    /**
     * Whether the profile page still has links to show with every provider
     * switched off. Asked there only, so other pages cost no query; false while
     * the table is not migrated yet.
     */
    private function hasSocialAccounts(Request $request): bool
    {
        $user = $request->routeIs('profile') ? $request->user() : null;

        return $user !== null && (bool) rescue(
            fn (): bool => SocialAccount::query()->where('user_id', (string) $user->getAuthIdentifier())->exists(),
            false,
            false,
        );
    }

    /**
     * The `impersonation` shared prop (banner + "sign in as" row action).
     *
     *   enabled       the feature flag (rule 1) — config only.
     *   can_start     rules 1-2 for the signed-in user (CanImpersonateQuery::
     *                 canStart()); target rules are re-checked on start.
     *   active        the session is impersonating. Independent of `enabled`:
     *                 switching the feature off mid-session must not hide the
     *                 way back.
     *   impersonator  ['id', 'name'] of the operator, or null.
     *   started_at    ISO-8601, or null.
     *
     * No query for a guest. Signed in and not impersonating: at most the
     * actor's roles (already loaded for the `auth` share) and only when the
     * feature is enabled. Impersonating: one lookup of the impersonator.
     *
     * @return array{enabled: bool, can_start: bool, active: bool, impersonator: array{id: mixed, name: string}|null, started_at: string|null}
     */
    private function impersonationProp(): array
    {
        $request = request();
        $user = $request->user();

        $active = $user instanceof User && $request->hasSession() && ImpersonationSession::isActive();

        $impersonator = null;

        if ($active) {
            $impersonatorId = ImpersonationSession::impersonatorId();
            $model = $impersonatorId === null ? null : User::query()->find($impersonatorId);

            if ($model instanceof User) {
                $impersonator = [
                    'id' => $model->getKey(),
                    // App\Models\User is consumer-owned; `??` keeps a model
                    // without the accessor from throwing under strict mode.
                    'name' => (string) ($model->full_name ?? ''),
                ];
            }
        }

        return [
            'enabled' => CanImpersonateQuery::enabled(),
            'can_start' => $user instanceof User && $this->app->make(CanImpersonateQuery::class)->canStart($user),
            'active' => $active,
            'impersonator' => $impersonator,
            'started_at' => $active ? ImpersonationSession::startedAt()?->toIso8601String() : null,
        ];
    }

    /**
     * Configure Eloquent strict mode.
     *
     * Strict mode is an opinionated global mutation (lazy-loading, accessing a
     * missing attribute and silently discarding a non-fillable assignment all
     * throw). It is deliberately enabled outside production only, so consumer
     * production traffic never 500s on a strictness violation. Apps that want
     * to opt out entirely — e.g. while integrating a legacy schema — can set
     * `starter-kit.strict_models` to false; the default (true) preserves the
     * kit's historical behaviour.
     */
    private function configureModels(): void
    {
        if (! config('starter-kit.strict_models', true)) {
            return;
        }

        Model::shouldBeStrict(! $this->app->isProduction());
    }

    private function configureDataEncryption(): void
    {
        DataEncryptionRegistrar::configureFortify();
    }

    /**
     * Configure authorization gates.
     */
    private function configureGates(): void
    {
        if (! class_exists('App\Enums\RoleEnum') || ! class_exists('App\Models\User')) {
            return;
        }

        $systemAdminRole = RoleEnum::SystemAdmin;

        // Untyped on purpose: a typed `User $user` throws a TypeError for any other
        // Authenticatable (a second guard's model) instead of simply abstaining.
        Gate::before(function ($user) use ($systemAdminRole): ?bool {
            return $user instanceof User && $user->hasRole($systemAdminRole) ? true : null;
        });

        Gate::define('viewPulse', function ($user) use ($systemAdminRole): bool {
            return $user instanceof User && $user->hasRole($systemAdminRole);
        });
    }

    /**
     * FileManager domain share gate'lerini register eder.
     *
     * K4 (security): Gate::policy(Media::class, MediaPolicy::class) kaldırıldı.
     * Policy-based kayıt tüm Media abilities'i (view, delete, update, ...) zorunlu
     * yapar ve MediaPolicy sadece share/revokeShare tanımladığından diğer abilities
     * için false dönüyor — consumer uygulamalarda sessiz erişim regression'ı yaratır.
     *
     * Yerine flat gate tanımları kullanılır. MediaPolicy class'ı internal kullanım için
     * hâlâ mevcuttur; ancak artık Gate'e register edilmez. Flat gate'ler yalnızca
     * kendi ability adlarını etkiler, başka Media abilities'e dokunmaz.
     *
     * Gate::before ile admin kullanıcılar zaten tüm gate'leri atlatır;
     * bu tanımlar non-admin kullanıcılar için ownership'i zorlar.
     */
    private function configurePolicies(): void
    {
        if (! config('file-manager.share.enabled', true)) {
            return;
        }

        $policy = new MediaPolicy;

        Gate::define('share-media', function ($user, Media $media) use ($policy): bool {
            // $user null → guest isteği; auth middleware bunu yakalamış olmalı
            // ama gate seviyesinde de güvenli bir şekilde reddediyoruz.
            if ($user === null) {
                return false;
            }

            return $policy->share($user, $media);
        });

        Gate::define('revoke-share-media', function ($user, Media $media) use ($policy): bool {
            if ($user === null) {
                return false;
            }

            return $policy->revokeShare($user, $media);
        });
    }

    /**
     * Apply the kit's third-party config defaults from vendor.
     *
     * These configs (media-library, activitylog, inertia) are no longer
     * published into the consumer app — the kit ships only the few overrides
     * it requires and applies them at runtime here. `mergeConfigFrom()` cannot
     * be used because the third-party providers already register the same keys
     * and shallow merge never overrides an existing key. Each override is
     * skipped when the consumer published their own copy of that config, so
     * publishing (the optional escape hatch) keeps full control.
     */
    private function applyVendorConfigDefaults(): void
    {
        $configPath = fn (string $file): string => function_exists('config_path')
            ? config_path($file)
            : $this->app->basePath('config/'.$file);

        // media-library: the FileManager Trash feature needs the kit's
        // soft-deletes Media model and the context-aware path generator.
        if (! file_exists($configPath('media-library.php'))) {
            config(['media-library.path_generator' => MediaPathGenerator::class]);

            if (class_exists('App\\Models\\Media')) {
                config(['media-library.media_model' => 'App\\Models\\Media']);
            }
        }

        // media-library: block active-content extensions at the media layer.
        // Uploads keep their client file name and are served as-is from the
        // public disk, so an .html/.svg/.js segment anywhere in the name is
        // stored XSS. Applied unconditionally — outside the "config not
        // published" guard above — so a consumer who published (or pinned an
        // older copy of) config/media-library.php is hardened too.
        $disallowedExtensions = config('media-library.disallowed_extensions');

        if (! is_array($disallowedExtensions)) {
            // property_exists() keeps this boot-safe on media-library builds
            // that predate the disallowed-extension guard; the literal list
            // mirrors Spatie's default so the kit's own per-segment check
            // (FileManagerRequest::hasDisallowedExtensionSegment) blocks the
            // same names on those builds.
            $disallowedExtensions = property_exists(FileAdder::class, 'defaultDisallowedExtensions')
                ? FileAdder::$defaultDisallowedExtensions
                : [
                    'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8',
                    'phtml', 'phtm', 'pht', 'phps', 'phar',
                    'shtml', 'shtm', 'stm',
                    'htaccess', 'htpasswd',
                    'cgi', 'pl', 'asp', 'aspx', 'jsp', 'jspx',
                ];
        }

        config(['media-library.disallowed_extensions' => array_values(array_unique([
            ...$disallowedExtensions,
            'html', 'htm', 'xhtml', 'xht', 'svg', 'svgz', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'hta',
        ]))]);

        // activitylog: include soft-deleted subjects in the subject relation.
        if (! file_exists($configPath('activitylog.php'))) {
            config(['activitylog.include_soft_deleted_subjects' => true]);
        }

        // inertia: SSR is opt-in (enable via INERTIA_SSR_ENABLED=true).
        // config:cache captures the effective URL and enabled flag on the uncached boot.
        if (! $this->app->configurationIsCached() && ! file_exists($configPath('inertia.php'))) {
            config(['inertia.ssr.enabled' => config('starter-kit.inertia_ssr.enabled', false)]);
            $port = config('starter-kit.inertia_ssr.port');
            if (filled($port)) {
                if (! preg_match('/^[1-9][0-9]{0,4}$/D', (string) $port) || (int) $port > 65535) {
                    // Do not silently send a page to the default port of another app.
                    config(['inertia.ssr.enabled' => false, 'inertia.ssr.invalid_port' => true]);
                } else {
                    config(['inertia.ssr.url' => 'http://127.0.0.1:'.$port]);
                }
            }
        }
    }

    private function configureRateLimiting(): void
    {
        AuthSecurityRegistrar::configureRateLimiting();
    }

    /**
     * Configure Scramble API documentation.
     *
     * Scramble's document wiring (transformers + envelope extension) and the
     * docs-access gate are only ever needed when the OpenAPI spec is actually
     * built: during console doc export, or on a request targeting api-dock's
     * panel/spec routes. Booting the document generator on every ordinary
     * web/API request is pure overhead, so this is skipped outside that
     * context. class_exists() also keeps installs that removed Scramble from
     * fataling here.
     */
    private function configureScramble(): void
    {
        if (! class_exists(Scramble::class) || ! $this->runningInScrambleContext()) {
            return;
        }

        self::applyScrambleDocumentWiring();

        // `can()` returns false for an unknown/unseeded ability, whereas
        // hasPermissionTo() throws PermissionDoesNotExist — a fresh install
        // without the seeded api-docs permission should simply deny (403), not
        // 500. The docs middleware relies on this gate for its authorization.
        //
        // The parameter is typed to Authorizable, not App\Models\User: Gate
        // hands the closure whatever the configured auth provider resolved, so
        // an app whose user model is not App\Models\User would otherwise get a
        // TypeError (500) here instead of the intended 403. `can()` is declared
        // on Authorizable, which every Laravel user model implements.
        Gate::define('viewApiDocs', function (Authorizable $user) {
            return $user->can('api-docs.read');
        });
    }

    /**
     * Hand the request's CSP nonce to the api-dock panel.
     *
     * api-dock 1.x prints its bundle inline, so with
     * `starter-kit.security.csp_nonce` on, the browser drops a script without
     * the nonce and the panel stays blank. Without a Vite nonce the value is
     * left alone: an app with its own CSP may have handed api-dock its nonce.
     */
    private function passCspNonceToApiDock(): void
    {
        $this->callAfterResolving('view', static function (ViewFactory $view): void {
            $view->composer('api-dock::docs', static function (): void {
                $nonce = Vite::cspNonce();

                // Absent on 0.0.x, which loads its bundle from public/ ('self').
                // @phpstan-ignore function.alreadyNarrowedType
                if ($nonce !== null && method_exists(ApiDockServiceProvider::class, 'cspNonce')) {
                    ApiDockServiceProvider::cspNonce($nonce);
                }
            });
        });
    }

    /**
     * Register Scramble's document wiring (bearer security transformer +
     * ApiResponse envelope extension) so an export produces the package's
     * full spec.
     *
     * Public and static because the boot-time context gate above cannot see
     * web-triggered exports: the admin API-route actions (`regenerate-docs`,
     * `postman-sync`, `apidog-sync`) run `Artisan::call('scramble:export')`
     * inside an ordinary web request, where runningInScrambleContext() was
     * false at boot. Those call sites invoke this right before exporting.
     *
     * Both halves reach api-dock's document unchanged, and no api-specific
     * re-registration is needed — verified against the installed sources:
     * api-dock does NOT register a private Scramble API. It documents
     * `config('api-dock.scramble_api')`, which defaults to
     * `Scramble::DEFAULT_API`, and `DocumentGenerator` generates from
     * `Scramble::getGeneratorConfig()` of exactly that name — the same
     * GeneratorConfig instance `Scramble::configure()` returns here, so the
     * bearer transformer below is appended to the collection it actually uses.
     * The envelope extension travels by config because
     * `ApiResponseExtension` is a TypeToSchemaExtension, and Scramble reads
     * `config('scramble.extensions')` for those inside its lazy
     * `TypeTransformer` binding (ScrambleServiceProvider), i.e. at generation
     * time rather than at its own boot — so provider boot order cannot lose it.
     * (Only OperationExtensions are collected eagerly in `bootingPackage()`;
     * this one is not an OperationExtension.)
     */
    public static function applyScrambleDocumentWiring(): void
    {
        if (! class_exists(Scramble::class)) {
            return;
        }

        if (! self::$scrambleTransformersRegistered) {
            self::$scrambleTransformersRegistered = true;

            Scramble::configure()
                ->withDocumentTransformers(function (OpenApi $openApi) {
                    $openApi->secure(
                        SecurityScheme::http('bearer')
                    );
                });
        }

        // Teach Scramble to document the ApiResponse envelope. The extension
        // runs from vendor now, so it is registered here rather than relying
        // on a published config/scramble.php in the consumer app. The merge is
        // idempotent (array_unique), so it deliberately re-runs on every call —
        // under Octane a request-scoped config sandbox would otherwise lose it
        // while the static transformer guard survived the worker.
        config(['scramble.extensions' => array_values(array_unique(array_merge(
            (array) config('scramble.extensions', []),
            [ApiResponseExtension::class],
        )))]);
    }

    /**
     * True when Scramble's document wiring is actually needed: console doc
     * export/generation, or a request to api-dock's routes.
     *
     * api-dock mounts everything it serves under one configurable prefix
     * (`config/api-dock.php` → `route_prefix`, default `api-dock`): the panel
     * at the prefix root and the generated document at `<prefix>/spec` (see
     * vendor/lvntr/api-dock/routes/api-dock.php). Matching the prefix and its
     * subpaths therefore covers every request that can reach
     * `Lvntr\ApiDock\Support\DocumentGenerator`. Scramble's own `docs/api*`
     * routes are no longer registered — see register().
     *
     * A blank prefix would mount api-dock at the application root, which this
     * gate deliberately does not follow (it would turn every request into a
     * documentation context); it falls back to the documented default instead.
     *
     * Under Pest/Testbench runningInConsole() is true, so doc-oriented tests
     * still exercise the wiring.
     */
    private function runningInScrambleContext(): bool
    {
        if ($this->app->runningInConsole()) {
            return true;
        }

        // An Octane worker boots once, for no request in particular, and then
        // serves the documentation routes as well.
        if (isset($_SERVER['LARAVEL_OCTANE'])) {
            return true;
        }

        if (! $this->app->bound('request')) {
            return false;
        }

        $request = $this->app['request'];

        if (! $request instanceof Request) {
            return false;
        }

        $prefix = trim((string) config('api-dock.route_prefix', 'api-dock'), '/');

        if ($prefix === '') {
            $prefix = 'api-dock';
        }

        return $request->is($prefix, $prefix.'/*');
    }

    /**
     * Register Artisan commands.
     * Domain commands run from vendor only — they are NOT published to the
     * consumer's app/Console/Commands. Stub copies were removed in v13.5.2;
     * the vendor command registration here is the single source.
     */
    private function registerCommands(): void
    {
        // DoctorCommand is registered unconditionally so that Artisan::call('sk:doctor')
        // works from web requests (e.g. SystemHealthController::run).
        $this->commands([Console\Commands\DoctorCommand::class]);

        if ($this->app->runningInConsole()) {
            $commands = [
                Console\Commands\InstallCommand::class,
                Console\Commands\UpdateCommand::class,
                Console\Commands\UpgradeCommand::class,
                Console\Commands\PublishCommand::class,
                Console\Commands\EjectCommand::class,
                Console\Commands\MakeDomainCommand::class,
                Console\Commands\RemoveDomainCommand::class,
                Console\Commands\EnvSyncCommand::class,
                Console\Commands\SeedPermissionsCommand::class,
                Console\Commands\RedactActivityLogSecretsCommand::class,

                // Data-encryption key lifecycle. Deliberately INSIDE the
                // runningInConsole() block, unlike DoctorCommand: encryption:key
                // rewrites .env and encryption:rekey rewrites every encrypted
                // row, so neither may become reachable through
                // Artisan::call() from a web request the way sk:doctor is.
                // encryption:health is read-only but stays with them — it
                // reports which key opens which row, which is reconnaissance
                // that has no business on an HTTP surface.
                Console\Commands\EncryptionKeyCommand::class,
                Console\Commands\EncryptionRekeyCommand::class,
                Console\Commands\EncryptionHealthCommand::class,

                // Storage provider migration: CLI driver of the runner and
                // the source purge (destructive) — console-only on purpose.
                Console\Commands\StorageMigrateCommand::class,
                Console\Commands\StoragePurgeSourceCommand::class,

                Console\Commands\PurgeDatatableExportsCommand::class,
                Console\Commands\PurgeWebhookDeliveriesCommand::class,
            ];

            // Register the vendor PurgeFileManagerTrashCommand only when the
            // consumer app does not define its own version. The signature
            // 'file-manager:purge-trash' must appear exactly once — duplicate
            // registration causes an Artisan conflict exception.
            if (! class_exists('App\\Console\\Commands\\PurgeFileManagerTrash')) {
                $commands[] = Console\Commands\PurgeFileManagerTrashCommand::class;
            }

            $this->commands($commands);
        }
    }

    /**
     * Personal data in Laravel's own log channels — see config `log_masking`.
     */
    private function registerLogMasking(): void
    {
        $this->app->extend(
            ContextLogProcessor::class,
            static fn (ContextLogProcessor $inner): MaskingLogProcessor => new MaskingLogProcessor($inner),
        );

        if (! PersonalDataMasker::enabled()) {
            return;
        }

        // A failed query is logged with its values inlined into the SQL text,
        // where no key is left to recognise them by.
        foreach (array_keys((array) config('database.connections')) as $connection) {
            config(["database.connections.{$connection}.mask_bindings_in_exception_messages" => true]);
        }
    }

    /**
     * Register translation/lang files.
     *
     * Two resolution paths for the SAME vendor `resources/lang` directory:
     *  - Namespaced: __('starter-kit::admin.menu.dashboard') via loadTranslationsFrom.
     *  - Namespace-less: __('sk-bulk.result') via registerNamespacelessKitTranslations()
     *    (called in register(); inserts the vendor lang dir into the loader's path
     *    list before app/lang so consumer overrides win).
     *
     * Users can override by publishing to lang/vendor/starter-kit/ (namespaced) or by
     * placing app/lang/{locale}/sk-*.php (namespace-less, app wins — see register()).
     */
    private function registerTranslations(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'starter-kit');
        $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang');
    }

    /**
     * Register publishable resources.
     *
     * Tag naming convention: every tag is prefixed with `starter-kit-` so
     * the package never collides with consumer-defined tags. Existing tags
     * (`starter-kit-config`, `starter-kit-lang`, `starter-kit-components`)
     * are kept verbatim because `InstallCommand` already references them;
     * Task 1 only adds new placeholder tags for resources that ship in
     * later tasks (views, migrations, stubs, file-manager subset). All
     * placeholder publishes are guarded by file_exists() / is_dir() so
     * `vendor:publish` does not error out before the source ships.
     */
    private function registerPublishables(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        // Config
        $this->publishes([
            __DIR__.'/../config/starter-kit.php' => config_path('starter-kit.php'),
        ], 'starter-kit-config');

        // Lang files (optional publish for customization)
        $this->publishes([
            __DIR__.'/../resources/lang' => $this->app->langPath('vendor/starter-kit'),
        ], 'starter-kit-lang');

        // Vue components (optional publish for customization)
        $this->publishes([
            __DIR__.'/../resources/js/components/Lvntr-Starter-Kit' => resource_path('js/components/Lvntr-Starter-Kit'),
        ], 'starter-kit-components');

        // Task 1 placeholders: registered conditionally so they become
        // active automatically once the source files land in later tasks.
        // No existing publish flow changes today.

        // Blade views (Task 2+ may ship a few server-rendered views)
        $viewsPath = __DIR__.'/../resources/views';
        if (is_dir($viewsPath)) {
            $this->publishes([
                $viewsPath => resource_path('views/vendor/starter-kit'),
            ], 'starter-kit-views');
        }

        // Migrations (Task 8 will move package migrations here)
        $migrationsPath = __DIR__.'/../database/migrations';
        if (is_dir($migrationsPath)) {
            $this->publishes([
                $migrationsPath => database_path('migrations'),
            ], 'starter-kit-migrations');
        }

        // Stubs (Task 5+ may publish customizable scaffolding stubs)
        $stubsPath = __DIR__.'/../stubs';
        if (is_dir($stubsPath)) {
            $this->publishes([
                $stubsPath => base_path('stubs/starter-kit'),
            ], 'starter-kit-stubs');
        }

        // FileManager domain publishables (Task 6/7)
        $fileManagerConfig = __DIR__.'/../config/file-manager.php';
        if (file_exists($fileManagerConfig)) {
            $this->publishes([
                $fileManagerConfig => config_path('file-manager.php'),
            ], 'starter-kit-file-manager-config');
        }

        $fileManagerComponentsPath = __DIR__.'/../resources/js/components/Lvntr-Starter-Kit/FileManager';
        if (is_dir($fileManagerComponentsPath)) {
            $this->publishes([
                $fileManagerComponentsPath => resource_path('js/components/Lvntr-Starter-Kit/FileManager'),
            ], 'starter-kit-file-manager-components');
        }
    }

    /**
     * Register package migrations.
     *
     * Default behaviour: auto-load migrations from the package so consumer
     * apps inherit FileManager schema without a publish step. Existing apps
     * that already ran these files have their basenames recorded in the
     * `migrations` table — Laravel keys migration history by basename, so
     * the duplicate vendor copy is silently skipped on the next migrate run.
     * Filenames inside database/migrations/ are therefore immutable.
     */
    private function registerMigrations(): void
    {
        if ($this->app->runningInConsole() && config('starter-kit.run_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
    }

    /**
     * @return array<int, array{
     *     name: string,
     *     overrideStubs: array<int, string>,
     *     middleware: array<int, string>,
     *     loader: \Closure(): void
     * }>
     */
    protected function moduleRouteRegistry(): array
    {
        return ModuleRouteRegistrar::registry();
    }

    private function registerRoutes(): void
    {
        if (! $this->app->routesAreCached()) {
            ModuleRouteRegistrar::register($this->moduleRouteRegistry());
        }
    }

    /**
     * Register package views (Blade templates).
     */
    private function registerViews(): void
    {
        $viewPath = __DIR__.'/../resources/views';

        if (is_dir($viewPath)) {
            $this->loadViewsFrom($viewPath, 'starter-kit');
        }
    }

    /**
     * Get the package base path.
     */
    public static function basePath(string $path = ''): string
    {
        return dirname(__DIR__).($path ? DIRECTORY_SEPARATOR.$path : '');
    }

    /**
     * Get the stubs path.
     */
    public static function stubsPath(string $path = ''): string
    {
        return static::basePath('stubs').($path ? DIRECTORY_SEPARATOR.$path : '');
    }
}
