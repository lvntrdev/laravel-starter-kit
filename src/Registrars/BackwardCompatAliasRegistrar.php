<?php

namespace Lvntr\StarterKit\Registrars;

use Lvntr\StarterKit\Domain\ActivityLog\Queries\ActivityLogDatatableQuery;
use Lvntr\StarterKit\Domain\ApiClient\Actions\CreateApiClientAction;
use Lvntr\StarterKit\Domain\ApiClient\Actions\CreatePersonalAccessTokenAction;
use Lvntr\StarterKit\Domain\ApiClient\Actions\RevokeApiClientAction;
use Lvntr\StarterKit\Domain\ApiClient\Actions\RevokeApiTokenAction;
use Lvntr\StarterKit\Domain\ApiClient\Actions\UpdateApiClientAction;
use Lvntr\StarterKit\Domain\ApiRoute\Actions\RegenerateApiDocsAction;
use Lvntr\StarterKit\Domain\ApiRoute\Actions\SyncApidogAction;
use Lvntr\StarterKit\Domain\ApiRoute\Actions\SyncPostmanAction;
use Lvntr\StarterKit\Domain\ApiRoute\Queries\ApiRouteListQuery;
use Lvntr\StarterKit\Domain\ApiRoute\Support\OpenApiExporter;
use Lvntr\StarterKit\Domain\FileManager\Support\ContextRegistry;
use Lvntr\StarterKit\Domain\Logs\Actions\DeleteLogFilesAction;
use Lvntr\StarterKit\Domain\Logs\DTOs\DeleteLogFilesDTO;
use Lvntr\StarterKit\Domain\Logs\DTOs\LogEntryFilterDTO;
use Lvntr\StarterKit\Domain\Logs\Events\LogFilesDeleted;
use Lvntr\StarterKit\Domain\Logs\Listeners\LogActivityForLogFilesDeleted;
use Lvntr\StarterKit\Domain\Logs\Queries\LogEntryQuery;
use Lvntr\StarterKit\Domain\Logs\Queries\LogFileQuery;
use Lvntr\StarterKit\Domain\Media\Actions\ClearMediaAction;
use Lvntr\StarterKit\Domain\Media\Actions\UploadMediaAction;
use Lvntr\StarterKit\Domain\Role\Actions\CreateRoleAction;
use Lvntr\StarterKit\Domain\Role\Actions\DeleteRoleAction;
use Lvntr\StarterKit\Domain\Role\Actions\SyncPermissionsAction;
use Lvntr\StarterKit\Domain\Role\Actions\UpdateRoleAction;
use Lvntr\StarterKit\Domain\Role\DTOs\RoleDTO;
use Lvntr\StarterKit\Domain\Role\Events\RoleCreated;
use Lvntr\StarterKit\Domain\Role\Events\RoleDeleted;
use Lvntr\StarterKit\Domain\Role\Events\RoleUpdated;
use Lvntr\StarterKit\Domain\Role\Listeners\LogRoleCreated;
use Lvntr\StarterKit\Domain\Role\Listeners\LogRoleDeleted;
use Lvntr\StarterKit\Domain\Role\Listeners\LogRoleUpdated;
use Lvntr\StarterKit\Domain\Role\Queries\CanManageRoleQuery;
use Lvntr\StarterKit\Domain\Role\Queries\GroupedPermissionsQuery;
use Lvntr\StarterKit\Domain\Role\Queries\HoldsRolePermissionsQuery;
use Lvntr\StarterKit\Domain\Role\Queries\RoleBulkSelectionQuery;
use Lvntr\StarterKit\Domain\Role\Queries\RoleDatatableQuery;
use Lvntr\StarterKit\Domain\Role\Queries\RoleFilterOptionsQuery;
use Lvntr\StarterKit\Domain\Role\Queries\RoleSelectOptionsQuery;
use Lvntr\StarterKit\Domain\Role\Queries\UserGrantablePermissionsQuery;
use Lvntr\StarterKit\Domain\Session\Actions\PurgeOtherSessionsAction;
use Lvntr\StarterKit\Domain\Session\Queries\UserSessionsQuery;
use Lvntr\StarterKit\Domain\Setting\Actions\SendTestMailAction;
use Lvntr\StarterKit\Domain\Setting\Actions\UpdateAuthSettingsAction;
use Lvntr\StarterKit\Domain\Setting\Actions\UpdateSettingsAction;
use Lvntr\StarterKit\Domain\Setting\DTOs\ApidogSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\DTOs\AppearanceSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\DTOs\AuthSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\DTOs\FileManagerSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\DTOs\GeneralSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\DTOs\MailSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\DTOs\PostmanSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\DTOs\StorageSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\DTOs\TurnstileSettingsDTO;
use Lvntr\StarterKit\Domain\Setting\Queries\SettingsDefaultsQuery;
use Lvntr\StarterKit\Domain\Setting\SettingService;
use Lvntr\StarterKit\Domain\Shared\Actions\BaseAction;
use Lvntr\StarterKit\Domain\Shared\Contracts\PipeableAction;
use Lvntr\StarterKit\Domain\Shared\DTOs\BaseDTO;
use Lvntr\StarterKit\Domain\Shared\Pipelines\ActionPipeline;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;
use Lvntr\StarterKit\Domain\User\Actions\CreateUserAction;
use Lvntr\StarterKit\Domain\User\Actions\DeleteUserAction;
use Lvntr\StarterKit\Domain\User\Actions\ImportUsersAction;
use Lvntr\StarterKit\Domain\User\Actions\UpdateUserAction;
use Lvntr\StarterKit\Domain\User\DTOs\UserDTO;
use Lvntr\StarterKit\Domain\User\Events\UserCreated;
use Lvntr\StarterKit\Domain\User\Events\UserDeleted;
use Lvntr\StarterKit\Domain\User\Events\UserUpdated;
use Lvntr\StarterKit\Domain\User\Listeners\LogUserCreated;
use Lvntr\StarterKit\Domain\User\Listeners\LogUserDeleted;
use Lvntr\StarterKit\Domain\User\Listeners\LogUserUpdated;
use Lvntr\StarterKit\Domain\User\Queries\UserBulkSelectionQuery;
use Lvntr\StarterKit\Domain\User\Queries\UserDatatableQuery;
use Lvntr\StarterKit\Exceptions\ApiException;
use Lvntr\StarterKit\Exceptions\ApiExceptionHandler;
use Lvntr\StarterKit\Http\Middleware\AssignTraceId;
use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Http\Middleware\SecurityHeaders;
use Lvntr\StarterKit\Http\Middleware\SetLocale;
use Lvntr\StarterKit\Http\Middleware\ValidateTurnstile;
use Lvntr\StarterKit\Http\Responses\ApiResponse;
use Lvntr\StarterKit\Support\HtmlSanitizer;
use Lvntr\StarterKit\Support\MediaPathGenerator;
use Lvntr\StarterKit\Support\Scramble\ApiResponseExtension;
use Lvntr\StarterKit\Support\TranslatableQueryHelpers;

/** @internal */
final class BackwardCompatAliasRegistrar
{
    /**
     * Resolved backward-compat alias manifest, relative to bootstrap/cache.
     *
     * Caches the output of plan() so the per-request
     * override-existence scan (one file_exists() per overridable alias) runs
     * once instead of on every boot. See resolve().
     */
    public const MANIFEST_RELATIVE = 'cache/starter-kit-aliases.php';

    /**
     * @param  array<string, string>  $aliases
     */
    public static function register(array $aliases): void
    {
        foreach ($aliases as $appClass => $vendorClass) {
            if (! class_exists($appClass, false) && ! interface_exists($appClass, false)) {
                class_alias($vendorClass, $appClass);
            }
        }
    }

    /**
     * Plan the `App\` → vendor backward-compatibility class aliases to register
     * for a consumer rooted at `$basePath`. Pure (no `class_alias` side effects)
     * so the decision is unit-testable.
     *
     * Two tiers:
     *
     *  - **Unconditional.** `App\Http\Responses\ApiResponse` has NO valid
     *    consumer override: a real `App\` subclass breaks the return-type
     *    covariance of `DatatableQueryBuilder::response()` (which returns the
     *    vendor type) in query classes — that is exactly why it is an alias,
     *    not an extension point. It is therefore aliased on EVERY boot, early
     *    (before any controller return-type check) and regardless of any file
     *    at the consumer path. That determinism is the fix for the intermittent
     *    post-install "Return value must be of type App\Http\Responses\
     *    ApiResponse, Lvntr\StarterKit\Http\Responses\ApiResponse returned"
     *    TypeError: previously the alias was deferred to a class_alias-only stub
     *    (`app/Http/Responses/ApiResponse.php`) that declares no class, so it is
     *    absent from the optimized classmap and its load — and thus the alias's
     *    existence and timing — depended on PSR-4 fallback + opcache state.
     *
     *  - **Overridable.** The rest may be replaced by a consumer's own `app/`
     *    class; the alias is skipped when such a file exists so the override
     *    wins (otherwise `class_alias` would short-circuit Composer's autoloader
     *    and silently drop the override).
     *
     * Note: PHP traits cannot be safely aliased via class_alias() —
     * HasActivityLogging/HasMediaCollections are NOT here. DatatableQueryBuilder,
     * HttpsOrLocalhostUrl and TurnstileRule ship a thin App\ subclass shim in the
     * scaffold, so they need no alias here either.
     *
     * @return array<string, string>
     */
    public static function plan(string $basePath): array
    {
        // Aliased unconditionally — no valid consumer override exists.
        $plan = [
            'App\Http\Responses\ApiResponse' => ApiResponse::class,
        ];

        // Aliased only when the consumer ships no override at that path.
        $overridable = [
            'App\Domain\ActivityLog\Queries\ActivityLogDatatableQuery' => ActivityLogDatatableQuery::class,
            // Faz 6 — ApiClient runtime (Passport secret-handling actions). HTTP
            // layer (controller/request/resource/policy) stays app-owned; only the
            // pure-runtime actions are vendor-resident behind these aliases.
            'App\Domain\ApiClient\Actions\CreateApiClientAction' => CreateApiClientAction::class,
            'App\Domain\ApiClient\Actions\CreatePersonalAccessTokenAction' => CreatePersonalAccessTokenAction::class,
            'App\Domain\ApiClient\Actions\RevokeApiClientAction' => RevokeApiClientAction::class,
            'App\Domain\ApiClient\Actions\RevokeApiTokenAction' => RevokeApiTokenAction::class,
            'App\Domain\ApiClient\Actions\UpdateApiClientAction' => UpdateApiClientAction::class,
            // Faz 6 — ApiRoute runtime (Postman/Apidog sync + OpenAPI export).
            // ApiRouteController stays app-owned (Inertia render + app shim).
            'App\Domain\ApiRoute\Actions\RegenerateApiDocsAction' => RegenerateApiDocsAction::class,
            'App\Domain\ApiRoute\Actions\SyncApidogAction' => SyncApidogAction::class,
            'App\Domain\ApiRoute\Actions\SyncPostmanAction' => SyncPostmanAction::class,
            'App\Domain\ApiRoute\Queries\ApiRouteListQuery' => ApiRouteListQuery::class,
            'App\Domain\ApiRoute\Support\OpenApiExporter' => OpenApiExporter::class,
            'App\Domain\Logs\Actions\DeleteLogFilesAction' => DeleteLogFilesAction::class,
            'App\Domain\Logs\DTOs\DeleteLogFilesDTO' => DeleteLogFilesDTO::class,
            'App\Domain\Logs\DTOs\LogEntryFilterDTO' => LogEntryFilterDTO::class,
            'App\Domain\Logs\Events\LogFilesDeleted' => LogFilesDeleted::class,
            'App\Domain\Logs\Listeners\LogActivityForLogFilesDeleted' => LogActivityForLogFilesDeleted::class,
            'App\Domain\Logs\Queries\LogEntryQuery' => LogEntryQuery::class,
            'App\Domain\Logs\Queries\LogFileQuery' => LogFileQuery::class,
            'App\Domain\Media\Actions\ClearMediaAction' => ClearMediaAction::class,
            'App\Domain\Media\Actions\UploadMediaAction' => UploadMediaAction::class,
            // Faz 6 — Role runtime (Actions/DTO/Events/Listeners/Queries). The Role
            // MODEL (extends Spatie Role), Store/UpdateRoleRequest (privilege-boundary
            // validated()), RoleController, RoleResource and RolePolicy stay app-owned.
            // permission-resources.php and RoleEnum are out of scope (sanctuary).
            // Event/listener registration moves to the vendor KitEventRegistrar::registerListeners()
            // so the dispatched vendor event matches the binding key (class_alias does
            // not rewrite a `::class` literal). BulkActions/BulkDeleteRoleAction stays
            // app-owned: it extends the app-owned App\Http\BulkActions\BulkDeleteAction
            // override base, so it is not vendor-aliased here (a vendor class with an
            // app-owned parent would fatal under class_alias eager-load).
            'App\Domain\Role\Actions\CreateRoleAction' => CreateRoleAction::class,
            'App\Domain\Role\Actions\DeleteRoleAction' => DeleteRoleAction::class,
            'App\Domain\Role\Actions\SyncPermissionsAction' => SyncPermissionsAction::class,
            'App\Domain\Role\Actions\UpdateRoleAction' => UpdateRoleAction::class,
            'App\Domain\Role\DTOs\RoleDTO' => RoleDTO::class,
            'App\Domain\Role\Events\RoleCreated' => RoleCreated::class,
            'App\Domain\Role\Events\RoleDeleted' => RoleDeleted::class,
            'App\Domain\Role\Events\RoleUpdated' => RoleUpdated::class,
            'App\Domain\Role\Listeners\LogRoleCreated' => LogRoleCreated::class,
            'App\Domain\Role\Listeners\LogRoleDeleted' => LogRoleDeleted::class,
            'App\Domain\Role\Listeners\LogRoleUpdated' => LogRoleUpdated::class,
            'App\Domain\Role\Queries\CanManageRoleQuery' => CanManageRoleQuery::class,
            'App\Domain\Role\Queries\RoleBulkSelectionQuery' => RoleBulkSelectionQuery::class,
            'App\Domain\Role\Queries\GroupedPermissionsQuery' => GroupedPermissionsQuery::class,
            'App\Domain\Role\Queries\HoldsRolePermissionsQuery' => HoldsRolePermissionsQuery::class,
            'App\Domain\Role\Queries\RoleDatatableQuery' => RoleDatatableQuery::class,
            'App\Domain\Role\Queries\RoleFilterOptionsQuery' => RoleFilterOptionsQuery::class,
            'App\Domain\Role\Queries\RoleSelectOptionsQuery' => RoleSelectOptionsQuery::class,
            'App\Domain\Role\Queries\UserGrantablePermissionsQuery' => UserGrantablePermissionsQuery::class,
            'App\Domain\Session\Actions\PurgeOtherSessionsAction' => PurgeOtherSessionsAction::class,
            'App\Domain\Session\Queries\UserSessionsQuery' => UserSessionsQuery::class,
            // Faz 6 — Setting runtime: SettingService (encryption/cache core,
            // config('settings.sensitive_keys') read), Actions, 8 settings DTOs and
            // SettingsDefaultsQuery move to vendor. The Setting MODEL and SettingPolicy
            // stay app-owned (the model is a static facade delegating to SettingService
            // via app(); keeping it app-owned avoids an App\Models\Setting alias and
            // preserves Laravel's App\Models\Setting → App\Policies\SettingPolicy
            // auto-discovery). The SettingService alias is the critical one — the
            // app-owned Setting model and _03_SettingSeeder reference it by App\ FQCN.
            'App\Domain\Setting\SettingService' => SettingService::class,
            'App\Domain\Setting\Actions\SendTestMailAction' => SendTestMailAction::class,
            'App\Domain\Setting\Actions\UpdateAuthSettingsAction' => UpdateAuthSettingsAction::class,
            'App\Domain\Setting\Actions\UpdateSettingsAction' => UpdateSettingsAction::class,
            'App\Domain\Setting\DTOs\ApidogSettingsDTO' => ApidogSettingsDTO::class,
            'App\Domain\Setting\DTOs\AppearanceSettingsDTO' => AppearanceSettingsDTO::class,
            'App\Domain\Setting\DTOs\AuthSettingsDTO' => AuthSettingsDTO::class,
            'App\Domain\Setting\DTOs\FileManagerSettingsDTO' => FileManagerSettingsDTO::class,
            'App\Domain\Setting\DTOs\GeneralSettingsDTO' => GeneralSettingsDTO::class,
            'App\Domain\Setting\DTOs\MailSettingsDTO' => MailSettingsDTO::class,
            'App\Domain\Setting\DTOs\PostmanSettingsDTO' => PostmanSettingsDTO::class,
            'App\Domain\Setting\DTOs\StorageSettingsDTO' => StorageSettingsDTO::class,
            'App\Domain\Setting\DTOs\TurnstileSettingsDTO' => TurnstileSettingsDTO::class,
            'App\Domain\Setting\Queries\SettingsDefaultsQuery' => SettingsDefaultsQuery::class,
            'App\Domain\Shared\Actions\BaseAction' => BaseAction::class,
            'App\Domain\Shared\Contracts\PipeableAction' => PipeableAction::class,
            'App\Domain\Shared\DTOs\BaseDTO' => BaseDTO::class,
            'App\Domain\Shared\Pipelines\ActionPipeline' => ActionPipeline::class,
            'App\Domain\Shared\Services\DefinitionService' => DefinitionService::class,
            // Faz 6 — User runtime (Actions/DTO/Events/Listeners/Queries). The User
            // MODEL (Spatie HasRoles + Fortify contracts), Store/UpdateUserRequest,
            // UserController (Admin + Api), UserResource and UserPolicy stay app-owned.
            // Actions/Fortify/CreateNewUser stays app-owned. Rank-hierarchy behaviour in
            // UserDatatableQuery is byte-identical (relocation only). Event/listener
            // registration moves to the vendor KitEventRegistrar::registerListeners().
            // BulkActions/BulkDeleteUserAction stays app-owned: it extends the app-owned
            // App\Http\BulkActions\BulkDeleteAction override base, so it is not vendor-
            // aliased here (a vendor class with an app-owned parent would fatal under
            // class_alias eager-load).
            'App\Domain\User\Actions\CreateUserAction' => CreateUserAction::class,
            'App\Domain\User\Actions\DeleteUserAction' => DeleteUserAction::class,
            'App\Domain\User\Actions\ImportUsersAction' => ImportUsersAction::class,
            'App\Domain\User\Actions\UpdateUserAction' => UpdateUserAction::class,
            'App\Domain\User\DTOs\UserDTO' => UserDTO::class,
            'App\Domain\User\Events\UserCreated' => UserCreated::class,
            'App\Domain\User\Events\UserDeleted' => UserDeleted::class,
            'App\Domain\User\Events\UserUpdated' => UserUpdated::class,
            'App\Domain\User\Listeners\LogUserCreated' => LogUserCreated::class,
            'App\Domain\User\Listeners\LogUserDeleted' => LogUserDeleted::class,
            'App\Domain\User\Listeners\LogUserUpdated' => LogUserUpdated::class,
            'App\Domain\User\Queries\UserDatatableQuery' => UserDatatableQuery::class,
            'App\Domain\User\Queries\UserBulkSelectionQuery' => UserBulkSelectionQuery::class,
            'App\Exceptions\ApiException' => ApiException::class,
            'App\Exceptions\ApiExceptionHandler' => ApiExceptionHandler::class,
            'App\Http\Middleware\CheckResourcePermission' => CheckResourcePermission::class,
            'App\Http\Middleware\SecurityHeaders' => SecurityHeaders::class,
            'App\Http\Middleware\AssignTraceId' => AssignTraceId::class,
            'App\Http\Middleware\SetLocale' => SetLocale::class,
            'App\Http\Middleware\ValidateTurnstile' => ValidateTurnstile::class,
            'App\Support\HtmlSanitizer' => HtmlSanitizer::class,
            'App\Support\TranslatableQueryHelpers' => TranslatableQueryHelpers::class,
            'App\Support\MediaPathGenerator' => MediaPathGenerator::class,
            'App\Support\Scramble\ApiResponseExtension' => ApiResponseExtension::class,
            'App\Domain\FileManager\Support\ContextRegistry' => ContextRegistry::class,
            // v13.6.0 — behavior-module HTTP layer moved vendor-first. The
            // Log/ActivityLog/ApiRoute/Settings controllers + their FormRequests
            // now live in Lvntr\StarterKit\Http\...; these aliases keep an older
            // consumer's `App\Http\Controllers\Admin\X` / `App\Http\Requests\Admin\X`
            // imports (and any route file still referencing the App\ FQCN)
            // resolving to the vendor classes. Overridable: the file_exists guard
            // skips the alias when the consumer still ships its own copy (an
            // unmodified copy is removed by sk:update, a modified one keeps
            // winning), and `sk:eject` re-homes them under App\ so the override
            // wins again. FQ string literals (not ::class) so no import churn.
            'App\Http\Controllers\Admin\LogController' => 'Lvntr\StarterKit\Http\Controllers\Admin\LogController',
            'App\Http\Controllers\Admin\ActivityLogController' => 'Lvntr\StarterKit\Http\Controllers\Admin\ActivityLogController',
            'App\Http\Controllers\Admin\ApiRouteController' => 'Lvntr\StarterKit\Http\Controllers\Admin\ApiRouteController',
            'App\Http\Controllers\Admin\SettingsController' => 'Lvntr\StarterKit\Http\Controllers\Admin\SettingsController',
            'App\Http\Requests\Admin\Log\DeleteLogFilesRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Log\DeleteLogFilesRequest',
            'App\Http\Requests\Admin\Log\EntryFilterRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Log\EntryFilterRequest',
            'App\Http\Requests\Admin\Settings\SendTestMailRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\SendTestMailRequest',
            'App\Http\Requests\Admin\Settings\UpdateApidogSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateApidogSettingsRequest',
            'App\Http\Requests\Admin\Settings\UpdateAppearanceSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateAppearanceSettingsRequest',
            'App\Http\Requests\Admin\Settings\UpdateAuthSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateAuthSettingsRequest',
            'App\Http\Requests\Admin\Settings\UpdateFileManagerSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateFileManagerSettingsRequest',
            'App\Http\Requests\Admin\Settings\UpdateGeneralSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateGeneralSettingsRequest',
            'App\Http\Requests\Admin\Settings\UpdateMailSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateMailSettingsRequest',
            'App\Http\Requests\Admin\Settings\UpdatePostmanSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdatePostmanSettingsRequest',
            'App\Http\Requests\Admin\Settings\UpdateStorageSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateStorageSettingsRequest',
            'App\Http\Requests\Admin\Settings\UpdateTurnstileSettingsRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UpdateTurnstileSettingsRequest',
            'App\Http\Requests\Admin\Settings\UploadAppearanceLogoRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UploadAppearanceLogoRequest',
            'App\Http\Requests\Admin\Settings\UploadFaviconRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\Settings\UploadFaviconRequest',
            // v13.6.0 Faz 2 — second wave of behavior-module HTTP-layer classes
            // moved vendor-first: the Settings-tab handlers (ApiClient, ApiToken,
            // SystemHealth, ContentLanguage) plus the Definitions/MediaUpload
            // API/Service controllers. Same overridable contract as the Faz 1
            // block above — the file_exists guard skips the alias when the
            // consumer still ships its own copy, sk:update removes an unmodified
            // copy, and sk:eject re-homes them under App\ so the override wins
            // again. FQ string literals (not ::class) so no import churn.
            //
            // INVARIANT: NO App\Models\* alias here. The ContentLanguage / Media /
            // Definition models stay app-owned (publish) so Laravel's
            // App\Models\X → App\Policies\XPolicy auto-discovery and route-model
            // binding keep working; the vendor classes reference them by App\ FQCN
            // (see StarterKitServiceProvider Setting-model note above).
            'App\Http\Controllers\Admin\ApiClientController' => 'Lvntr\StarterKit\Http\Controllers\Admin\ApiClientController',
            'App\Http\Controllers\Admin\ApiTokenController' => 'Lvntr\StarterKit\Http\Controllers\Admin\ApiTokenController',
            'App\Http\Controllers\Admin\SystemHealthController' => 'Lvntr\StarterKit\Http\Controllers\Admin\SystemHealthController',
            'App\Http\Controllers\Admin\ContentLanguageController' => 'Lvntr\StarterKit\Http\Controllers\Admin\ContentLanguageController',
            'App\Http\Controllers\Api\DefinitionController' => 'Lvntr\StarterKit\Http\Controllers\Api\DefinitionController',
            'App\Http\Controllers\Api\MediaUploadController' => 'Lvntr\StarterKit\Http\Controllers\Api\MediaUploadController',
            'App\Http\Controllers\Service\DefinitionServiceController' => 'Lvntr\StarterKit\Http\Controllers\Service\DefinitionServiceController',
            'App\Http\Requests\Admin\ApiClient\StoreApiClientRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\ApiClient\StoreApiClientRequest',
            'App\Http\Requests\Admin\ApiClient\UpdateApiClientRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\ApiClient\UpdateApiClientRequest',
            'App\Http\Requests\Admin\ApiToken\StoreApiTokenRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\ApiToken\StoreApiTokenRequest',
            'App\Http\Requests\Admin\ContentLanguage\StoreContentLanguageRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\ContentLanguage\StoreContentLanguageRequest',
            'App\Http\Requests\Admin\ContentLanguage\UpdateContentLanguageRequest' => 'Lvntr\StarterKit\Http\Requests\Admin\ContentLanguage\UpdateContentLanguageRequest',
            'App\Http\Resources\Admin\ApiClient\ApiClientResource' => 'Lvntr\StarterKit\Http\Resources\Admin\ApiClient\ApiClientResource',
            'App\Http\Resources\Admin\ApiToken\ApiTokenResource' => 'Lvntr\StarterKit\Http\Resources\Admin\ApiToken\ApiTokenResource',
            'App\Http\Resources\Admin\ContentLanguage\ContentLanguageResource' => 'Lvntr\StarterKit\Http\Resources\Admin\ContentLanguage\ContentLanguageResource',
            // ContentLanguage domain (Actions/DTO/Query) — Tier 3 full vendorize.
            // The App\Models\ContentLanguage model is NOT aliased (app-owned); the
            // vendor domain references it by App\ FQCN.
            'App\Domain\ContentLanguage\Actions\CreateContentLanguageAction' => 'Lvntr\StarterKit\Domain\ContentLanguage\Actions\CreateContentLanguageAction',
            'App\Domain\ContentLanguage\Actions\UpdateContentLanguageAction' => 'Lvntr\StarterKit\Domain\ContentLanguage\Actions\UpdateContentLanguageAction',
            'App\Domain\ContentLanguage\Actions\DeleteContentLanguageAction' => 'Lvntr\StarterKit\Domain\ContentLanguage\Actions\DeleteContentLanguageAction',
            'App\Domain\ContentLanguage\DTOs\ContentLanguageDTO' => 'Lvntr\StarterKit\Domain\ContentLanguage\DTOs\ContentLanguageDTO',
            'App\Domain\ContentLanguage\Queries\ContentLanguageDatatableQuery' => 'Lvntr\StarterKit\Domain\ContentLanguage\Queries\ContentLanguageDatatableQuery',
        ];

        foreach ($overridable as $appClass => $vendorClass) {
            $relativePath = str_replace('\\', '/', $appClass);
            if (str_starts_with($relativePath, 'App/')) {
                $relativePath = substr($relativePath, 4);
            }

            if (! file_exists($basePath.'/app/'.$relativePath.'.php')) {
                $plan[$appClass] = $vendorClass;
            }
        }

        return $plan;
    }

    /**
     * Resolve the backward-compat alias plan, using a cached manifest to avoid
     * re-running the per-request override-existence scan on every boot.
     *
     * plan() does one file_exists() per overridable alias
     * (~120+ stat syscalls) to decide which App\ names to alias to the vendor
     * class. That decision only changes when a consumer adds/removes an
     * app/<Class>.php override — a rare, tooling-driven event — so it is cached
     * to bootstrap/cache and re-used until an invalidation signal fires.
     *
     * Timing: this runs in register(), before the translator/router resolve, so
     * the cache path is a plain `include` of a `return [...]` file (opcache-hot
     * after the first request) with no container or config dependency beyond the
     * environment + base path already available at that point.
     *
     * Invalidation strategy (three independent layers, so a stale manifest can
     * never silently shadow — or drop — a consumer override):
     *
     *  1. **Dev/test skip.** In `local`/`testing` the plan is always computed
     *     fresh (backwardCompatAliasCacheEnabled() === false). Override files
     *     churn constantly during development; caching there would be a footgun.
     *     This is the mandated safe default — no manifest is ever written in dev.
     *
     *  2. **mtime self-invalidation.** The manifest is treated stale when any
     *     invalidation signal (the Composer classmap / composer.lock) is newer
     *     than it (aliasManifestIsFresh()). Every `composer dump-autoload` —
     *     which sk:install/sk:eject/sk:upgrade run, and which a consumer MUST run
     *     for a newly added app/ override to autoload under an optimized /
     *     classmap-authoritative build — rewrites the classmap, so the manifest
     *     self-heals on the next request without any explicit clear.
     *
     *  3. **Explicit flush.** sk:update mutates app/ override files directly and
     *     does NOT run composer dump-autoload, so layer 2 would not catch it;
     *     it calls flushBackwardCompatAliasCache() to drop the manifest, which
     *     is then rebuilt fresh on the next request.
     *
     * On any read miss the plan is recomputed and the manifest re-written
     * (best-effort — a non-writable bootstrap/cache degrades to computing every
     * request, i.e. exactly the pre-cache behaviour, never a boot failure).
     *
     * @param  \Closure(): array<string, string>  $buildPlan
     * @param  \Closure(): array<int, string>  $invalidationSignals
     * @return array<string, string>
     */
    public static function resolve(string $manifestPath, \Closure $buildPlan, \Closure $invalidationSignals): array
    {
        if (self::aliasManifestIsFresh($manifestPath, $invalidationSignals)) {
            $cached = @include $manifestPath;

            // A valid plan is never empty (the ApiResponse alias is
            // unconditional), so an empty/corrupt include is ignored and the
            // plan is recomputed below — defends against a torn/partial file.
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        }

        $plan = $buildPlan();

        self::writeAliasManifest($manifestPath, $plan);

        return $plan;
    }

    /**
     * True when the manifest exists and no invalidation signal is newer than it.
     *
     * @param  \Closure(): array<int, string>  $invalidationSignals
     */
    private static function aliasManifestIsFresh(string $manifestPath, \Closure $invalidationSignals): bool
    {
        if (! is_file($manifestPath)) {
            return false;
        }

        $manifestTime = @filemtime($manifestPath);

        if ($manifestTime === false) {
            return false;
        }

        foreach ($invalidationSignals() as $signal) {
            $signalTime = @filemtime($signal);

            if ($signalTime !== false && $signalTime > $manifestTime) {
                return false;
            }
        }

        return true;
    }

    /**
     * Write the resolved alias plan to the manifest (best-effort, atomic).
     *
     * Never throws: a non-writable bootstrap/cache simply skips the write and
     * the plan is recomputed on the next boot (pre-cache behaviour). The
     * temp-file + rename keeps a concurrent reader from ever seeing a partial
     * file on the register() hot path.
     *
     * @param  array<string, string>  $plan
     */
    private static function writeAliasManifest(string $path, array $plan): void
    {
        $dir = dirname($path);

        if (! is_dir($dir) || ! is_writable($dir)) {
            return;
        }

        $contents = "<?php\n\n"
            ."// Auto-generated by Lvntr\\StarterKit — do not edit.\n"
            ."// Backward-compat alias plan cache; rebuilt automatically when the\n"
            ."// Composer classmap changes or sk:update flushes it.\n\n"
            .'return '.var_export($plan, true).";\n";

        $tmp = $path.'.'.getmypid().'.tmp';

        if (@file_put_contents($tmp, $contents, LOCK_EX) === false) {
            return;
        }

        if (! @rename($tmp, $path)) {
            @unlink($tmp);
        }
    }

    /**
     * Drop the cached backward-compat alias manifest.
     *
     * Called by tooling that mutates app/ override files WITHOUT triggering a
     * composer dump-autoload (notably sk:update), so the plan is rebuilt fresh
     * on the next request. No-op when the manifest is absent or the container is
     * unavailable. See resolve() invalidation layer 3.
     */
    public static function flush(): void
    {
        if (! function_exists('app')) {
            return;
        }

        $path = app()->bootstrapPath(self::MANIFEST_RELATIVE);

        if (is_file($path)) {
            @unlink($path);
        }
    }
}
