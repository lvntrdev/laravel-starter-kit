# Settings

The settings module centralizes operational configuration inside the admin panel.

## Sections

- `general` — app name, site display-timezone fallback, active interface languages, logo upload/remove, dashboard welcome message (optional WYSIWYG)
- `auth` — registration, email verification, password reset, two-factor availability, passkeys, social login providers, login throttle, and password policy (min length, expiry, complexity rules)
- `social_login` — Google, GitHub and Microsoft sign-in: on/off, client ID and secret per provider, and the Microsoft tenant. See [auth.md](./auth.md#social-login)
- `mail` — mailer, SMTP host/port, credentials, from address/name, hourly send limit (`send_limit`, `0` = none)
- `storage` — media disk selection and S3-compatible / AWS credentials
- `file_manager` — upload size, accepted MIME list, audio/video toggles
- `turnstile` — feature toggle, provider (`provider`: `turnstile` or `recaptcha`), site key, and secret key
- `system_banner` — the announcement shown to every signed-in user: text, type, start and end, closable or fixed. See [Announcement](#announcement)
- `api_integrations` — Postman and Apidog sync credentials; edited in a dialog on the API Routes page, not in a Settings tab
- `api_clients` — Passport OAuth2 client listing, creation, update, and delete
- `api_tokens` — Personal Access Token listing, revocation, and one-time token minting
- `definitions` — the lists used by forms and tables. See [definitions.md](./definitions.md)
- `webhooks` — outgoing webhook endpoints and their deliveries, for system admins. See [webhooks.md](./webhooks.md)
- `maintenance` — closes and opens the site, for system admins. See [Maintenance mode](#maintenance-mode)
- `backups`, `failed_jobs` — backups and failed queue jobs, for system admins. See [backups-and-failed-jobs.md](./backups-and-failed-jobs.md)
- `system_health` — `sk:doctor` results inside Settings for system admins

## Storage Model

Settings are stored in the database and resolved through the setting service layer.

Sensitive keys can be encrypted through `config/settings.php`.

Current examples:

- `mail.password`
- `storage.spaces_secret`
- `storage.aws_secret`
- `storage.hetzner_secret`
- `storage.r2_secret`
- `turnstile.secret_key`
- `postman.api_key`
- `apidog.access_token`
- `social_login.google_client_secret`
- `social_login.github_client_secret`
- `social_login.microsoft_client_secret`

Secret values are not exposed back to the frontend. The settings payload uses `*_is_set` booleans so the UI can show whether a value already exists without returning the raw secret string.

## Route Surface

The admin module exposes routes such as:

- `settings.index`
- `settings.update.general`
- `settings.update.auth` — needs the `system_admin` role to switch `two_factor` off, which erases it for every user
- `settings.update.mail` — needs the `system_admin` role; other users with `settings.update` see the form read-only. Changing or clearing the SMTP host asks for the mail password again
- `settings.update.storage` — partial update: only submitted keys are written (an empty secret keeps the stored one). The Storage tab saves each provider's credentials separately and activates a disk with `{ media_disk }` alone; the save is judged on the resulting values (submitted fields merged over the stored ones): a cloud disk cannot be activated without a bucket, key and secret (plus the region and/or endpoint its provider needs), the active disk's bucket or key cannot be cleared, and while a storage migration run is active the bucket, endpoint, region or key of a disk it uses cannot be changed. Every key except `media_disk` needs the `system_admin` role and a recently confirmed password; other users with `settings.update` see the provider forms read-only.
- `settings.update.fileManager`
- `settings.update.turnstile`
- `settings.social-login.save` — `PUT /settings/social-login`, needs `settings.update`
- `settings.update.postman` — `PUT /settings/postman`
- `settings.update.apidog` — `PUT /settings/apidog`
- `settings.testMail`
- `settings.upload.logo` — `POST settings/logo`
- `settings.delete.logo` — `DELETE settings/logo`
- `system-health.run` — `POST /system-health/run` from the **Settings → System Health** tab
- `settings.definitions.{list,add,reorder,save,remove}` — `/settings/definitions`, the **Definitions** tab. See [definitions.md](definitions.md)
- `settings.storage-migration.{status,start,verify}` — `/settings/storage-migration`, needs `settings.update`. See [storage-migration.md](storage-migration.md)
- `settings.webhooks.*`, `settings.backups.*`, `settings.failed-jobs.*` — `system_admin` only. See [webhooks.md](webhooks.md) and [backups-and-failed-jobs.md](backups-and-failed-jobs.md)
- `settings.system-banner.save` — `PUT /settings/system-banner`, the **Announcement** tab. Needs `settings.update`; override file `routes/web/system-banner-route.php`
- `settings.maintenance.{show,enable,disable}` — `GET`, `POST` and `DELETE /settings/maintenance`, the **Maintenance Mode** tab. `system_admin` only; override file `routes/web/maintenance-route.php`. See [Maintenance mode](#maintenance-mode)

## Runtime Notes

- `SettingsController@index` delivers the grouped settings payload plus timezone options and the configured language list
- the **General** timezone is the site fallback for users whose `users.timezone` is `null`; a user who explicitly selects a timezone overrides it. See [Timezones](timezone.md) for the full resolution chain
- write operations stay thin: FormRequest -> DTO -> Action
- secret fields in `mail`, `storage`, and `turnstile` return `null` plus `*_is_set` flags instead of the stored values
- submitting an empty secret field keeps the current stored or config-backed value
- logo upload/remove is intentionally handled as a small JSON side flow outside the main `SkForm`
- logo upload/remove now use the standard `ApiResponse` envelope
- disabling two-factor in the Auth tab shows a confirmation before the admin submits the change because it affects user security posture
- the Security tab is divided into four sub-tabs: **Authentication** (registration, email verification, password reset, two-factor, passkeys, login throttle), **Password Policy** (minimum length, expiry days, complexity toggles), **Bot Protection** (Cloudflare Turnstile or Google reCAPTCHA v2), and **Social login** (Google, GitHub, Microsoft)
- `auth.login_throttle = '0'` does **not** disable the Fortify login rate limiter — no admin setting is allowed to leave web login unthrottled. It swaps the strict `login` limiter for the more generous `login-relaxed` floor (defined in `stubs/app/Providers/FortifyServiceProvider.php`); default is `'1'` (strict limiter). This key only governs the **web** (Fortify) login — the API auth routes have their own fixed limits that this setting never touches; see [auth.md](auth.md#runtime-rules).
- password policy settings (`password_min_length`, `password_require_mixed_case`, `password_require_numbers`, `password_require_symbols`) are applied to every new password via `PasswordValidationRules`; existing passwords are never invalidated
- `auth.password_expiry_days > 0` enables the `EnsurePasswordNotExpired` middleware; users whose `password_changed_at` is older than the configured number of days are redirected to a dedicated, guest-style password-expired screen (route `password.expired`) until they update their password; setting `0` disables expiry
- password expiry exempt routes: the password-expired page (`password.expired`), logout, two-factor challenge, Fortify password endpoints — redirect loop is not possible
- `users.password_changed_at` is stamped on every password write (registration, reset, profile update, admin user create/update); existing users received a `now()` back-fill at migration time
- Turnstile settings drive the auth-form challenge behavior used by login, register, and forgot-password
- Bot protection supports two providers, one active at a time: Cloudflare Turnstile or Google reCAPTCHA v2 (checkbox). Choose it in Settings -> Security -> Bot Protection; the choice is stored as `turnstile.provider`
- What did not change: the request field is still `cf_turnstile_response`, the middleware alias is still `turnstile`, the on/off switch and key pair are still `services.turnstile.*` / `TURNSTILE_*`, and the component is still `TurnstileWidget`
- Bot protection covers the web login, register and forgot-password forms only. The API `auth/login` and `auth/register` endpoints are never CAPTCHA-gated: the package middleware skips routes in the `api` middleware group (including a `turnstile` alias left on older copies of `routes/api/public-api.php`), and they are protected by rate limits instead (login 5/min per IP plus 3/min per email, register 5/min per IP). API routes registered outside the `api` group are not exempt.
- Switching rule: changing the provider requires entering the new provider's site key and secret key. Env-only alternative: add `'provider' => 'recaptcha'` to the `turnstile` block of the app's own `config/services.php` (a stored setting wins over config)
- The CSP gains Google's reCAPTCHA origins only while reCAPTCHA is the active, enabled provider
- Existing installs: run `sk:update` first. An app that rewrote its own `app/Rules/TurnstileRule.php` or `app/Actions/Fortify/ValidateTurnstile.php` so that it no longer goes through the package rule keeps verifying against Cloudflare and rejects every login after a switch; restore the shipped versions before choosing reCAPTCHA
- API integration settings store Postman and Apidog sync credentials; secret fields are encrypted and use `*_is_set` flags like other secrets
- API client and token management are separate Settings tabs backed by Passport admin routes; newly created secrets/tokens are displayed once and then cannot be recovered
- System Health is rendered as a Settings tab and receives its report from `sk:doctor --json`
- `config:cache` (and `optimize`) never reads stored settings: the cached file holds the `.env`-backed values only, so no decrypted secret lands in `bootstrap/cache/config.php`. The stored settings are applied on every boot. A cache file written by an older version still contains them — run `php artisan config:cache` once after updating
- the active storage cannot be switched while a storage migration is running
- changing a password (profile screen, admin edit, API) revokes the account's OAuth tokens and ends its other sessions, like a password reset; deleting a user does the same. The session the user changes their own password from stays open
- test-mail failures are logged server-side and return a generic flash error instead of exposing raw SMTP exception details
- the **General** tab's `welcome_message` field is authored through `FB.editor()`; content is sanitised through `App\Support\HtmlSanitizer` on write (FormRequest `prepareForValidation` hook) and again on read (DashboardController defense-in-depth pass) before it renders on the admin dashboard
- `SettingService::setValue()` / `setGroup()` run keys listed in the `HTML_SAFE_KEYS` whitelist through `HtmlSanitizer::clean()` — FormRequest, tinker, scheduled commands and queued jobs all go through the same sanitizer, so non-sanitised HTML cannot be persisted via the normal setting API

## Announcement

**Settings > Announcement** shows one message under the admin header to every signed-in user. The login page does not show it.

- The text is plain, up to 500 characters, and appears as written: there is no translation per language.
- Users see a new or changed announcement the next time they open a page. A page left open does not change by itself, not even when the end time passes.
- Start and end are entered in the time of your device and stored in UTC. Blank means right away, and until you turn it off.
- A closed announcement stays closed in that browser for that user. Changing the text, the type or the times shows it again; switching it off and on does not.

The server sends it as the shared Inertia prop `systemBanner` (`{ version, message, severity, dismissible }` or `null`), and `SkSystemBanner` in `AdminLayout.vue` draws it. In PHP, `Lvntr\StarterKit\Domain\Setting\SystemBanner::current()` returns the same value.

## Maintenance mode

**Settings > Maintenance Mode** (`system_admin` only) closes the site and opens it again. It runs Laravel's own `php artisan down` and `php artisan up`, so the panel and the command line always agree.

- Starting maintenance asks for your password. Your browser stays in; everyone else gets a 503 answer, the API included. `/up` keeps answering 200.
- The tab shows an access link while maintenance is on. Whoever opens it can use the site for 12 hours, but still has to sign in. Your own access lasts 12 hours as well; open the link again after that. Ending maintenance makes the link useless.
- Everyone who is inside sees a fixed warning in place of the announcement.
- Queued jobs wait and run afterwards, unless a worker runs with `--force`. Scheduled tasks that fall into maintenance are skipped and do not run later, unless they use `evenInMaintenanceMode()`.
- **If you can no longer get in, run `php artisan up` on the server.**
- The default driver closes only the server that answered. With more than one server, set `APP_MAINTENANCE_DRIVER=cache` and point `APP_MAINTENANCE_STORE` to a cache store the servers share. With that driver, clearing the cache ends maintenance.
- A deploy script that runs `php artisan down` replaces the access link, and its `php artisan up` ends the maintenance you started in the panel.
- Visitors see Laravel's plain 503 page, which reloads every minute. For your own page, add `resources/views/errors/503.blade.php`.

Starting and ending from the panel are written to the audit log, without the link. Both are blocked while impersonating.

## Auth setting keys

The `auth` group exposes the following keys. Two default values are relevant for every installation:

- **Seeder (fresh install)** — the value written by `_03_SettingSeeder` during `sk:install`. Only applies to new installations; the seeder never overwrites an existing row.
- **Runtime fallback (key absent from DB)** — the value used by `SettingsDefaultsQuery::auth()` when the key does not exist in the database. This is what upgrading installations get before re-seeding. Fallbacks reflect the hardened baseline introduced in v13.6.0: `email_verification` and `two_factor` default to enabled (`'1'`) on the read path for installations that have never seeded those keys.

| Key | Type | Seeder (fresh install) | Runtime fallback (key absent) | Description |
|---|---|---|---|---|
| `registration` | boolean | `'1'` | `'1'` | Allow new users to self-register |
| `password_reset` | boolean | `'1'` | `'1'` | Allow email-based password reset |
| `email_verification` | boolean | `'0'` | `'1'` | Require email verification before login |
| `two_factor` | boolean | `'0'` | `'1'` | Enable two-factor authentication |
| `passkeys` | boolean | `'0'` | `'0'` | Allow sign-in with passkeys. The switch is shown only when your user model supports them |
| `login_throttle` | boolean | `'1'` | `'1'` | `'1'` = strict Fortify `login` limiter; `'0'` = relaxed `login-relaxed` floor (never fully disabled) |
| `password_min_length` | integer (string) | `'10'` | `10` | Minimum password length |
| `password_expiry_days` | integer (string) | `'0'` | `0` | Days before a password expires; `0` = no expiry |
| `password_require_mixed_case` | boolean | `'1'` | `'1'` | Require upper and lower case in passwords |
| `password_require_numbers` | boolean | `'1'` | `'1'` | Require at least one digit in passwords |
| `password_require_symbols` | boolean | `'1'` | `'1'` | Require at least one symbol in passwords |

All values are stored as strings in the database. The `SettingsDefaultsQuery::auth()` method casts them to the correct PHP types before they reach the frontend or enforcement layer.

## HTML-safe keys

Setting keys that hold rich-text content are listed in `SettingService::HTML_SAFE_KEYS`. Values written to these keys — through any path — are sanitised before hitting the database. Currently tracked:

- `general.welcome_message`

Add new entries when a future setting holds editor-authored HTML. See the [FormBuilder Editor field API](formbuilder.md#editor-field-api) for the frontend side.

## Best Practice

Keep editable operations in dedicated Actions and use request classes for validation. The settings UI should stay thin and reflect the service layer, not replace it.
