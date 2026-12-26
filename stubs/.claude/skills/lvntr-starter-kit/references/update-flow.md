# Updating the kit safely (`sk:update` flow)

> Reference detail for the `lvntr-starter-kit` skill — read on demand.

The kit tracks every published file in `storage/starter-kit/hashes.json`
(format v2). On `sk:update`:

1. **Hash-tracked files** (the published scaffold): if your file's hash still
   matches what the kit shipped, `sk:update` overwrites it with the new
   version. If not (you customized it), it is **skipped and reported**.

2. **SAFE_UPDATE paths** go through the same hash guard: refreshed only while
   your copy is unmodified (or with `--force`); an edited copy is preserved
   and reported separately, an untracked one is prompted for. The list is
   intentionally tiny:
   - `app/Enums/PermissionEnum.php` — keeps it in sync with the package's
     permission constants. Prefer not to hand-edit it so it keeps updating.

3. **NEVER_UPDATE paths** are installed once and never overwritten:
   - `config/permission-resources.php` (your resource matrix)
   - `config/settings.php` (your `sensitive_keys` list)
   - `package.json` — never copied over; it is **merged** instead.
     `dependencies`, `devDependencies` and `scripts` are unioned: your own
     entries (and their order) stay, the kit's own entries take the kit's
     current value. `sk:install` merges an existing `package.json` the same
     way, and `sk:update --dry-run` reports the merge without writing.
   - `app/Providers/DomainServiceProvider.php` and `bootstrap/providers.php` —
     the installer edits both after publishing (provider registration,
     `sk:eject`'s `Event::listen` bindings), so they are install-owned; a
     copy would drop those lines even with `--force`.

4. **Vendor-resident paths** (domain runtimes, kit middleware, helpers,
   `ApiExceptionHandler`, FileManager HTTP layer, …) are **not copied at
   all** — they run from the vendor package. If an old app copy exists it is
   only *reported* (never auto-deleted), and that app copy keeps winning via
   the alias-skip invariant. Exception: the six kit migration app copies are
   force-deleted (safe — their basenames are already in the `migrations`
   table).

5. **Skipped-at-install paths** (`--without-ai-skill`) are recorded with a
   `__skipped__` sentinel and never re-added by update. On `sk:update` the same
   flag only skips regenerating the `.codex/skills` mirror; the `.claude/skills`
   files are hash-tracked like any other.

6. **Run `--dry-run` first.** Use `--force` only if your customizations are
   safe to lose — it ignores the registry and overwrites everything tracked.
   The run also lists ejected files that differ from the package version: they
   are never updated, so port the changes you want by hand.

7. **Migrations:** `sk:update` offers `migrate` whenever a migration is
   pending — a stub migration it just copied, or a kit migration auto-loaded
   from `vendor/` that is not in the `migrations` table yet. Declined (or a
   non-interactive run that skipped it)? Run `php artisan migrate`: a kit
   page whose table is missing answers with a 500.

8. **After update:** re-run `npm install && npm run build`; read
   `vendor/lvntr/laravel-starter-kit/CHANGELOG.md` (every entry newer than
   the version you came from — `composer show lvntr/laravel-starter-kit`
   prints the installed one) and `vendor/lvntr/laravel-starter-kit/docs/UPGRADE.md`
   for breaking notes and hand-applied steps (e.g. the v13.5.11 → v13.6.0
   theme-tree migration). Both ship inside the package. If a kit dependency's version
   moved and `npm install` fails with `ERESOLVE`, `sk:update` prints the
   recovery: `rm -rf node_modules package-lock.json && npm install && npm run build`.

## Before `sk:update` — the Composer step

```bash
composer sk-update        # = composer update lvntr/laravel-starter-kit lvntr/api-dock -W -m, then php artisan sk:update
# or, when the app's composer.json has no sk-update script yet:
composer update lvntr/laravel-starter-kit -W
```

If `sk:update` or `sk:doctor` says Composer kept the kit at an older
release, run `composer why-not lvntr/laravel-starter-kit <version>` — it names
the package holding the kit back.

**Keep the `-W`.** Without it Composer leaves the kit's own dependencies at
their locked versions; when a new kit release needs a newer one it quietly
installs the newest kit that still fits the old lock instead of failing — the
app looks updated but is stuck on an older kit.

**Never `composer require` a kit dependency yourself** (e.g.
`lvntr/api-dock`) — the kit already requires it, and a constraint of your own
can block a later kit release that needs another version. If the app's
`composer.json` already lists one:

```bash
composer remove lvntr/api-dock --no-update
composer update lvntr/laravel-starter-kit -W
```

`php artisan sk:doctor` flags both cases (missing or root-pinned kit
dependency) under **Kit Dependencies**; `sk:update` also warns and, in an
interactive terminal, offers to run the update (`-W -m`: packages other than
the kit and `lvntr/api-dock` move only when the new kit release needs them).

To customize something that runs from vendor: **publish it** (`sk:publish` —
components, composables, plugins, lang, config, helpers…) or **eject the
domain** (`sk:eject {Domain}`) and edit the app copy. Never edit vendor files
in place.
