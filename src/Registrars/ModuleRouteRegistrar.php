<?php

namespace Lvntr\StarterKit\Registrars;

use App\Http\Middleware\EnsurePasswordNotExpired;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Lvntr\StarterKit\Facades\FileManager as FileManagerFacade;

/** @internal */
final class ModuleRouteRegistrar
{
    /**
     * Register cache-safe route-model binders for the FileManager `{media}`
     * and `{folder}` route parameters.
     *
     * SECURITY — trashed media access guard: `{media}` is bound to the
     * CONFIGURED media model (`media-library.media_model`) instead of relying
     * on implicit binding against Spatie's base Media class. The consumer's
     * Media model uses SoftDeletes, so its global scope drops trashed rows
     * from every `{media}` binding site (share show, download, rename, copy,
     * delete) with a 404 — trash means "not accessible" until restore, even
     * for otherwise-valid signed share URLs. On bare installs where the
     * config points at the base (non-SoftDeletes) model the binder is a
     * behavioral no-op: same resolution as implicit binding today.
     *
     * Registered here in boot() — NOT in src/routes/file-manager.php —
     * because `Route::model()` binders are not part of the route cache: under
     * `route:cache` the route files are never loaded, so a binder registered
     * only there silently disappears exactly where it matters most
     * (production). Must run AFTER applyVendorConfigDefaults() so the
     * vendor-supplied `media-library.media_model` default is visible.
     *
     * Note: binders are router-global — any consumer route using a `{media}`
     * or `{folder}` parameter resolves through the same configured models
     * (documented kit-wide semantics).
     */
    public static function registerRouteModelBindings(): void
    {
        $mediaModel = config('media-library.media_model');

        if (is_string($mediaModel) && $mediaModel !== '' && is_subclass_of($mediaModel, Model::class)) {
            Route::model('media', $mediaModel);
        }

        $folderModel = config('file-manager.models.folder');

        if (is_string($folderModel) && $folderModel !== '' && is_subclass_of($folderModel, Model::class)) {
            Route::model('folder', $folderModel);
        }
    }

    /**
     * The vendor-mountable module route registry.
     *
     * Each descriptor declares a self-contained route module the package can
     * auto-mount on a fresh install — and that the consumer can override by
     * shipping their own route stub.
     *
     * Descriptor shape:
     *   - name:          Human-readable module key (diagnostics / errors only).
     *   - overrideStubs: Consumer route-file paths (absolute, base_path()).
     *                    If ANY of them exists, the package steps aside — the
     *                    consumer's route orchestrator (routes/web.php /
     *                    routes/api.php) loads it instead, so the package must
     *                    not auto-mount or it would double-register names.
     *   - middleware:    The outer middleware tier the group mounts under.
     *                    This is the SINGLE source of truth for the module's
     *                    auth/permission stack on the auto-mount path.
     *   - loader:        Closure that mounts the vendor route group. Held in
     *                    code (not config) so it survives `config:cache` —
     *                    closures are not serializable, which is exactly why
     *                    the registry lives here and not in config/.
     *
     * Adding a module (Faz 3/6 recipe): append one descriptor here with its
     * own override stubs, middleware tier and a `loader` closure that requires
     * the vendor route file (mirroring FileManager::routes()). register()
     * picks it up generically — no further wiring needed.
     *
     * @return array<int, array{
     *     name: string,
     *     overrideStubs: array<int, string>,
     *     middleware: array<int, string>,
     *     loader: \Closure(): void
     * }>
     */
    public static function registry(): array
    {
        // Same tier as the consumer's panel group (stubs/routes/web.php): an
        // expired password locks these modules too, or its holder could still
        // start an impersonation and leave the lock behind. The middleware is
        // consumer-owned, so an app without it keeps the plain tier.
        // `verified` redirects to a route that exists only while the feature is on.
        $panelMiddleware = ['web', 'auth'];

        if (Features::enabled(Features::emailVerification())) {
            $panelMiddleware[] = 'verified';
        }

        if (class_exists(EnsurePasswordNotExpired::class)) {
            $panelMiddleware[] = EnsurePasswordNotExpired::class;
        }

        return [
            [
                'name' => 'file-manager',
                'overrideStubs' => [
                    base_path('routes/web/file-manager-route.php'),
                    base_path('routes/api/file-manager-route.php'),
                ],
                // K1 (security): The public share/show endpoint strips
                // auth+verified via withoutMiddleware() inside the route file
                // itself, so anonymous signed-URL access works even though the
                // group mounts under auth+verified here. No special handling
                // needed at this tier — the route file is self-contained.
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    FileManagerFacade::routes();
                },
            ],
            [
                'name' => 'sk-developer',
                'overrideStubs' => [base_path('routes/web/sk-developer-route.php')],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/sk-developer.php';
                },
            ],
            [
                'name' => 'sk-components',
                // Vendor-resident developer showcase (never published). The
                // override stub does not ship by default; a consumer can create
                // it to take over (or disable) the mount.
                'overrideStubs' => [
                    base_path('routes/web/sk-components-route.php'),
                ],
                // role:system_admin is applied inside the route file itself —
                // this tier only guarantees an authenticated, verified session.
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/sk-components.php';
                },
            ],
            [
                'name' => 'notifications',
                // Topbar notification center. Per-user resource: the
                // controller scopes every query to the signed-in user, so this
                // tier only needs an authenticated, verified session — no
                // check.permission (see PACKAGE_UNRESTRICTED_ROUTES for the
                // override-stub case).
                'overrideStubs' => [
                    base_path('routes/web/notification-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/notifications.php';
                },
            ],
            [
                'name' => 'impersonation',
                // "Sign in as user". Authorization lives in
                // StartImpersonationAction (CanImpersonateQuery), and `leave`
                // must be reachable by the impersonated user, so this tier
                // carries no check.permission (see PACKAGE_UNRESTRICTED_ROUTES
                // for the override-stub case). The route file drops
                // `verified` from `leave` only.
                'overrideStubs' => [
                    base_path('routes/web/impersonation-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/impersonation.php';
                },
            ],
            [
                'name' => 'storage-migration',
                // Settings > Storage provider migration. Unlike the per-user
                // modules above this is an admin surface: the route file puts
                // an explicit check.permission:settings.update on every route
                // (status included) and throttles start/verify.
                'overrideStubs' => [
                    base_path('routes/web/storage-migration-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/storage-migration.php';
                },
            ],
            [
                'name' => 'definitions',
                // Settings > Definitions. The route file puts an explicit
                // check.permission:settings.read|update on every route.
                'overrideStubs' => [
                    base_path('routes/web/definition-management-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/definitions.php';
                },
            ],
            [
                'name' => 'webhooks',
                // Settings > Webhooks. The route file puts role:system_admin on
                // every route.
                'overrideStubs' => [
                    base_path('routes/web/webhook-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/webhooks.php';
                },
            ],
            [
                'name' => 'failed-jobs',
                // Settings > Failed jobs. The route file puts role:system_admin
                // on every route.
                'overrideStubs' => [
                    base_path('routes/web/failed-job-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/failed-jobs.php';
                },
            ],
            [
                'name' => 'backups',
                // Settings > Backups. The route file puts role:system_admin on
                // every route and password.confirm on download and delete.
                'overrideStubs' => [
                    base_path('routes/web/backup-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/backups.php';
                },
            ],
            [
                'name' => 'maintenance',
                // Settings > Maintenance Mode. The route file puts
                // role:system_admin on every route and password.confirm on
                // enable.
                'overrideStubs' => [
                    base_path('routes/web/maintenance-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/maintenance.php';
                },
            ],
            [
                'name' => 'social-login',
                // Sign-in, linking and Settings > Security > Social login. The
                // route file drops the auth layers from the two guest routes and
                // puts check.permission:settings.update on the settings write.
                'overrideStubs' => [
                    base_path('routes/web/social-login-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/social-login.php';
                },
            ],
            [
                'name' => 'system-banner',
                // Settings > Announcement. The route file puts
                // check.permission:settings.update on the write.
                'overrideStubs' => [
                    base_path('routes/web/system-banner-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/system-banner.php';
                },
            ],
            [
                'name' => 'global-search',
                // Cmd+K record search. Each provider checks its own permission
                // inside GlobalSearchRegistry, so the route itself carries none
                // (see PACKAGE_UNRESTRICTED_ROUTES for the override-stub case).
                'overrideStubs' => [
                    base_path('routes/web/global-search-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/global-search.php';
                },
            ],
            [
                'name' => 'datatable-exports',
                // Queued CSV exports. The controller checks the permission each
                // export was registered with, so the route itself carries none.
                'overrideStubs' => [
                    base_path('routes/web/datatable-export-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/datatable-exports.php';
                },
            ],
            [
                'name' => 'datatable-imports',
                // CSV imports. The controller checks the permission each import
                // was registered with, so the route itself carries none.
                'overrideStubs' => [
                    base_path('routes/web/datatable-import-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/datatable-imports.php';
                },
            ],
            [
                'name' => 'datatable-views',
                // Saved table views. The controller checks the permission each
                // table was registered with, so the route itself carries none.
                'overrideStubs' => [
                    base_path('routes/web/datatable-view-route.php'),
                ],
                'middleware' => $panelMiddleware,
                'loader' => static function (): void {
                    require dirname(__DIR__).'/routes/datatable-views.php';
                },
            ],
        ];
    }

    /**
     * Register vendor module routes from the registry.
     *
     * Override mechanism: when the consumer app already ships a module's
     * override stub (e.g. `routes/web/file-manager-route.php`) the orchestrator
     * in `routes/web.php` / `routes/api.php` loads it directly. In that case
     * the package MUST NOT auto-mount that module — doing so would register the
     * same route names twice and clash with the consumer's customized
     * controller.
     *
     * On a fresh install where no override stub exists, the package mounts the
     * module itself under its declared middleware tier — matching the
     * previously published stub's behaviour 1:1.
     *
     * Route-cache guard: under `route:cache` the compiled route file already
     * contains every mounted route, and boot() runs on top of that loaded
     * collection. Re-running the registry here would register each module's
     * route names a SECOND time (duplicate registration) and needlessly hit the
     * filesystem for the override-stub `file_exists()` probes on every request.
     * When routes are cached we therefore skip the whole registry. Model
     * binders (registerRouteModelBindings()) are deliberately NOT guarded —
     * `Route::model()` binders are never part of the route cache, so they must
     * be re-registered on every boot, cached or not.
     *
     * @param  array<int, array{name: string, overrideStubs: array<int, string>, middleware: array<int, string>, loader: \Closure(): void}>  $modules
     */
    public static function register(array $modules): void
    {
        foreach ($modules as $module) {
            // Consumer override: if any override stub is present, the consumer
            // owns the mount (via the stub one-liner that calls the module
            // loader, or a fully customized route file). The orchestrator in
            // routes/web.php picks it up automatically — skip this module.
            $overridden = false;

            foreach ($module['overrideStubs'] as $overrideStub) {
                if (file_exists($overrideStub)) {
                    $overridden = true;

                    break;
                }
            }

            if ($overridden) {
                continue;
            }

            // Fresh install fallback: mount under the module's declared
            // middleware tier so the feature works out of the box without
            // requiring a stub route file in the consumer app.
            Route::middleware($module['middleware'])->group($module['loader']);
        }
    }
}
