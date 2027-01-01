<?php

use Lvntr\StarterKit\Http\Middleware\CheckResourcePermission;
use Lvntr\StarterKit\Http\Middleware\SecurityHeaders;
use Lvntr\StarterKit\Support\PersonalDataMasker;

return [

    /*
    |--------------------------------------------------------------------------
    | Package Migrations
    |--------------------------------------------------------------------------
    |
    | When true (default), the package auto-loads its own migrations via
    | loadMigrationsFrom() so consumer apps do not need to publish them.
    | Filenames inside database/migrations/ MUST stay stable across releases:
    | Laravel records the bare basename in the `migrations` table, so any
    | rename would re-run an already-applied migration and likely fail with
    | "table already exists". Apps that prefer to own a physical copy can
    | still publish via `vendor:publish --tag=starter-kit-migrations` and
    | flip this flag to false to disable auto-load.
    |
    */

    'run_migrations' => true,

    // The build marker takes priority over the configured theme.
    'theme' => env('VITE_SK_THEME'),

    // A published config/inertia.php owns its settings. Otherwise the local
    // renderer uses the port embedded by Vite, unless an explicit URL wins.
    'inertia_ssr' => [
        'enabled' => (bool) env('INERTIA_SSR_ENABLED', false),
        'port' => filled(env('INERTIA_SSR_URL')) ? null : env('INERTIA_SSR_PORT'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Stub Manifest Version
    |--------------------------------------------------------------------------
    |
    | Used by sk:update to track which files have been published
    | and whether they have been modified by the user.
    |
    */

    'version' => '1.0.0',

    /*
    |--------------------------------------------------------------------------
    | Published Stubs Hash Registry
    |--------------------------------------------------------------------------
    |
    | Stores hashes of published stubs so sk:update can detect
    | user modifications and skip those files.
    | This is auto-managed — do not edit manually.
    |
    */

    'published_hashes' => storage_path('starter-kit/hashes.json'),

    /*
    |--------------------------------------------------------------------------
    | Datatable defaults
    |--------------------------------------------------------------------------
    |
    | Used by DatatableQueryBuilder when the caller does not override the
    | value via perPage() or ?per_page=. Existing callers are unaffected —
    | the builder falls back to 10 when this key is absent.
    |
    | `max_per_page` caps the value accepted from the `?per_page=` query
    | parameter to protect against expensive queries / large payloads. The
    | builder falls back to 100 when this key is absent.
    |
    | `export_max_rows` caps DatatableQueryBuilder::export() (CSV download):
    | a filtered result larger than this is refused with a 422 instead of
    | being streamed. The builder falls back to 10000 when this key is absent.
    |
    | `export_delimiter` is the CSV field separator (single character). Excel
    | on tr-TR and most EU locales splits on `;` — set it there. No `sep=`
    | line is emitted: it disables Excel's UTF-8 BOM detection. The builder
    | falls back to `,` when this key is absent.
    |
    | `export_queued_max_rows` caps the queued CSV export, which takes over
    | above `export_max_rows` on tables that offer it. A larger result is
    | refused with a 422. Falls back to 100000 when this key is absent.
    |
    | `export_disk` is the filesystem disk the queued export files are stored
    | on. It must be private, and shared by the web and worker servers when
    | those are separate. Falls back to `local` when this key is absent.
    |
    | `export_retention_hours` is how long a queued export file can be
    | downloaded before it expires. Falls back to 24 when this key is absent.
    |
    | `import_max_rows` caps the data rows of one CSV import; a longer file is
    | refused with a 422. The import runs inside the request, so raise it with
    | the request time limit in mind. Falls back to 1000 when this key is absent.
    |
    | `import_max_kilobytes` is the largest CSV file an import accepts. PHP's
    | own `upload_max_filesize` and `post_max_size` still apply. Falls back to
    | 2048 when this key is absent.
    |
    | `import_fallback_encoding` is the encoding assumed for a CSV file that is
    | not valid UTF-8, as saved by Excel's plain "CSV" format. Any name listed by
    | mb_list_encodings() works. Falls back to `Windows-1254` (Turkish) when this
    | key is absent.
    |
    */

    'datatable' => [
        'default_per_page' => (int) env('STARTER_KIT_DATATABLE_PER_PAGE', 10),
        'max_per_page' => (int) env('STARTER_KIT_DATATABLE_MAX_PER_PAGE', 100),
        'export_max_rows' => (int) env('STARTER_KIT_DATATABLE_EXPORT_MAX_ROWS', 10000),
        'export_delimiter' => env('STARTER_KIT_DATATABLE_EXPORT_DELIMITER', ','),
        'export_queued_max_rows' => (int) env('STARTER_KIT_DATATABLE_EXPORT_QUEUED_MAX_ROWS', 100000),
        'export_disk' => env('STARTER_KIT_DATATABLE_EXPORT_DISK', 'local'),
        'export_retention_hours' => (int) env('STARTER_KIT_DATATABLE_EXPORT_RETENTION_HOURS', 24),
        'import_max_rows' => (int) env('STARTER_KIT_DATATABLE_IMPORT_MAX_ROWS', 1000),
        'import_max_kilobytes' => (int) env('STARTER_KIT_DATATABLE_IMPORT_MAX_KILOBYTES', 2048),
        'import_fallback_encoding' => env('STARTER_KIT_DATATABLE_IMPORT_FALLBACK_ENCODING', 'Windows-1254'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Application namespace
    |--------------------------------------------------------------------------
    |
    | The namespace used by the consumer application. Publish/install flows
    | rewrite `App\…` references in published stubs to this value when it is
    | not the default `App`. Leave as `App` to keep the historical behavior.
    |
    */

    'app_namespace' => env('STARTER_KIT_APP_NAMESPACE', 'App'),

    /*
    |--------------------------------------------------------------------------
    | Eloquent strict mode
    |--------------------------------------------------------------------------
    |
    | When true (default), StarterKitServiceProvider enables Eloquent strict
    | mode (Model::shouldBeStrict) OUTSIDE production only — lazy-loading,
    | accessing a missing attribute and silently discarding a non-fillable
    | assignment all throw during local/staging/testing so bugs surface early,
    | while production traffic is never risked with a strictness 500.
    |
    | Set to false to opt out of this opinionated global mutation entirely
    | (e.g. when integrating a legacy schema that trips these guards).
    |
    */

    'strict_models' => env('STARTER_KIT_STRICT_MODELS', true),

    /*
    |--------------------------------------------------------------------------
    | Resource permission gating (CheckResourcePermission)
    |--------------------------------------------------------------------------
    |
    | The CheckResourcePermission middleware derives the required permission
    | from the route name (admin.users.index → users.read). When the resolved
    | permission is NOT seeded in the database the middleware is FAIL-CLOSED by
    | default: only `local` allows the request through (+ a logged warning);
    | every other environment — production, staging, uat, demo, testing —
    | denies it. This stops a forgotten permission row from silently exposing
    | an endpoint on a public non-production host.
    |
    | Two DIFFERENT failure axes live here — do not confuse them:
    |
    |   UNMAPPED   — a permission WAS derived from the route name, but no row
    |                with that name is seeded in the database.
    |   UNRESOLVED — NO permission could be derived at all: the route has no
    |                name, its name has fewer than two segments, or its action
    |                segment is not in the middleware's ACTION_ABILITY_MAP.
    |
    | `allow_unmapped` (env: STARTER_KIT_ALLOW_UNMAPPED_PERMISSIONS) covers the
    | first. Set it to true to restore the legacy behavior where ANY
    | non-production environment lets the unmapped permission through with a
    | warning. Production always denies regardless of this flag; local always
    | allows.
    |
    | `allow_unresolved` (env: STARTER_KIT_ALLOW_UNRESOLVED_ROUTES) covers the
    | second. Historically an unresolved route passed through in TOTAL SILENCE,
    | which is exactly how an ungated endpoint hides. With this flag true (the
    | shipped default) the request still passes but the middleware logs a
    | throttled warning naming the route, so the gap is visible. Set it to
    | false to deny instead.
    |
    | WHO GETS WHICH DEFAULT: `sk:install` seeds
    | STARTER_KIT_ALLOW_UNRESOLVED_ROUTES=false into a NEW project's .env, so a
    | fresh app is fail-closed from the first request. An app that sets nothing
    | falls through to CheckResourcePermission::ALLOW_UNRESOLVED_DEFAULT, which
    | is true.
    |
    | NO RELEASE FLIPS THAT CONSTANT ON A LIVE APP. A published copy of this
    | file predating the key lands on the same constant, so changing it would
    | alter authorization on a plain `composer update` for apps that edited
    | nothing. An existing install opts in itself: audit with
    | `php artisan sk:doctor --only=unresolved-routes`, then set the env var
    | (or this key) to false.
    |
    | ASYMMETRY, deliberate: unlike `allow_unmapped`, `allow_unresolved` keeps
    | applying in production once flipped. An unmapped permission is a DATA gap
    | the operator fixes on the host by seeding the row; an unresolved route is
    | a STRUCTURAL mismatch between the route table and the ability map, fixable
    | only by renaming a route or shipping code. The escape hatch therefore has
    | to exist on the host where it breaks.
    |
    | `unrestricted_routes` lists route-name patterns (Str::is wildcards, e.g.
    | 'api.v1.auth.*') that are DELIBERATELY permission-free: they pass with no
    | warning and are never denied. This is the supported way to declare intent.
    | Two limits worth knowing:
    |   - It is consulted ONLY on the UNRESOLVED axis. It can never disable the
    |     check for a route whose permission DOES resolve, so it cannot be used
    |     to bypass a real gate.
    |   - Keep the patterns TIGHT. A broad entry such as 'admin.*' exempts every
    |     unresolved admin route at once — including ones added later that you
    |     never reviewed — and permanently opts them out of the flip above.
    |     Prefer listing endpoints, not trees.
    |
    */

    'permissions' => [
        'allow_unmapped' => (bool) env('STARTER_KIT_ALLOW_UNMAPPED_PERMISSIONS', false),

        'allow_unresolved' => (bool) env(
            'STARTER_KIT_ALLOW_UNRESOLVED_ROUTES',
            CheckResourcePermission::ALLOW_UNRESOLVED_DEFAULT,
        ),

        'unrestricted_routes' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Passport OAuth2 configuration
    |--------------------------------------------------------------------------
    |
    | Token lifetimes and optional scope definitions. Scopes are opt-in:
    | leave empty to keep Passport's defaults (a single implicit scope).
    | When populated, StarterKitServiceProvider calls Passport::tokensCan()
    | at boot and Passport::setDefaultScope() with the configured default.
    |
    */

    'passport' => [
        // Auth provider backing the auto-registered `api` guard. The provider
        // is only synthesised when the consumer app has not already defined an
        // `api` guard, so a custom guard is never overridden. Point this at the
        // auth provider whose model is your Passport `HasApiTokens` user (the
        // key must exist under `auth.providers`).
        'provider' => env('STARTER_KIT_PASSPORT_PROVIDER', 'users'),

        // Access tokens are short-lived by default — leaked bearer tokens
        // should expire before they are abused. Prefer refresh tokens for
        // session longevity, not long access-token TTLs.
        'access_token_minutes' => (int) env('PASSPORT_TOKEN_MINUTES', 60),
        'refresh_token_days' => (int) env('PASSPORT_REFRESH_TOKEN_DAYS', 14),
        'personal_token_days' => (int) env('PASSPORT_PERSONAL_TOKEN_DAYS', 30),

        // Legacy keys kept for backward compatibility. If `access_token_days`
        // is set (non-null) it overrides `access_token_minutes`.
        'access_token_days' => env('PASSPORT_TOKEN_DAYS'),
        'personal_token_months' => env('PASSPORT_PERSONAL_TOKEN_MONTHS'),

        // POST /oauth/token/refresh gives a signed-in browser an API cookie
        // (`laravel_token`). It has no database row, so a logout or a password
        // reset cannot end it before it expires. The route answers 404 unless
        // your own frontend needs it.
        'cookie_refresh' => (bool) env('PASSPORT_COOKIE_REFRESH', false),

        // Default catalog of scopes. Enforcement is opt-in: attach
        // `middleware('scope:users.read')` (or similar) to API routes you
        // want to restrict. An empty default list grants no additional
        // scopes. Routes without a scope check still use their normal gates.
        'scopes' => [
            'users.read' => 'Read user data',
            'users.write' => 'Create and modify users',
            'files.read' => 'Read files and folders',
            'files.write' => 'Create, move, and delete files',
            'admin' => 'Full administrative access',
        ],

        'default_scopes' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    |
    | csp_extra_origins (SecurityHeaders middleware)
    | ----------------------------------------------
    | Extra origins appended to the img-src / media-src / connect-src CSP
    | directives, on top of the origins derived automatically from the
    | media-library disk and the public disk (a disk `url`, an s3 `endpoint`,
    | or plain-AWS region/bucket). Use full origins, e.g.:
    |
    |   'csp_extra_origins' => ['https://cdn.example.com'],
    |
    | ws:// and wss:// origins are accepted too. The Reverb socket is added on
    | its own while broadcasting uses Reverb; list it here only when browsers
    | reach it on another address than REVERB_HOST:REVERB_PORT.
    |
    | csp_nonce (SecurityHeaders middleware, env: STARTER_KIT_CSP_NONCE)
    | ------------------------------------------------------------------
    | Switches script-src from `'unsafe-inline'` to a per-request
    | `'nonce-<random>'`, so an injected inline <script> no longer executes.
    | The middleware generates the nonce through `Vite::useCspNonce()` BEFORE
    | the response is rendered, and the view prints it on the one inline script
    | the kit ships (the FOUC-killer theme script in `resources/views/
    | app.blade.php`).
    |
    | OPT-IN, default false, ON PURPOSE — this is the one flag here whose
    | stricter setting can break a working install. A browser IGNORES
    | `'unsafe-inline'` the moment a nonce appears in script-src, so an app
    | whose PUBLISHED `app.blade.php` predates the nonce attribute loses that
    | theme script outright the second this flag flips: no error, no blocked
    | request, just a panel that opens in the wrong theme and flashes on every
    | load.
    |
    | WHO GETS WHICH VALUE — same mechanism as `permissions.allow_unresolved`
    | above: `sk:install` seeds STARTER_KIT_CSP_NONCE=true into the `.env` of a
    | NEW project (whose freshly published Blade carries the attribute) through
    | its FIRST_INSTALL_ONLY_ENV_KEYS list. Re-running `sk:install` on an
    | installed app skips the key, and `sk:update` / `sk:upgrade` never write
    | `.env` at all, so no existing install is flipped by an update. An app that
    | sets nothing lands on SecurityHeaders::CSP_NONCE_DEFAULT, which is false.
    |
    | Turning it on by hand is a two-step change: put
    | `nonce="{{ Vite::cspNonce() }}"` on that script tag in your published
    | `resources/views/app.blade.php` first, then set the env var. With the flag
    | off that attribute renders empty and is inert — a policy carrying no
    | nonce-source still honours 'unsafe-inline'. `style-src 'unsafe-inline'` is
    | unaffected either way — PrimeVue writes inline styles at runtime and
    | cannot be nonce'd.
    |
    | Active-account enforcement (EnsureUserIsActive middleware)
    | ----------------------------------------------------------
    | The login path already refuses a non-active account, but it cannot reach
    | a session that is ALREADY open. EnsureUserIsActive closes that window: an
    | account disabled mid-session is cut on its next request.
    |
    |   enforce_active_status  The kill switch. Set to false to disable the
    |                          middleware outright without touching
    |                          bootstrap/app.php.
    |
    |   active_status_denied   The ONLY statuses that terminate a session. The
    |                          middleware never infers "not active therefore
    |                          blocked" — an unknown value, and null, pass
    |                          through. The default holds exactly the two
    |                          non-active values the shipped `userStatus`
    |                          definition produces (see the DefinitionSeeder
    |                          stub); an install that uses its own vocabulary
    |                          adds it here, e.g.:
    |
    |                            'active_status_denied' => [
    |                                'inactive', 'banned', 'suspended',
    |                            ],
    |
    |                          Matching is case-insensitive and trimmed. An
    |                          EMPTY array blocks nothing — it is treated as a
    |                          deliberate opt-out, not as "use the default".
    |
    |   active_status_guards   Guards consulted for an authenticated user, in
    |                          order. A guard missing from `auth.guards` is
    |                          skipped silently, so leaving `api` listed on an
    |                          install without Passport costs nothing.
    |
    | STALE PUBLISHED CONFIG: mergeConfigFrom merges TOP-LEVEL keys only. A file
    | published before this release has no `security` key at all, so the vendor
    | block is inherited whole; but a file that carries a PARTIAL `security`
    | array replaces the vendor one for every nested key. The middleware
    | therefore falls back to class constants that reproduce these literals
    | exactly (SecurityHeaders::CSP_NONCE_DEFAULT, EnsureUserIsActive::
    | ENFORCE_DEFAULT / ::DENIED_DEFAULT / ::GUARDS_DEFAULT), so both
    | populations resolve the same values. Keep the two in sync — same
    | discipline as the `encryption` block below.
    |
    */

    'security' => [
        'csp_extra_origins' => [],

        'csp_nonce' => (bool) env('STARTER_KIT_CSP_NONCE', SecurityHeaders::CSP_NONCE_DEFAULT),

        'enforce_active_status' => true,

        'active_status_denied' => ['inactive', 'banned'],

        'active_status_guards' => ['web', 'api'],
    ],

    /*
    |--------------------------------------------------------------------------
    | User impersonation ("log in as user")
    |--------------------------------------------------------------------------
    |
    | Lets an authorised operator see the panel through another user's eyes
    | and return to their own account in one click. OPT-IN, default false: with
    | `enabled` off the start endpoint answers 404, exactly as if the feature
    | did not exist (env: STARTER_KIT_IMPERSONATION_ENABLED).
    |
    |   enabled  Master switch. Only a boolean-true value (true, 1, "true",
    |            "on", "yes") turns it on; anything else keeps it off.
    |
    |   roles    Role NAMES whose holders may start an impersonation. A user
    |            who is already impersonating can never start a second one.
    |            Every role outside system_admin is additionally bound by the
    |            role hierarchy: each of the target's roles must sit strictly
    |            BELOW the actor's highest role (larger `sort_order`), so an
    |            equal-rank peer is refused. A system_admin target is always
    |            refused, and so is one whose status is in
    |            `security.active_status_denied`. An EMPTY array lets nobody
    |            impersonate.
    |
    | Start and stop are written to the `audit` activity log
    | (`impersonation.start` / `impersonation.stop`).
    |
    | STALE PUBLISHED CONFIG: same shallow-merge caveat as the `security` block
    | above. The reader falls back to CanImpersonateQuery::ENABLED_DEFAULT /
    | ::ROLES_DEFAULT, which reproduce these literals exactly — keep the two in
    | sync.
    |
    */

    'impersonation' => [
        // filter_var, not (bool): `off`, `no` or a typo must stay disabled (fail closed).
        'enabled' => filter_var(env('STARTER_KIT_IMPERSONATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        'roles' => ['system_admin'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Data encryption (DataEncrypterFactory, DataCrypt)
    |--------------------------------------------------------------------------
    |
    | The kit encrypts sensitive `settings.value` rows (mail password, storage
    | secrets, Turnstile secret, API tokens) plus the Fortify 2FA secret and
    | recovery codes. Historically ALL of that rode on APP_KEY, which means one
    | `php artisan key:generate` during a server migration makes every one of
    | those values permanently unreadable — and silently, because
    | SettingService swallows the decrypt failure and returns null.
    |
    | DATA_ENCRYPTION_KEY decouples that data from APP_KEY. It is OPT-IN: leave
    | it blank and the primary key stays APP_KEY, behaviourally identical to
    | today. `php artisan encryption:key` adopts a dedicated key on an existing
    | install. See docs/encryption.md and docs/server-migration-runbook.md.
    |
    | KEY RESOLUTION CONTRACT — implemented by DataEncrypterFactory, locked by
    | tests/Feature/Encryption and tests/Feature/BackwardCompat:
    |
    |   DATA_ENCRYPTION_KEY blank -> primary = APP_KEY
    |                                chain   = DATA_ENCRYPTION_PREVIOUS_KEYS
    |   DATA_ENCRYPTION_KEY set   -> primary = DATA_ENCRYPTION_KEY
    |                                chain   = DATA_ENCRYPTION_PREVIOUS_KEYS,
    |                                          then APP_KEY LAST
    |
    | APP_KEY is appended to the read chain whenever it differs from the
    | primary, so every row written before adoption keeps decrypting with no
    | command run at all. Laravel's own APP_PREVIOUS_KEYS list rides along for
    | the same reason: every encrypted setting and every Fortify 2FA column used
    | to be read through the framework's `encrypter` binding, which honours it,
    | so an install part-way through an APP_KEY rotation would otherwise lose
    | those rows the moment it upgraded. The chain is ordered, empties are dropped and
    | duplicates are removed. A malformed key is NEVER skipped silently — it
    | throws and names the offending env var, because a silently skipped key
    | during rotation looks exactly like data loss and pushes an operator into
    | causing the real thing by clearing DATA_ENCRYPTION_PREVIOUS_KEYS.
    |
    | `cipher` deliberately has NO literal default here. Left null the factory
    | falls back to `app.cipher`, then to DataEncrypterFactory::DEFAULT_CIPHER.
    | Two reasons, both about not breaking a live app:
    |   - An app that changed `app.cipher` (e.g. AES-128-CBC with a 16-byte
    |     APP_KEY) would otherwise get a 256-bit cipher forced onto its 128-bit
    |     APP_KEY and throw on every encrypted read.
    |   - mergeConfigFrom is a SHALLOW merge, so an app whose published copy of
    |     this file predates this block hides the whole `encryption` array and
    |     reads null for every key below. A literal default here would make
    |     those two populations resolve DIFFERENT ciphers. Every factory read
    |     is null-safe for exactly that reason — do not add a literal default
    |     the null path cannot reproduce (same discipline as
    |     CheckResourcePermission::ALLOW_UNRESOLVED_DEFAULT above).
    |
    | When BOTH ciphers are set they must agree. APP_KEY always closes the
    | read chain and one cipher serves the whole chain, so the factory refuses
    | a DATA_ENCRYPTION_CIPHER that differs from `app.cipher` instead of
    | decrypting APP_KEY-written rows with the wrong algorithm.
    |
    */

    'encryption' => [
        'key' => env('DATA_ENCRYPTION_KEY'),
        'previous_keys' => env('DATA_ENCRYPTION_PREVIOUS_KEYS'),
        'cipher' => env('DATA_ENCRYPTION_CIPHER'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Personal data in logs
    |--------------------------------------------------------------------------
    |
    | Masks personal data before it reaches a log file or an activity-log row.
    | Env: STARTER_KIT_LOG_MASKING. `sk:install` seeds it as true for a NEW
    | project only; a masked value cannot be recovered, so an installed app
    | opts in by itself.
    |
    |   partial  Part of the value stays: "Ay***", "***67", "a***@example.com".
    |   full     Nothing of the value is written, only "***".
    |   except   Never masked, although a name above matches.
    |
    | Names are snake_case and also match as a suffix: `phone` covers
    | `customer_phone` and `customerPhone`. Credentials (`password`, `*_token`,
    | `*_secret`) are always treated as `full`.
    |
    | Free text is only searched for email addresses. See docs/logs.md.
    |
    */

    'log_masking' => [
        'enabled' => (bool) env('STARTER_KIT_LOG_MASKING', PersonalDataMasker::ENABLED_DEFAULT),
        'partial' => PersonalDataMasker::PARTIAL,
        'full' => PersonalDataMasker::FULL,
        'except' => PersonalDataMasker::EXCEPT,
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage migration
    |--------------------------------------------------------------------------
    |
    | `rclone` is the rclone binary (a name or an absolute path) used to copy
    | files to a bucket in parallel. When it is not installed, or this is
    | false, the built-in copy is used. See docs/storage-migration.md.
    |
    */

    'storage_migration' => [
        'rclone' => env('STARTER_KIT_RCLONE_BINARY', 'rclone'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Outgoing webhooks
    |--------------------------------------------------------------------------
    |
    |   backoff              Seconds to wait before each retry; the number of
    |                        entries is the number of retries. The env value is
    |                        a comma-separated list, an empty one means no retry.
    |   timeout              Seconds an endpoint has to answer.
    |   retention_days       Age at which `webhooks:purge` deletes a delivery,
    |                        at least 1.
    |   queue                Queue the deliveries run on; null is the default one.
    |   allow_private_hosts  Lets an endpoint point at a private, local or
    |                        reserved address, and at plain http. Off by default:
    |                        it opens the internal network to whoever may edit
    |                        endpoints.
    |
    | Every reader repeats these defaults, so a published copy of this file
    | without the block behaves the same.
    |
    */

    'webhooks' => [
        'backoff' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('STARTER_KIT_WEBHOOK_BACKOFF', '60,300,1800,7200,21600')),
        ))),
        'timeout' => (int) env('STARTER_KIT_WEBHOOK_TIMEOUT', 15),
        'retention_days' => (int) env('STARTER_KIT_WEBHOOK_RETENTION_DAYS', 30),
        'queue' => env('STARTER_KIT_WEBHOOK_QUEUE'),
        // filter_var, not (bool): `off`, `no` or a typo must stay disabled (fail closed).
        'allow_private_hosts' => filter_var(env('STARTER_KIT_WEBHOOK_ALLOW_PRIVATE_HOSTS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups from the panel
    |--------------------------------------------------------------------------
    |
    | Settings > Backups runs the `backup:run` command of spatie/laravel-backup
    | on the queue. What is backed up, and where to, is set in config/backup.php.
    |
    |   timeout  Seconds a backup may take. One that takes longer is stopped and
    |            counts as failed. The lock shared with a scheduled
    |            `backup:run --isolated` lasts one hour: above 3600, keep the
    |            schedule away from the time a panel backup may run.
    |   queue    Queue the backup runs on; null is the default one. The worker
    |            takes no other job meanwhile, so a long backup deserves its own.
    |
    | Every reader repeats these defaults, so a published copy of this file
    | without the block behaves the same.
    |
    */

    'backups' => [
        'timeout' => (int) env('STARTER_KIT_BACKUP_TIMEOUT', 3600),
        'queue' => env('STARTER_KIT_BACKUP_QUEUE'),
    ],

];
