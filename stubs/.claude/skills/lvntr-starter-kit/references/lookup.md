# Where to look first

> Reference detail for the `lvntr-starter-kit` skill — read on demand.

`docs/<name>.md` below = `https://laravel-starter-kit.net/docs/<name>` (not shipped
in `vendor/`). If something is unclear, read in this order:

| Want to see | Look at |
|---|---|
| Action / DTO / Query patterns | `app/Domain/User/` (ejected on fresh installs — the reference domain) |
| Thin controller template | `app/Http/Controllers/Admin/UserController.php` |
| FormRequest pattern | `app/Http/Requests/Admin/User/StoreUserRequest.php` |
| Resource pattern | `app/Http/Resources/Admin/User/UserResource.php` |
| Event/Listener wiring (your domains) | `app/Providers/DomainServiceProvider.php` |
| Datatable query helper | `app/Http/Responses/DatatableQueryBuilder.php` (thin shim → vendor implementation) |
| Datatable CSV export | backend `->export('basename')` on route `<resource>.export` (permission `<resource>.export`); frontend `DB.table().exportable(can('x.export') ? x.export.url() : null)` |
| Datatable CSV import | action extends `BaseCsvImportAction`, `Lvntr\StarterKit\Facades\DatatableImports::register()`; `DB.table().importable(key)`; `docs/datatable.md` |
| Large CSV export on the queue | `Lvntr\StarterKit\Facades\DatatableExports::register()`; `.exportable(url, { queue: key })`; needs a worker |
| Datatable cell editing | `DB.column().editable()`; PATCH route named so no permission is derived, with `check.permission:<resource>.update`; `docs/datatable.md` |
| Saved table views in the account | `Lvntr\StarterKit\Facades\DatatableViews::register(key, permission)`; `DB.table().savedViews({ server: key })`; `/datatable-views/{key}`; share permission `saved-views.share` |
| Repeater / key-value form field | `FB.repeater().addFields(...)` / `FB.keyValue()` (`FormBuilder/core/builder.ts`, `RepeaterBuilder`) |
| Multi-step form | `FB.wizard().addSteps(FB.step('title.key').addFields(...))`, rendered by `<SkForm :config>` (`FormBuilder/core/builder.ts`, `WizardBuilder`); step rules belong in a FormRequest; `docs/formbuilder.md` |
| Command palette (Cmd/Ctrl+K) | `useCommandPalette`, `@lvntr/components/ui/SkCommandPalette.vue`, mounted in `resources/js/layouts/AdminLayout.vue` |
| Cmd+K record search | `Lvntr\StarterKit\Facades\GlobalSearch::register()` in a provider's `boot()`; `GET /admin/search?q=` (`global-search.query`); kit providers: users, roles; `docs/composables.md` |
| Tell another system about a change | `Lvntr\StarterKit\Facades\WebhookEvents::register()`; Settings → Webhooks; `docs/webhooks.md` |
| Read or save a setting | `App\Domain\Setting\SettingService` (`getValue('group.key', $default)`); secrets also in `config/settings.php` `sensitive_keys`; `docs/settings.md` |
| Select over a large table | `RemoteOptions::from()` on `<resource>.options` + `FB.select().remoteSearch()`; outside a form `@lvntr/components/ui/SkRemoteSelect.vue` |
| Passkeys, social login | Settings → Security; `@lvntr/components/ui/{SkSocialLogin,SkSocialAccounts}.vue`; `docs/auth.md` |
| Backups, failed jobs | `system_admin`; `docs/backups-and-failed-jobs.md` |
| Replace a module's routes | `routes/web/<name>-route.php`, names in `modules.md`; `docs/module-routes.md` |
| Why a route answers 403 | core skill §7; `php artisan sk:doctor --only=unresolved-routes`; `docs/roles-permissions.md` |
| Notification center (bell) | `useNotifications`, `@lvntr/components/ui/SkNotificationBell.vue` in `resources/js/layouts/components/AdminHeader.vue`; send with a `database` notification returning `{ title, body?, url?, icon?, severity?, download? }`; `php artisan migrate`; `docs/notifications.md` |
| Notification endpoints | `GET /notifications` (`notifications.list`), `GET /notifications/unread-count`, `POST /notifications/{id}/read`, `POST /notifications/read-all`; web+auth+verified, own notifications only; override file `routes/web/notification-route.php` |
| Notification preferences | `Lvntr\StarterKit\Facades\NotificationTypes::register()`; `SkNotificationPreferences` in Profile; `GET`/`PUT /notifications/preferences`; `docs/notifications.md` |
| Manage definitions in the panel | Settings → Definitions; seeder `database/seeders/_02_DefinitionSeeder.php` (`definitions()` = locked, `starters()` = customer-owned); `docs/definitions.md` |
| Announcement to all signed-in users | Settings → Announcement; shared Inertia prop `systemBanner` (`Domain\Setting\SystemBanner::current()`); `@lvntr/components/ui/SkSystemBanner.vue` in `resources/js/layouts/AdminLayout.vue`; `docs/settings.md` |
| Maintenance mode from the panel | Settings → Maintenance Mode (`system_admin`); runs `php artisan down` / `up`; routes `settings.maintenance.{show,enable,disable}`, override file `routes/web/maintenance-route.php`; own 503 page: `resources/views/errors/503.blade.php`; locked out: `php artisan up`; `docs/settings.md` |
| User impersonation (opt-in, off by default) | config `starter-kit.impersonation.enabled` (env `STARTER_KIT_IMPERSONATION_ENABLED`) and `starter-kit.impersonation.roles` (role names, default `system_admin`); routes `impersonation.start` (`POST /impersonation/{user}`) and `impersonation.leave` (`POST /impersonation/leave`), override file `routes/web/impersonation-route.php`; shared Inertia prop `impersonation`; banner `@lvntr/components/ui/SkImpersonationBanner.vue` in `AdminLayout.vue`; audit events `impersonation.start` / `impersonation.stop`; `docs/impersonation.md` |
| Bot protection (CAPTCHA) | one active provider: Cloudflare Turnstile or Google reCAPTCHA v2 checkbox — settings group `turnstile` (`enabled`, `provider`, `site_key`, `secret_key`), env `TURNSTILE_*` / `services.turnstile.*`; web forms only — the token is sent as `cf_turnstile_response`; the API auth endpoints are not CAPTCHA-gated (throttle only: login `throttle:api-login`, 5/min per IP and 3/min per e-mail; register and two-factor-challenge `throttle:5,1`), gate = middleware alias `turnstile` + the package `TurnstileRule`; widget `@lvntr/components/ui/TurnstileWidget.vue`; switching provider requires both new keys; `docs/settings.md`, `docs/auth.md` |
| Translatable / file fields in a new domain | `--fields="title:translatable,gallery:media"` |
| Domain with CSV export / preview only | `--with-export` (needs `--admin --vue=full`) / `--dry-run` |
| Domain from an existing table | `php artisan make:sk-domain Product --from-table=products` (no migration; not with `--from-migration`/`--fields`) |
| Move media files between storage providers | `php artisan sk:storage-migrate --from=<disk> --to=<disk>`, `--verify=<disk>`, then `sk:storage-purge-source --source=<disk> --target=<disk> --dry-run`; copies to a bucket in parallel when `rclone` is installed (env `STARTER_KIT_RCLONE_BINARY`); guide `docs/storage-migration.md` |
| Optional install modules | first install only: `sk:install --modules=telescope,pulse,horizon,sentry,reverb,backup,socialite`; in an installed app `composer require` the package itself; `reverb` needs `npm install --save-dev laravel-echo pusher-js @laravel/echo-vue`; `sk:doctor --only=backup-status` |
| ApiResponse / ApiException / `to_api()` | vendor: `Lvntr\StarterKit\Http\Responses\ApiResponse`, `src/sk-helpers.php` — read-only; `App\Http\Responses\ApiResponse` is an alias, `app/Exceptions/ApiException.php` a thin subclass. Your own helpers: `app/Helpers/custom.php` |
| Route file template | `routes/web/user-route.php` |
| Permission resource shape | `config/permission-resources.php` |
| Builder source (after `sk:publish`) | `resources/js/components/Lvntr-Starter-Kit/{FormBuilder,DatatableBuilder,TabBuilder}/core/` |
| Document an API endpoint for a model / add an AI hint | `Lvntr\ApiDock\Attributes\{AiHint,AiPitfall,AiChangelog,AiExample,AiTool,ApiFeature}` on the `App\Http\Controllers\Api\*` class/method — `docs/api-ai-metadata.md` |
| Composables (published local copies) | `resources/js/composables/` — otherwise they run from vendor (`sk:publish --tag=composables`) |
| Theme slots | `resources/css/theme/main/` (base) · `resources/css/theme/<name>/` (your theme, only the slots you override) |

If you need to peek inside the package itself, it's at
`vendor/lvntr/laravel-starter-kit/{src,stubs,config}` — read-only.

For external references (online docs, screenshots, full API tables):
**[laravel-starter-kit.net](https://laravel-starter-kit.net/)**.
