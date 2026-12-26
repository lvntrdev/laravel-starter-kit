# Built-in modules

> Reference detail for the `lvntr-starter-kit` skill — read on demand.

You don't build these — you extend or configure them. Module runtimes live in
the vendor package; take project ownership of one with `sk:eject {Domain}`.
`docs/<name>.md` below = `https://laravel-starter-kit.net/docs/<name>`.

### Extending and overriding

- **Register, don't fork.** Webhook events, Cmd+K search, notification types and
  datatable exports / imports / saved views are opened to your own models through
  the `Lvntr\StarterKit\Facades\*` registries in `AppServiceProvider::boot()`.
  Signatures: `lvntr-kit-domain` → `references/api.md`, "Registries"
- **Module routes are vendor-mounted.** A file of yours at
  `routes/web/<name>-route.php` replaces that mount entirely. Names:
  `file-manager`, `sk-components`, `notification`, `impersonation`,
  `storage-migration`, `definition-management`, `webhook`, `failed-job`,
  `backup`, `maintenance`, `social-login`, `system-banner`, `global-search`,
  `datatable-export`, `datatable-import`, `datatable-view`. Never give your own
  resource file one of these names. See `docs/module-routes.md`

### File Manager

- A context is the model that owns the folder tree: `global`, `user`, or any
  model of yours in snake_case (`work_order` = `App\Models\WorkOrder`) or by morph
  alias. No registration needed: reads ask the model's policy for `view`, every
  change asks for `update`
- Only to deviate (own path, permission-based access):
  `app(App\Domain\FileManager\Support\ContextRegistry::class)->register('vehicle',
  ['model' => …, 'path' => …, 'resolve' => …, 'authorize' => …])` in a provider's
  `boot()`. `authorize` receives `read`, `create`, `update` or `delete`
- Disk-aware: local disk, Amazon S3, DigitalOcean Spaces, Hetzner Object
  Storage or Cloudflare R2 — pick the driver in Settings → Storage.
  Install/update inject the `do` (`DO_SPACES_*` env), `hetzner`
  (`HETZNER_S3_*` env) and `r2` (`R2_*` env, region defaults to `auto`) disks
  into `config/filesystems.php`
- The page is `Admin/Files/Index` (route `files.index`), rendered from vendor;
  embed `FileManager.vue` in your own pages. Files are Spatie MediaLibrary rows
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
- The activity logs panel at `/activity-logs` is filterable / browsable

### Settings panel

- Read and write through `App\Domain\Setting\SettingService` (there is no
  `setting()` helper): `getValue('group.key', $default)`,
  `setValue('group.key', $value)`, `getGroup('group')`,
  `setGroup('group', [...])`, `seedDefault('group', 'key', $value)` (writes only
  when missing). Values are cached; do not query the `settings` table directly
- A new key does not appear in the panel by itself: the tabs are Vue pages in the
  package. Build your own page over `SettingService`, or `sk:eject Setting`
- `config/settings.php` holds only `sensitive_keys` (`'group.key'`): encrypted at
  rest. List a new secret there BEFORE saving it.
  `sk:update` never overwrites this file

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
  bell reads `data` keys `title`, `body?`, `url?`, `icon?`, `severity?`,
  `download?` (`true` when `url` answers with a file)
- Vendor routes `notifications.list` / `unread-count` / `mark-read` /
  `mark-all-read`; client state via `useNotifications()`. See `docs/notifications.md`
- Live toast + badge: `connectNotifications(() => echo())` in `app.ts` and
  `broadcast` in the notification's `via()`
- Let users switch a type off (panel/mail) with `NotificationTypes::register(...)`;
  never register mandatory mail

### Command Palette

- Cmd/Ctrl+K (or the header search button) searches the admin menu, the
  Settings tabs the user may see and quick commands; lazy-loaded
- Open it from your own button with `useCommandPalette()`; the entries are the
  `items` of `SkCommandPalette` in `AdminLayout.vue`. See `docs/composables.md`
- Record search: `GlobalSearch::register(...)`; the permission covers the type, so
  scope rows with `$user`

### Webhooks

- Settings → Webhooks (`system_admin`): endpoints, secrets, delivery log, retry.
  Signed with the Standard Webhooks headers; built-in events `user.*` and `role.*`
  (`created`, `updated`, `deleted`)
- Add your event with `WebhookEvents::register(...)`; do not write your own HTTP
  delivery job. Sending needs a queue worker
- A private or local target is refused unless
  `STARTER_KIT_WEBHOOK_ALLOW_PRIVATE_HOSTS=true`; timeouts, retries and retention
  are in `starter-kit.webhooks`. See `docs/webhooks.md`

### Backups & failed jobs

- Settings → Backups needs `composer require spatie/laravel-backup` and a queue
  worker; Failed Jobs lists, retries and deletes. Both `system_admin`
  only. See `docs/backups-and-failed-jobs.md`

### Passkeys & social login (off by default)

- Both are switched on in Settings → Security. Social login needs
  `composer require laravel/socialite`, `php artisan migrate` and the provider's keys;
  `SkSocialLogin` / `SkSocialAccounts` draw the buttons. See `docs/auth.md`

### User Impersonation (opt-in)

- Off by default: `STARTER_KIT_IMPERSONATION_ENABLED=true`, allowed roles in
  `starter-kit.impersonation.roles` (default `system_admin`)
- Rank-checked targets, credential routes blocked while impersonating, start/stop
  audited, banner with "return to my account". See `docs/impersonation.md`

### Theme system (v13.6.0+)

- `main` and `aura` are built in and switched at runtime from Settings →
  Appearance, no rebuild
- A theme of your own is a folder, any name: `resources/css/theme/<name>/`. It
  mirrors the slots of `theme/main/` (fonts, base, tokens, auth, per-component,
  utilities) and holds only what you override; absent slots fall back to `main`
- `resources/js/theme/<name>/preset.ts` can replace the PrimeVue preset
- Your theme is chosen at build time: the panel's choice first, then
  `VITE_SK_THEME`, then `main`
- `_active.css` is generated by the vendor `skTheme()` vite plugin — never
  edit it by hand
