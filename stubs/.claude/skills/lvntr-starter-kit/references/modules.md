# Built-in modules

> Reference detail for the `lvntr-starter-kit` skill — read on demand.

You don't build these — you extend or configure them. Module runtimes live in
the vendor package; take project ownership of one with `sk:eject {Domain}`.

### File Manager

- Pluggable contexts (e.g. `users.avatar`, `products.gallery`) — register via
  the file manager service so uploads land in the right collection
- Disk-aware: local disk, Amazon S3, DigitalOcean Spaces, Hetzner Object
  Storage or Cloudflare R2 — pick the driver in Settings → Storage.
  Install/update inject the `do` (`DO_SPACES_*` env), `hetzner`
  (`HETZNER_S3_*` env) and `r2` (`R2_*` env, region defaults to `auto`) disks
  into `config/filesystems.php`
- Frontend page lives at `resources/js/pages/Admin/FileManager/` — uses
  Spatie MediaLibrary under the hood via the `HasMediaCollections` trait
- Trash retention: schedule `php artisan file-manager:purge-trash` (or pass
  `--days=N`) to permanently delete expired trash items
- Share links have create/revoke audit coverage on the activity log
- Issued share links are recorded in `file_manager_share_links` (hash +
  expiry + creator, never the URL). `GET /file-manager/share?media_id=` lists a
  file's live links (same `revoke-share-media` gate as revoke; 403 for an
  unknown file); the share modal's "Manage links" opens the drawer that
  revokes them (`useFileShare().listShares`)

### Activity & Audit Log

- Powered by `spatie/laravel-activitylog`; the kit sets its required config
  keys at runtime (`config/activitylog.php` is no longer published)
- Models log automatically when they use the `HasActivityLogging` trait
- A dedicated `audit` channel additionally records: role↔permission pivot
  changes, Settings changes (key names only — values are never logged),
  ApiClient/ApiToken create/revoke, share-link create/revoke, and
  ContentLanguage CRUD
- The activity logs panel at `/admin/activity-logs` is filterable / browsable

### Settings panel

- Groups defined in `config/settings.php` (general / auth / mail / storage /
  file-manager…). Add a key there and the UI renders the field automatically
- `sensitive_keys` in the same file are encrypted at rest and masked in logs;
  `sk:update` NEVER overwrites this file
- Backed by a settings table; values cached and accessed via `setting('key')`

### Definitions

- DB-backed enums shared between forms and tables. Two consumers:
  `FB.select().definitionOptions('key')` and
  `DB.column().tag('definition').tagKey('key')`
- Fetched once via `useDefinition()` and cached client-side; the server cache
  invalidates immediately on definition save/delete/restore
- Two kinds: system lists (`definitions()` in `_02_DefinitionSeeder`, `is_system`;
  the panel edits only label/color/icon) and customer lists (Settings →
  Definitions, or `starters()` in the seeder). Values the code compares belong in
  `definitions()`. See `docs/definitions.md`

### OAuth2 API (Laravel Passport)

- Personal access tokens, authorization code, client credentials, device flow
- Token TTLs configured in `config/starter-kit.php` under `passport.*`
- Optional scopes: populate `passport.scopes` then attach `middleware('scope:foo')`
  to API routes you want restricted
- Client secrets are single-reveal; ApiClient/ApiToken lifecycle is audit-logged

### Notification Center

- Topbar bell + panel over Laravel's database notifications (`notifications`
  table migration ships with the kit). Send with `$user->notify(...)`; the
  bell reads `data` keys `title`, `body?`, `url?`, `icon?`, `severity?`
- Vendor routes `notifications.list` / `unread-count` / `mark-read` /
  `mark-all-read`; client state via `useNotifications()`. See `docs/notifications.md`
- Live toast + badge: `connectNotifications(() => echo())` in `app.ts` and
  `broadcast` in the notification's `via()`
- Let users switch a type off (panel/mail) with `NotificationTypes::register(...)`
  in a provider's `boot()`; never register mandatory mail

### Command Palette

- Cmd/Ctrl+K (or the header search button) searches the admin menu, the
  Settings tabs the user may see and quick commands; lazy-loaded
- Extend it with `useCommandPalette()`. See `docs/composables.md`
- Record search: `GlobalSearch::register(key, permission, fn ($term, $user) => rows)`
  in a provider's `boot()`; the permission covers the type, so scope rows with `$user`

### User Impersonation (opt-in)

- Off by default: `STARTER_KIT_IMPERSONATION_ENABLED=true`, allowed roles in
  `starter-kit.impersonation.roles` (default `system_admin`)
- Rank-checked targets, credential routes blocked while impersonating, start/stop
  audited, banner with "return to my account". See `docs/impersonation.md`

### Theme system (v13.6.0+)

- Active theme selected by `VITE_SK_THEME` (`main` by default; `custom` for
  the opt-in override theme)
- CSS lives in a slot tree under `resources/css/theme/{main,custom}/` — every
  cascade layer (fonts, base, tokens, auth, per-component, utilities) is an
  individually overridable slot; an absent override falls back to the base
- `resources/js/theme/custom/preset.ts` can replace the PrimeVue preset
- `_active.css` is generated by the vendor `skTheme()` vite plugin — never
  edit it by hand
