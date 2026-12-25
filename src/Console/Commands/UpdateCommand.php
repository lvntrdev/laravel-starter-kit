<?php

namespace Lvntr\StarterKit\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Lvntr\StarterKit\Console\Commands\Concerns\ChecksStepResults;
use Lvntr\StarterKit\Console\Commands\Concerns\ComparesPublishedStubs;
use Lvntr\StarterKit\Console\Commands\Concerns\MirrorsAiSkills;
use Lvntr\StarterKit\Console\Commands\Concerns\RefusesPackageSourceTree;
use Lvntr\StarterKit\Console\Commands\Concerns\Update\MigratesApplicationFiles;
use Lvntr\StarterKit\Console\Commands\Concerns\Update\RemovesRetiredFiles;
use Lvntr\StarterKit\Console\Commands\Concerns\Update\ReportsUpdate;
use Lvntr\StarterKit\Console\Commands\Concerns\Update\TracksStubHashes;
use Lvntr\StarterKit\Console\Commands\Concerns\Update\UpdatesPublishedFiles;
use Lvntr\StarterKit\Console\Commands\Concerns\WritesFilesAtomically;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Support\KitDependencies;
use Lvntr\StarterKit\Support\KitVersion;
use Symfony\Component\Process\Process;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\spin;

class UpdateCommand extends Command
{
    use ChecksStepResults;
    use ComparesPublishedStubs;
    use MigratesApplicationFiles;
    use MirrorsAiSkills;
    use RefusesPackageSourceTree;
    use RemovesRetiredFiles;
    use ReportsUpdate;
    use TracksStubHashes;
    use UpdatesPublishedFiles;
    use WritesFilesAtomically;

    protected $signature = 'sk:update
        {--force : Overwrite all files including user-modified ones}
        {--dry-run : Show what would be updated without making changes}
        {--without-ai-skill : Skip regenerating the .codex/skills AI-skill mirror}
        {--report= : Also write the run summary as JSON to this path (pairs with --dry-run)}';

    protected $description = 'Update Starter Kit files while preserving user modifications';

    private Filesystem $files;

    /**
     * Files/directories the package owns and refreshes on every update.
     *
     * "The user should not modify" was the design intent, never an enforced
     * one — and `app/Enums/PermissionEnum.php` actively invites the opposite:
     * it is a backed enum with public `for()` / `allFor()` helpers, so adding a
     * project ability (`case Approve = 'approve';`) is the obvious thing to do.
     * See `updateSafePaths()` for what happens to such an edit now, and why the
     * copy is no longer unconditional.
     *
     * v13.5.0+: runtime files (Domain/Shared, Traits, Helpers, ApiResponse,
     * Middleware/SecurityHeaders, Exceptions) are now vendor-resident and are
     * NOT copied to the application. Only app-owned scaffold files remain here.
     *
     * @var list<string>
     */
    private const SAFE_UPDATE_PATHS = [
        // PermissionEnum is generated per-project but kept in sync with package constants
        'app/Enums/PermissionEnum.php',
    ];

    /**
     * Paths that were previously published to the application but are now
     * vendor-resident (v13.5.0+). These are NOT copied during update.
     * Displayed as an informational notice if still present in the application.
     *
     * @var list<string>
     */
    private const VENDOR_RESIDENT_PATHS = [
        'app/Domain/FileManager/',
        'app/Domain/Shared/',
        'app/Domain/ActivityLog/',
        'app/Domain/Logs/',
        'app/Domain/Session/',
        'app/Domain/Media/',
        // v13.6.0: ApiClient + ApiRoute runtime moved to vendor. Only the
        // pure-runtime Domain/ subtrees are vendor-resident; the HTTP layer
        // (controllers/requests/resources/policies) and Postman/Apidog console
        // commands stay app-owned. Existing app copies of these Domain/ dirs are
        // reported here only — never force-deleted (they may be customized, and
        // any app copy keeps WINNING via the alias-skip override invariant).
        'app/Domain/ApiClient/',
        'app/Domain/ApiRoute/',
        // v13.6.0: Setting runtime moved to vendor — SettingService
        // (encryption/cache core), Actions, settings DTOs and SettingsDefaultsQuery.
        // Only the pure-runtime Domain/Setting/ subtree is vendor-resident; the
        // Setting MODEL (app/Models/Setting.php, static facade), SettingPolicy,
        // config/settings.php and the _03_SettingSeeder stay app-owned. Existing app
        // copies of Domain/Setting/ are reported here only — never force-deleted (they
        // may be customized, and any app copy keeps WINNING via the alias-skip override
        // invariant).
        // v13.6.0: SettingsController + Settings FormRequests ALSO moved to vendor
        // (Lvntr\StarterKit\Http\...); they are migrated via VENDOR_MIGRATED_PATHS
        // (hash-guarded removal), not reported here.
        'app/Domain/Setting/',
        // v13.6.0: User + Role runtime moved to vendor — Actions, DTOs, Events,
        // Listeners and Queries (incl. rank-hierarchy queries and the audit
        // event/listener pairs). Only these pure-runtime subtrees are vendor-resident;
        // the User/Role MODELS (Spatie HasRoles + Fortify / extends Spatie Role),
        // Store/UpdateRoleRequest privilege-boundary, controllers, resources, policies,
        // Actions/Fortify/CreateNewUser, the permission-resources.php matrix and RoleEnum
        // all stay app-owned. Domain/{User,Role}/BulkActions/ ALSO stays app-owned (the
        // BulkDelete*Action classes extend the app-owned App\Http\BulkActions\
        // BulkDeleteAction override base) — hence the per-subdirectory listing below
        // instead of a blanket app/Domain/{User,Role}/ prefix. Existing app copies of
        // the listed dirs are reported here only — never force-deleted (they may be
        // customized, and any app copy keeps WINNING via the alias-skip override
        // invariant). The audit event→listener bindings moved to the vendor
        // StarterKitServiceProvider::registerEventListeners().
        'app/Domain/User/Actions/',
        'app/Domain/User/DTOs/',
        'app/Domain/User/Events/',
        'app/Domain/User/Listeners/',
        'app/Domain/User/Queries/',
        'app/Domain/Role/Actions/',
        'app/Domain/Role/DTOs/',
        'app/Domain/Role/Events/',
        'app/Domain/Role/Listeners/',
        'app/Domain/Role/Queries/',
        'app/Traits/HasActivityLogging.php',
        'app/Traits/HasMediaCollections.php',
        'app/Helpers/sk-helpers.php',
        'app/Http/Middleware/CheckResourcePermission.php',
        'app/Http/Middleware/SecurityHeaders.php',
        'app/Http/Middleware/AssignTraceId.php',
        'app/Http/Middleware/SetLocale.php',
        'app/Http/Middleware/ValidateTurnstile.php',
        'app/Exceptions/ApiException.php',
        'app/Exceptions/ApiExceptionHandler.php',
        'app/Http/Controllers/FileManagerController.php',
        'app/Http/Requests/FileManager/',
        'app/Console/Commands/PurgeFileManagerTrash.php',
        'app/Support/HtmlSanitizer.php',
        'app/Support/TranslatableQueryHelpers.php',
        'app/Support/MediaPathGenerator.php',
        'app/Support/HasTranslatableRules.php',
        'app/Support/Scramble/ApiResponseExtension.php',
        // v13.6.x: the developer component showcase moved into the package
        // (src/Http/Controllers/ComponentShowcaseController.php +
        // src/routes/sk-components.php + resources/js/pages/SkComponents/,
        // auto-mounted at /sk-components). Old published copies keep working —
        // their /components/* route names never clash with the vendor mount —
        // and are reported here only (they may be customized).
        'app/Http/Controllers/Admin/ComponentShowcaseController.php',
        'routes/web/components-route.php',
        'resources/js/pages/Admin/Components/',
        // These third-party configs are no longer published — the kit applies
        // its required overrides from vendor at runtime (StarterKitServiceProvider
        // ::applyVendorConfigDefaults). Publishing them again is optional.
        'config/media-library.php',
        'config/activitylog.php',
        'config/inertia.php',
        // v13.6.0: the kit's `sk-*` UI translations are now vendor-resident
        // (vendor/lvntr/laravel-starter-kit/resources/lang/{en,tr}/sk-*.php) and the
        // install bulk-copy was removed. The vendor copies resolve namespace-less at
        // runtime (StarterKitServiceProvider::registerNamespacelessKitTranslations)
        // and feed the frontend via a pre-compiled JSON merged app-wins in app.ts.
        // Existing consumers may still have app/lang copies (possibly customized
        // translations) — these are NOT force-deleted. They are reported here only;
        // any app copy keeps WINNING over the vendor copy (override invariant), and
        // new vendor keys still flow in for keys the app copy does not define.
        // `lang/{en,tr}/validation.php` is intentionally NOT listed: it stays a
        // consumer-owned framework-default override stub.
        'lang/en/sk-activity-log.php',
        'lang/en/sk-api-clients.php',
        'lang/en/sk-api-route.php',
        'lang/en/sk-api-tokens.php',
        'lang/en/sk-auth.php',
        'lang/en/sk-avatar.php',
        'lang/en/sk-bulk.php',
        'lang/en/sk-button.php',
        'lang/en/sk-common.php',
        'lang/en/sk-datatable.php',
        'lang/en/sk-editor.php',
        'lang/en/sk-file-manager.php',
        'lang/en/sk-file.php',
        'lang/en/sk-layout.php',
        'lang/en/sk-log.php',
        'lang/en/sk-menu.php',
        'lang/en/sk-message.php',
        'lang/en/sk-profile.php',
        'lang/en/sk-role.php',
        'lang/en/sk-setting.php',
        'lang/en/sk-system-health.php',
        'lang/en/sk-user.php',
        'lang/tr/sk-activity-log.php',
        'lang/tr/sk-api-clients.php',
        'lang/tr/sk-api-route.php',
        'lang/tr/sk-api-tokens.php',
        'lang/tr/sk-auth.php',
        'lang/tr/sk-avatar.php',
        'lang/tr/sk-bulk.php',
        'lang/tr/sk-button.php',
        'lang/tr/sk-common.php',
        'lang/tr/sk-datatable.php',
        'lang/tr/sk-editor.php',
        'lang/tr/sk-file-manager.php',
        'lang/tr/sk-file.php',
        'lang/tr/sk-layout.php',
        'lang/tr/sk-log.php',
        'lang/tr/sk-menu.php',
        'lang/tr/sk-message.php',
        'lang/tr/sk-profile.php',
        'lang/tr/sk-role.php',
        'lang/tr/sk-setting.php',
        'lang/tr/sk-system-health.php',
        'lang/tr/sk-user.php',
    ];

    /**
     * Files that are NEVER updated — only installed once.
     * These are user-customizable config/template files.
     *
     * @var list<string>
     */
    private const NEVER_UPDATE_PATHS = [
        'config/permission-resources.php',
        // v13.6.0: the sensitive-keys whitelist. Setting runtime (SettingService)
        // is now vendor-resident and reads config('settings.sensitive_keys') at runtime,
        // but the whitelist itself is consumer-owned — consumers add their own sensitive
        // keys (and other settings) here. Never overwrite it on update, or a consumer's
        // added sensitive key would be lost and that value would be stored plaintext.
        'config/settings.php',
        // Never copied wholesale: mergePackageJson() merges it key by key so the
        // consumer's own dependencies and scripts survive every update.
        'package.json',
        'node_modules/',
        // The installer edits both after publishing them (provider registration,
        // sk:eject's Event::listen bindings), so they never match the stub and a
        // copy — even with --force — would drop those lines: the ejected User/Role
        // audit events would lose their listeners. Install-owned from then on.
        // ponytail: a future stub change to either file must ship as a targeted
        // injection, not a stub edit.
        'app/Providers/DomainServiceProvider.php',
        'bootstrap/providers.php',
    ];

    /**
     * Files/directories removed from the package that should be cleaned up.
     * These are deleted during update if they exist in the application.
     *
     * @var list<string>
     */
    private const DEPRECATED_PATHS = [
        'app/Enums/EnumRegistry.php',
        'app/Enums/Contracts/HasDefinition.php',
        'app/Enums/Attributes/InertiaShared.php',
        'app/Enums/Contracts/',
        'app/Enums/Attributes/',
        'app/Enums/IdentityType.php',
        'app/Enums/YesNo.php',
        'app/Traits/HasEnumAccessors.php',
        'resources/js/composables/useEnum.ts',
        'app/Console/Commands/EnvSyncCommand.php',
        'app/Console/Commands/MakeDomainCommand.php',
        'app/Console/Commands/RemoveDomainCommand.php',
        // app/Http/Responses/ApiResponse.php is intentionally NOT tracked: it is
        // no longer shipped as a stub. App\Http\Responses\ApiResponse is provided
        // as an unconditional vendor alias by StarterKitServiceProvider (it has no
        // valid consumer override — a subclass breaks query return-type covariance).
        'resources/js/pages/Admin/Settings/components/AuthTab.vue',
        'resources/js/pages/Admin/Settings/components/TurnstileTab.vue',
        'resources/js/components/Auth/TurnstileWidget.vue',
        // v13.6.0: kit-specific migrations moved from stubs into the package
        // (vendor-resident database/migrations/, auto-loaded via loadMigrationsFrom
        // + config('starter-kit.run_migrations')). Old app copies are force-deleted
        // here; this is safe because each basename is already recorded in the
        // consumer's `migrations` table, and Laravel keys history by basename — the
        // single vendor copy is "already run" and never re-executes. Removing the
        // app copy also eliminates the vendor↔app basename duplicate, so the silent
        // keyBy(basename) dedupe becomes deterministic (one source of truth).
        'database/migrations/2026_03_08_205445_create_media_table.php',
        'database/migrations/2026_03_11_071628_create_activity_log_table.php',
        'database/migrations/2026_03_12_001950_create_definitions_table.php',
        'database/migrations/2026_03_14_080933_create_settings_table.php',
        'database/migrations/2026_04_13_100200_add_folder_id_to_media_table.php',
        'database/migrations/2026_05_02_094121_add_soft_deletes_to_media_table.php',
    ];

    /**
     * Stale import specifiers from components that moved out of stubs into the
     *
     * @lvntr/components vendor library. sk:update force-deletes the old local copy
     * (see DEPRECATED_PATHS), but consumer page files the user customized are NOT
     * refreshed by the hash-tracked updater — they keep importing the deleted local
     * path and the Vite build dies with an ENOENT load-fallback error. This map
     * rewrites those stale specifiers to the vendor path so update is self-healing.
     *
     * v13.5.12+: TurnstileWidget moved to @lvntr/components/ui/TurnstileWidget.vue;
     * the Auth pages (Login/Register/ForgotPassword) are user-owned, so their stale
     * `@/components/Auth/TurnstileWidget.vue` import survives the move and breaks.
     *
     * @var array<string, string>
     */
    private const STALE_IMPORT_REWRITES = [
        '@/components/Auth/TurnstileWidget.vue' => '@lvntr/components/ui/TurnstileWidget.vue',
    ];

    /**
     * Deprecated files that were previously copied into the app but may have been
     * edited by the user, so they are NOT force-deleted like DEPRECATED_PATHS.
     *
     * v13.5.14+: the theme build tooling (sk-theme-build.mjs / vite-plugin-sk-theme.mjs)
     * moved from `stubs/scripts/` into the package itself (resources/js/theme/, vendor-
     * resident). Old consumer copies under `scripts/` are obsolete and removed here —
     * but only when the on-disk content matches a known shipped version. If the user
     * customized the script, the copy is left in place with a warning so their edits
     * are never silently destroyed.
     *
     * Map of relative path => list of known-stock md5 hashes (every version the kit
     * ever shipped). A copy matching any of these is provably unmodified and safe to
     * delete; anything else is treated as user-customized.
     *
     * @var array<string, list<string>>
     */
    private const DEPRECATED_MODIFIABLE_PATHS = [
        'scripts/sk-theme-build.mjs' => [
            '933a01f1ff82cbf8a29b6e7f792f64da',
            'd1fc9be90d365a4bafef4fc8e468ae4b',
        ],
        'scripts/vite-plugin-sk-theme.mjs' => [
            'f4ffbd6afadbd8be82c776ccded8bed2',
            'fdcee61d27adf60cf7e3bc23df7d876d',
        ],
    ];

    /**
     * v13.6.0 — behavior-module HTTP + UI layers (Files, Logs, ActivityLogs,
     * ApiRoutes, Settings) moved vendor-first. Their controllers + FormRequests
     * now live in Lvntr\StarterKit\Http\... and their Vue pages under the package
     * resources/js/pages/Admin/... (resolved via app.ts app-first / vendor-fallback);
     * sk:install no longer copies them. Existing consumers may still hold the old
     * published copies, so these are migrated under a hash-guard: a copy whose
     * on-disk content matches the hash recorded for it at install/update time is
     * provably unmodified and removed (the vendor copy then takes over — the
     * controller/request via the file_exists-guarded alias in
     * StarterKitServiceProvider::backwardCompatAliasPlan(), the Vue page via the
     * app.ts vendor fallback). A copy with no record, or one that differs from its
     * record, is treated as user-customized.
     *
     * Removal is decided per MODULE GROUP, not per file (see
     * VENDOR_MIGRATED_MODULES — the source of truth for the migration logic). This
     * flat list is the union of every path the grouped manifest covers, kept as a
     * stable single-array surface for callers/tests that just need "every covered
     * path". A sync test guards the two against drift.
     *
     * Unlike DEPRECATED_MODIFIABLE_PATHS (single files with fixed stock-hash lists),
     * these are whole directory trees with per-version, per-consumer-variable
     * content, so the registry-recorded hash is the ONLY safe unmodified signal —
     * there is no stock-hash list to compare against. Directory entries (trailing
     * "/") are walked recursively; bare files are matched directly.
     *
     * @var list<string>
     */
    private const VENDOR_MIGRATED_PATHS = [
        // Vue pages (Task 1 — moved to package resources/js/pages/Admin/...).
        'resources/js/pages/Admin/Files/',
        'resources/js/pages/Admin/Logs/',
        'resources/js/pages/Admin/ActivityLogs/',
        'resources/js/pages/Admin/ApiRoutes/',
        'resources/js/pages/Admin/Settings/',
        // Controllers + FormRequests (Task 2 — moved to src/Http/...).
        'app/Http/Controllers/Admin/LogController.php',
        'app/Http/Controllers/Admin/ActivityLogController.php',
        'app/Http/Controllers/Admin/ApiRouteController.php',
        'app/Http/Controllers/Admin/SettingsController.php',
        'app/Http/Requests/Admin/Log/',
        'app/Http/Requests/Admin/Settings/',
        // v13.6.0 Faz 2 — Settings-tab handlers + Definitions/MediaUpload + the
        // full ContentLanguage stack (controller/request/resource/domain). The Vue
        // layer for these tabs already shipped vendor-first in Faz 1 (under
        // resources/js/pages/Admin/Settings/), so this wave is php-only. The
        // App\Models\* classes are intentionally NOT listed — the models stay
        // app-owned (see backwardCompatAliasPlan invariant).
        'app/Http/Controllers/Admin/ApiClientController.php',
        'app/Http/Controllers/Admin/ApiTokenController.php',
        'app/Http/Controllers/Admin/SystemHealthController.php',
        'app/Http/Controllers/Admin/ContentLanguageController.php',
        'app/Http/Controllers/Api/DefinitionController.php',
        'app/Http/Controllers/Api/MediaUploadController.php',
        'app/Http/Controllers/Service/DefinitionServiceController.php',
        'app/Http/Requests/Admin/ApiClient/',
        'app/Http/Requests/Admin/ApiToken/',
        'app/Http/Requests/Admin/ContentLanguage/',
        'app/Http/Resources/Admin/ApiClient/',
        'app/Http/Resources/Admin/ApiToken/',
        'app/Http/Resources/Admin/ContentLanguage/',
        'app/Domain/ContentLanguage/',
    ];

    /**
     * v13.6.0 — the vendor-first behavior modules, grouped by module and split
     * into two INDEPENDENT removal layers:
     *
     *   - `php`: the controller + FormRequest directory tree. These resolve via
     *     the server-side alias bridge (backwardCompatAliasPlan), so removing the
     *     consumer copy is safe regardless of app.ts state.
     *   - `vue`: the Inertia page tree. These resolve only via the app.ts
     *     vendor-fallback ('@lvntr/pages' glob) — a guard checks app.ts ships that
     *     fallback before any Vue group is removed (see removeVendorMigratedPaths).
     *
     * Removal is decided per LAYER GROUP, atomically: if even ONE file in a
     * module's layer is preserved (user-modified or untracked), the WHOLE layer is
     * preserved. This prevents a half-deleted module — e.g. a consumer who edited
     * only one Settings FormRequest must keep the matching SettingsController too,
     * because the vendor controller type-hints its requests by vendor FQCN and
     * would never call the consumer's hardened (validation/authorize) request; and
     * a half-deleted Vue tree would break the consumer build, since vendor pages
     * import their sibling components by relative path. The php and vue layers of
     * the same module are evaluated independently of each other.
     *
     * @var array<string, array{php: list<string>, vue: list<string>}>
     */
    private const VENDOR_MIGRATED_MODULES = [
        'Files' => [
            // Files is a Vue-only module (its backend is the vendor FileManager
            // runtime — no app-owned controller/request tree was ever published).
            'php' => [],
            'vue' => [
                'resources/js/pages/Admin/Files/',
            ],
        ],
        'Logs' => [
            'php' => [
                'app/Http/Controllers/Admin/LogController.php',
                'app/Http/Requests/Admin/Log/',
            ],
            'vue' => [
                'resources/js/pages/Admin/Logs/',
            ],
        ],
        'ActivityLogs' => [
            'php' => [
                'app/Http/Controllers/Admin/ActivityLogController.php',
            ],
            'vue' => [
                'resources/js/pages/Admin/ActivityLogs/',
            ],
        ],
        'ApiRoutes' => [
            'php' => [
                'app/Http/Controllers/Admin/ApiRouteController.php',
            ],
            'vue' => [
                'resources/js/pages/Admin/ApiRoutes/',
            ],
        ],
        'Settings' => [
            'php' => [
                'app/Http/Controllers/Admin/SettingsController.php',
                'app/Http/Requests/Admin/Settings/',
            ],
            'vue' => [
                'resources/js/pages/Admin/Settings/',
            ],
        ],
        // v13.6.0 Faz 2 — php-only modules. The Settings-tab Vue (ApiClient,
        // ApiToken, SystemHealth, ContentLanguage tabs) already shipped vendor-
        // first in Faz 1 under the 'Settings' group's Vue layer above, so these
        // groups carry an empty 'vue' layer — the flat-path drift-guard stays
        // exact (no duplicate Settings tree). Each group is still removed
        // atomically: a single user-modified file preserves the whole php layer
        // (the vendor controller type-hints its sibling request/resource by vendor
        // FQCN and would never call a half-removed consumer copy). No
        // App\Models\* path appears in any layer — the models stay app-owned.
        'ApiClient' => [
            'php' => [
                'app/Http/Controllers/Admin/ApiClientController.php',
                'app/Http/Requests/Admin/ApiClient/',
                'app/Http/Resources/Admin/ApiClient/',
            ],
            'vue' => [],
        ],
        'ApiToken' => [
            'php' => [
                'app/Http/Controllers/Admin/ApiTokenController.php',
                'app/Http/Requests/Admin/ApiToken/',
                'app/Http/Resources/Admin/ApiToken/',
            ],
            'vue' => [],
        ],
        'SystemHealth' => [
            'php' => [
                'app/Http/Controllers/Admin/SystemHealthController.php',
            ],
            'vue' => [],
        ],
        'Definitions' => [
            'php' => [
                'app/Http/Controllers/Api/DefinitionController.php',
                'app/Http/Controllers/Service/DefinitionServiceController.php',
            ],
            'vue' => [],
        ],
        'MediaUpload' => [
            'php' => [
                'app/Http/Controllers/Api/MediaUploadController.php',
            ],
            'vue' => [],
        ],
        'ContentLanguage' => [
            // Full Tier 3 stack: controller + request + resource + domain.
            // The App\Models\ContentLanguage model is NOT here (app-owned).
            'php' => [
                'app/Http/Controllers/Admin/ContentLanguageController.php',
                'app/Http/Requests/Admin/ContentLanguage/',
                'app/Http/Resources/Admin/ContentLanguage/',
                'app/Domain/ContentLanguage/',
            ],
            'vue' => [],
        ],
    ];

    /**
     * The app.ts marker proving the consumer's resolver ships the vendor page
     * fallback. Vue groups are only ever removed when this string is present in
     * resources/js/app.ts; otherwise the deleted pages would have no resolver and
     * the 5 screens would fail to build. The PHP layer is unaffected by this (its
     * alias bridge is server-side).
     */
    private const APP_TS_VENDOR_PAGE_MARKER = '@lvntr/pages';

    /**
     * Known historical md5 hashes of stock `app/helpers.php` shipped by the
     * package. If the user's file matches any of these, we know they have not
     * customized it and it is safe to delete during the migration to
     * `app/Helpers/custom.php`.
     *
     * @var list<string>
     */
    private const LEGACY_HELPERS_STOCK_HASHES = [
        '34375d826bb4ea188ab738cc12bcb096', // initial package release
    ];

    /** @var list<string> */
    private array $updated = [];

    /** @var list<string> */
    private array $skipped = [];

    /** @var list<string> */
    private array $added = [];

    /** @var list<string> Files with no hash record (untracked) */
    private array $untracked = [];

    /** @var list<string> */
    private array $removed = [];

    /** @var list<string> Deprecated files left in place because the user modified them */
    private array $preservedDeprecated = [];

    /** @var list<string> Package-owned (safe-path) files left in place because the user modified them */
    private array $safePathConflicts = [];

    /** Set when mergePackageJson() moved a version constraint the app already had — see printSummary(). */
    private bool $dependencyVersionsChanged = false;

    /**
     * Update the kit through Composer, then hand over to the NEW release's
     * `sk:update` in a fresh process. Nothing kit-side may run in this process
     * after Composer: its classes on disk are the new release now.
     */
    private function selfUpdate(string $latest): int
    {
        $base = base_path();
        $composer = $this->findComposerBinary();

        $this->newLine();
        $this->line('  <fg=cyan>composer '.implode(' ', KitDependencies::UPDATE_ARGS).'</>');

        if ($this->runPassthrough([...$composer, ...KitDependencies::UPDATE_ARGS], $base, []) !== 0) {
            $this->components->error('Composer could not update the kit.');
            $this->line('  <fg=gray>`composer why-not lvntr/laravel-starter-kit '.ltrim($latest, 'v').'` names the blocker.</>');

            return self::FAILURE;
        }

        $args = [PHP_BINARY, 'artisan', 'sk:update'];

        if ($this->option('force')) {
            $args[] = '--force';
        }

        if ($this->option('without-ai-skill')) {
            $args[] = '--without-ai-skill';
        }

        if (is_string($this->option('report')) && $this->option('report') !== '') {
            $args[] = '--report='.$this->option('report');
        }

        if ($this->output->isDecorated()) {
            $args[] = '--ansi';
        }

        return $this->runPassthrough($args, $base, [KitDependencies::SELF_UPDATED_ENV => '1']);
    }

    /**
     * Run a child process attached to the operator's terminal, so Composer and
     * the re-launched updater can prompt. Only called when a TTY is available.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function runPassthrough(array $command, string $cwd, array $env): int
    {
        $process = new Process($command, $cwd, $env, null, null);
        $process->setTty(true);

        return $process->run();
    }

    public function handle(): int
    {
        if (! $this->option('dry-run') && $this->isPackageSourceTree()) {
            return $this->renderPackageSourceTreeStop();
        }

        $this->files = new Filesystem;

        $this->newLine();
        $this->line('  <fg=cyan;options=bold>Lvntr Starter Kit Updater ('.(KitVersion::tag() ?? 'dev').')</>');
        $this->newLine();
        $this->line('  <fg=gray>v13.5.0+: package runtime runs from vendor/lvntr/laravel-starter-kit.</>');
        $this->line('  <fg=gray>composer update is enough; runtime files are not copied to your app.</>');
        $this->newLine();

        $heldBackBy = KitDependencies::heldBackBy();

        // A TTY for the child too: without one Composer and the re-launched
        // updater cannot read answers, and their prompts fall to defaults.
        $canPrompt = $this->input->isInteractive() && defined('STDIN') && stream_isatty(STDIN)
            && Process::isTtySupported();

        if (KitDependencies::shouldSelfUpdate($heldBackBy, $canPrompt, (bool) $this->option('dry-run'))
            && confirm("Kit {$heldBackBy} is out (installed: ".KitVersion::tag().'). Update it now and continue with the new updater?', default: true)) {
            return $this->selfUpdate((string) $heldBackBy);
        }

        if ($heldBackBy !== null) {
            $this->components->warn('Installed kit is '.KitVersion::tag().', but '.$heldBackBy.' is out — this run applies the older release.');
            $this->line('  <fg=gray>Update the kit first (this also runs sk:update):</>');
            $this->line('  <fg=cyan>composer '.KitDependencies::UPDATE_SCRIPT.'</>');
            $this->line('  <fg=gray>Still stuck? `composer why-not lvntr/laravel-starter-kit '.ltrim($heldBackBy, 'v').'` names the blocker.</>');
            $this->newLine();
        }

        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        // 1. Refresh package-owned files — but never over a consumer edit
        $this->updateSafePaths($force, $dryRun);

        // 1b. Remove deprecated files
        $this->removeDeprecatedPaths($dryRun);

        // 1c. Remove deprecated-but-possibly-modified files (hash-guarded so user
        // edits are never silently destroyed).
        $this->removeDeprecatedModifiablePaths($dryRun);

        // 1d. Migrate behavior-module HTTP + UI to vendor (v13.6.0): remove the old
        // published copies of controllers/requests/Vue pages, but only the ones the
        // user has not modified (registry-hash guarded). Modified copies are left in
        // place and reported — they keep winning over the vendor copy.
        $this->removeVendorMigratedPaths($dryRun);

        // 1e. Rewrite stale import paths in user-owned files that reference a
        // component which moved out of stubs into the @lvntr/components vendor
        // library (its local copy was force-deleted above). Keeps the build from
        // dying with an ENOENT load-fallback on the deleted path.
        $this->migrateStaleImports($dryRun);

        // 2. Update user-modifiable files only if not modified
        $this->updateModifiableFiles($force, $dryRun);

        // 3. Handle untracked files (no hash record — ask user)
        if (! $force && ! empty($this->untracked)) {
            $this->resolveUntrackedFiles($dryRun);
        }

        // 4. Add new files that don't exist yet
        $this->addNewFiles($dryRun);

        // 4b. Inject filesystem config if missing (added in later versions)
        if (! $dryRun) {
            $this->injectFilesystemsConfig();
            $this->injectRoleColorsConfig();
            $this->migrateLegacyHelpersFile();
            $this->rewriteHelpersAutoload();

            if (KitDependencies::ensureUpdateScript()) {
                $this->updated[] = 'composer.json (added the `composer '.KitDependencies::UPDATE_SCRIPT.'` script)';
            }
        }

        // 4c. Merge stub package.json into the consumer's package.json so newly added
        // npm dependencies (e.g. the @tiptap/* set added with EditorInput in v13.4.x)
        // land automatically on `sk:update` instead of forcing every consumer to copy
        // them by hand. Stub versions win for shared keys; user extras are preserved.
        $this->mergePackageJson($dryRun);

        // 5. Run new migrations
        //
        // spin() hands back the callback's value and it used to be dropped on the
        // floor: a `migrate` that died still printed "Migrations completed." and
        // the command still exited 0. The result is now the command's result.
        $failedSteps = [];

        if (! $dryRun && $this->hasNewMigrations()) {
            if (confirm('New migrations found. Run them now?', default: true)) {
                $migrated = spin(function () {
                    return $this->runArtisan('migrate', ['--force' => true]);
                }, 'Running new migrations...');

                if ($migrated) {
                    $this->components->info('Migrations completed.');
                } else {
                    $failedSteps[] = 'Running new migrations';
                    $this->components->error($this->stepFailureDetail ?? 'Migrations failed.');
                    $this->stepFailureDetail = null;
                }
            }
        }

        // 5b. role_colors was just injected → the roles.color column (vendor-resident
        // migration) and a seeder run are needed for the colors to appear.
        if (! $dryRun && in_array('config/permission-resources.php (injected role_colors)', $this->updated, true)) {
            if (confirm('Role colors added. Run migrate + sk:seed-permissions to apply them now?', default: true)) {
                $applied = spin(function () {
                    return $this->runArtisan('migrate', ['--force' => true]);
                }, 'Running migrations...');

                $applied = $applied && spin(function () {
                    return $this->runArtisan('sk:seed-permissions');
                }, 'Seeding role colors...');

                if ($applied) {
                    $this->components->info('Role colors applied.');
                } else {
                    $failedSteps[] = 'Applying role colors (migrate + sk:seed-permissions)';
                    $this->components->error($this->stepFailureDetail ?? 'Role colors could not be applied.');
                    $this->stepFailureDetail = null;
                }
            }
        }

        // 5c. Republish api-dock's compiled panel.
        //
        // The bundle in public/vendor/api-dock is vendor output that Composer
        // never places, and nothing else in the update path publishes it: a
        // consumer who deploys with `composer install` (the usual production
        // path) does not run Laravel's `post-update-cmd`, which is where the
        // stock skeleton republishes the `laravel-assets` tag. Without this the
        // panel keeps serving the PREVIOUS release's JS/CSS against a newer
        // package — or has no assets at all on the release that introduced it.
        //
        // Unconditional and unprompted: an asset directory carries no user
        // edits to protect, and a half-updated bundle is a broken panel.
        if (! $dryRun) {
            $published = spin(function () {
                return $this->runArtisan('vendor:publish', [
                    '--tag' => 'api-dock-assets',
                    '--force' => true,
                ]);
            }, 'Publishing API Dock panel assets...');

            if (! $published) {
                $failedSteps[] = 'Publishing API Dock panel assets';
                $this->components->error($this->stepFailureDetail ?? 'API Dock assets could not be published.');
                $this->stepFailureDetail = null;
            }
        }

        // 6. Update hash registry
        if (! $dryRun) {
            $this->updateHashRegistry();
        }

        // 6b. Flush the cached backward-compat alias manifest. This run may have
        // added or removed app/ override files (removeVendorMigratedPaths /
        // addNewFiles) without a composer dump-autoload, so the manifest's
        // mtime-based self-invalidation would miss it — clear it explicitly so
        // the ServiceProvider rebuilds a fresh plan on the next request.
        if (! $dryRun) {
            StarterKitServiceProvider::flushBackwardCompatAliasCache();
        }

        // 6c. Regenerate only the kit-owned Codex skills from the consumer's
        // Claude copies. User-owned .codex skills are outside this mirror.
        // Best-effort: a mirror failure must not fail an otherwise completed update.
        try {
            $hashes = $this->loadHashRegistry();
            $this->mirrorAiSkills(
                dryRun: $dryRun,
                skipped: $this->option('without-ai-skill') || $this->aiSkillsWereSkipped($hashes),
            );
        } catch (\Throwable $e) {
            $this->components->warn('AI skills could not be mirrored to .codex/skills: '.$e->getMessage());
        }

        // Optional: inform user about vendor-resident paths still in app/
        $this->printVendorResidentNotice();
        $this->printEjectedDriftNotice();

        // Summary
        $this->newLine();
        $this->printSummary($dryRun);

        // Reported after the summary rather than inside it: a missing kit
        // dependency is true regardless of whether this run touched any file,
        // and printSummary() returns early on "Everything is up to date!".
        $this->reportMissingDependencies($dryRun);

        if (is_string($reportPath = $this->option('report')) && $reportPath !== '') {
            $this->writeJsonReport($reportPath, $dryRun, $failedSteps);
        }

        // A failed database step does not roll back the file work above, and the
        // hash registry deliberately still records it: the stub copies really are
        // on disk, and a registry that pretended otherwise would make the NEXT
        // update treat every one of them as untracked. What changes is the exit
        // code — the run reports the failure it actually had.
        if ($failedSteps !== []) {
            $this->newLine();
            $this->line(
                '  <fg=red;options=bold>Update failed at step "'.implode('", "', $failedSteps)
                .'" — fix the issue, then re-run `php artisan sk:update`.</>'
            );
            $this->newLine();

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Check if this update brings migrations that have not run yet: stub
     * migrations copied in this run, or package migrations auto-loaded from
     * vendor (registerMigrations()), which never show up in `$this->added`.
     */
    private function hasNewMigrations(): bool
    {
        foreach ($this->added as $path) {
            if (str_starts_with($path, 'database/migrations/')) {
                return true;
            }
        }

        return $this->hasPendingPackageMigrations();
    }

    /**
     * Package migrations under database/migrations/ missing from the
     * `migrations` table. No repository (migrations never ran) or vendor
     * loading switched off → false: there is nothing for `migrate` to pick up.
     */
    private function hasPendingPackageMigrations(): bool
    {
        if (! config('starter-kit.run_migrations', true)) {
            return false;
        }

        /** @var Migrator $migrator */
        $migrator = $this->laravel->make('migrator');

        // Best-effort: a file-only update must still finish (hash registry
        // included) when the database is unreachable.
        try {
            if (! $migrator->repositoryExists()) {
                return false;
            }

            $files = $migrator->getMigrationFiles(dirname(__DIR__, 3).'/database/migrations');

            return array_diff(array_keys($files), $migrator->getRepository()->getRan()) !== [];
        } catch (\Throwable $e) {
            $this->components->warn('Pending kit migrations could not be checked: '.$e->getMessage().' Run `php artisan migrate` once the database is reachable.');

            return false;
        }
    }

    /**
     * Locate the composer executable, same resolution InstallCommand uses: a
     * project-local `composer.phar` when there is one, else whatever `composer`
     * PATH resolves to.
     *
     * @return list<string>
     */
    private function findComposerBinary(): array
    {
        if ($this->files->exists(base_path('composer.phar'))) {
            return [PHP_BINARY, base_path('composer.phar')];
        }

        return ['composer'];
    }
}
