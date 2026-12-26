# Command reference

> Reference detail for the `lvntr-starter-kit` skill — read on demand.

### Lifecycle

```bash
php artisan sk:install                # one-time setup (interactive) — FIRST INSTALL ONLY
php artisan sk:install --adopt        # already installed, registry lost: rebuild hashes.json ONLY
php artisan sk:install --adopt --dry-run   # preview the registry it would write
php artisan sk:install --force        # overwrite everything AND bypass the already-installed stop
php artisan sk:install --resume       # resume an interrupted install (checkpointed per step)
php artisan sk:install --without-eject     # keep User/Role runtime in vendor (skip default eject)
php artisan sk:install --without-ai-skill  # skip publishing the AI skills (.claude/skills + .codex/skills)
php artisan sk:install --modules=telescope --modules=pulse  # optional packages: telescope, pulse,
                                      # horizon, sentry, reverb, backup, socialite (prompted in a TTY when omitted; best-effort)

composer update lvntr/laravel-starter-kit -W   # ALWAYS before sk:update — keep the -W
php artisan sk:update                 # upgrade kit files; preserves your customizations
php artisan sk:update --dry-run       # preview what would change  ← ALWAYS first
php artisan sk:update --force         # ignore hash registry; overwrite everything
php artisan sk:update --without-ai-skill  # skip only the .codex/skills mirror; .claude copies still update
php artisan sk:update --dry-run --report=<path>   # also write the run summary as JSON

php artisan sk:upgrade                # only for projects upgrading Laravel 12 → 13 (asserts PHP 8.4)
                                      # --force skips prompts, --skip-build skips npm install/build
```

Why `-W` and why never `composer require` a kit dependency such as
`lvntr/api-dock` yourself → `update-flow.md`.

**`sk:install` is a first-install command, not a repair tool.** It runs a
fail-closed detection pass before the banner (kit schema tables + install-only
paths) and STOPS before writing anything if the kit is already there without a
matching `storage/starter-kit/hashes.json`. To change an installed app use
`sk:update` or `sk:publish --tag=<area>`; to recover a lost registry use
`--adopt`. An existing `.env` is merged, never overwritten. A failed mandatory
step (publish / migrations / seeders / permissions / Passport keys / encryption
keys) aborts the run, withholds the registry, keeps the checkpoint for
`--resume` and exits non-zero; frontend steps only warn.

When the database already holds tables the migration step asks how to proceed.
`Run pending migrations only` is the default and the only option a
non-interactive session gets. The `migrate:fresh` branch is withheld entirely on
a production-like `APP_ENV`, with `APP_DEBUG` off, without a TTY, or when any
table already holds rows — and when offered it requires the database name (or
the word `fresh`) TYPED at a prompt; anything else falls back to `migrate`.

### Health check

```bash
php artisan sk:doctor                 # environment/config/queue/schedule/dependency checks
php artisan sk:doctor --json          # machine-readable output (used by the admin UI)
php artisan sk:doctor --only=database-connection,redis-connection
```

A selector is the check's class name without `Check`, hyphenated
(`QueueWorkerCheck` = `queue-worker`); an unknown one runs nothing and still
exits 0. Useful ones: `unresolved-routes`, `permission-matrix`, `failed-jobs`,
`backup-status`, `definition-seeder`, `data-encryption-key`.

The **Kit Dependencies** check (`missing-kit-dependencies`) warns when a kit
dependency is missing or pinned in the app's own `composer.json` — the usual
reason an app is stuck on an older kit release.

### Domain scaffolding

```bash
# Interactive wizard — prompts for fields, layers, soft-deletes, vue mode
php artisan make:sk-domain Product

# Non-interactive (CI/scripting)
php artisan make:sk-domain Product \
    --fields="name:string,price:decimal,status:string" \
    --id-type=ulid \
    --admin --api --events \
    --soft-deletes \
    --vue=full --vue-fields

# Opt-in extras: Policy, Factory, Seeder, Pest test, permission entry, Eloquent relations
php artisan make:sk-domain Product --with=policy,factory,seeder,test,permissions
                                                                # (each also as a flag: --with-policy, --with-factory, …)
php artisan make:sk-domain Product --with-permissions          # register in config/permission-resources.php
php artisan make:sk-domain Product --no-api --no-events --no-soft-deletes   # --no-* negations
                                                                # (aliases: make:domain, sk-make:domain)
php artisan make:sk-domain Product --with-relations            # interactive relation wizard
php artisan make:sk-domain Product --relations="belongsTo:User,hasMany:Comment"   # generate the related module first

# Translatable text and file uploads
php artisan make:sk-domain Product --fields="title:translatable,gallery:media"

# CSV export (needs --admin --vue=full; implies --with-permissions; same as --with=export)
php artisan make:sk-domain Product --admin --vue=full --with-export

# Preview: list the files, write nothing (-v prints contents)
php artisan make:sk-domain Product --dry-run

# Parse fields from an existing migration instead of typing them
php artisan make:sk-domain Product --from-migration=2026_03_21_create_products_table.php

# Or read them from an existing table (no migration; needs id + created_at/updated_at)
php artisan make:sk-domain Product --from-table=products

# Reverse it (also strips route entries and provider registrations)
php artisan remove:sk-domain Product                            # --force: no confirmation (aliases:
                                                                # remove:domain, sk-remove:domain)
```

### Ejecting vendor domains (`sk:eject`)

Kit domain runtimes live in the vendor package and resolve through `class_alias`;
a local copy in `app/` always wins. To take full, project-owned control of a domain:

```bash
php artisan sk:eject User             # copy vendor domain into app/Domain/User + rewrite namespace
php artisan sk:eject Role --dry-run   # print the copy/rewrite/injection plan, write nothing
php artisan sk:eject Setting --no-vue # backend only; leave Vue pages untouched
php artisan sk:eject Media --force    # overwrite existing app files (backend + Vue pages)
```

Ejectable domains: `User`, `Role`, `Setting`, `ActivityLog`, `ApiClient`,
`SystemHealth`, `ContentLanguage`, `Definitions`, `MediaUpload`, `ApiRoute`,
`Logs`, `Files`, `Session`, `Media`.

**Trade-off:** an ejected domain no longer receives upstream fixes via
`composer update`. Fresh installs auto-eject `User` and `Role` (opt out with
`sk:install --without-eject`).

### Data encryption (`DATA_ENCRYPTION_KEY`)

Sensitive `settings.value` rows (mail password, storage secrets, Turnstile
secret, API tokens), webhook secrets and the Fortify 2FA secret / recovery codes ride on
`DATA_ENCRYPTION_KEY`, independent of `APP_KEY`, so a `php artisan key:generate`
no longer makes them unreadable. Adoption is opt-in; an install that runs none of
this keeps working byte-for-byte.

```bash
php artisan encryption:health          # read-only: which key each value needs
php artisan encryption:health --json   # machine-readable
php artisan encryption:key             # generate a new key, preserve the old one in
                                       # DATA_ENCRYPTION_PREVIOUS_KEYS (writes .env)
php artisan encryption:key --show      # print a candidate key, write nothing
                                       # (--force: production-looking env; --allow-acl-loss:
                                       #  rotate even when .env's ACL cannot be carried over)
php artisan encryption:rekey --dry-run # attempt every decrypt, write nothing  ← ALWAYS first
php artisan encryption:rekey           # re-encrypt rows onto the primary key (maintenance window)
php artisan encryption:rekey --only=settings,two-factor,webhooks --chunk=200   # chunk max 2000
```

**Order matters.** `encryption:key` → `php artisan config:clear` (if config is
cached) → `encryption:rekey` → `encryption:health`. Never clear
`DATA_ENCRYPTION_PREVIOUS_KEYS` until health reports `safe-to-clear`.

Health verdicts / exit codes: `safe-to-clear` 0 · `rekey-required` 1 ·
`not-covered` 1 (a surface is served by an encrypter the kit did not build, or
the `starter-kit.encryption` config block is absent) · `incomplete` 1 (a surface
could not be fully scanned, or a cached config no longer matches `.env`) ·
`unreadable` 2 · `key-error` 2. The verdict only ever downgrades.

`encryption:key` aborts before generating anything when the **process
environment** overrides one of these keys (directly, or via a variable an
interpolated `.env` value references) — the file must be the authority.
`encryption:rekey` refuses before reading a row when a selected surface is
unvouched. `encryption:key` and `encryption:rekey` share a cache lock and cannot
run at the same time.

### Activity-log secret cleanup

```bash
php artisan sk:redact-activity-secrets --dry-run   # report what would be redacted
php artisan sk:redact-activity-secrets             # strip password hashes / credentials from
                                                   # existing activity_log rows (IRREVERSIBLE —
                                                   # back up first; --all, --chunk=N max 5000)
```

### Permissions

```bash
php artisan sk:seed-permissions           # sync roles + permissions after editing
                                          # config/permission-resources.php
php artisan sk:seed-permissions --fresh   # reset EVERY role's permissions to match the
                                          # config exactly — grants made in the UI are lost
```

### API documentation (`lvntr/api-dock`)

The `/api-dock` panel serves an OpenAPI document generated from your routes —
this is the spec source for a Postman/Apidog import, not a hand-maintained
file.

```bash
php artisan api-dock:sync              # regenerate the OpenAPI doc, diff vs the stored
                                        # snapshot, report breaking/additive/cosmetic changes
php artisan api-dock:sync --check      # CI gate: exit 1 on breaking changes or a missing/empty
                                        # snapshot; writes no snapshot
php artisan api-dock:diff              # compare current doc vs snapshot, write nothing
php artisan api-dock:diff --json       # machine-readable diff
php artisan api-dock:audit             # report endpoints with weak docs (--strict: warnings fail too, --json)
php artisan api-dock:cache             # cache the document; part of `optimize`, dropped by `optimize:clear`
php artisan api-dock:clear             # drop it. A route change does this by itself; a changed
                                        # description, attribute or rule does not: clear or cache again
php artisan api-dock:export --openapi  # write the plain openapi.json (import this into
                                        # Postman/Apidog) to config('api-dock.ai.export_path')
                                        # (--output=<dir> overrides the directory)
php artisan api-dock:export --llms     # write llms.txt (AI-context digest)
php artisan api-dock:export --mcp      # write mcp-tools.json (MCP tool definitions)
php artisan api-dock:export --typescript  # write api-types.d.ts
php artisan api-dock:mcp-serve --read-only  # serve the API as MCP tools (GET/HEAD only; without
                                        # --read-only the tools can write)
php artisan api-dock:agent-guide       # install the API Dock authoring rules into this project's
                                        # agent instruction files (--file=<path>, --print)
php artisan apidog:sync                # push the document to Apidog / Postman with the credentials
php artisan postman:sync               # saved in Settings (same as the API Routes page buttons)
```

`audit`, `cache`, `clear`, `mcp-serve`, `export --typescript` and `--api=` need
api-dock 0.0.10 or later (`composer show lvntr/api-dock`). `--api=<name>` picks one
API when `config/api-dock.php` lists several under `apis`.
Opening `/api-dock` needs the `api-docs.read` permission. The 1.x panel is served
from the package, but a view published earlier (`resources/views/vendor/api-dock`)
hides it. If that view was never changed, delete it. If it was customized, do NOT
run `vendor:publish --tag=api-dock-views --force` right away: it overwrites the
changes without a backup. Compare it with
`vendor/lvntr/api-dock/resources/views/docs.blade.php`, move the changes over by
hand, and ask the user before you overwrite or delete it.

Annotate `App\Http\Controllers\Api\*` classes/methods with the six
`Lvntr\ApiDock\Attributes\*` attributes (`AiHint`, `AiPitfall`, `AiChangelog`,
`AiExample`, `AiTool`, `ApiFeature`) to add AI-facing metadata beyond what the
generated schema already says — see
https://laravel-starter-kit.net/docs/api-ai-metadata.

### Customization

```bash
# Publish optional assets — opens an interactive picker
php artisan sk:publish

# Or pass tags directly:
#   components | datatable | form | tabs | skeleton | ui
#   filemanager | composables | plugins | lang | config | helpers
php artisan sk:publish --tag=form --tag=datatable --force
```

Once you publish a component to `resources/js/components/Lvntr-Starter-Kit/`
(or a composable to `resources/js/composables/`), edit it freely — the local
copy overrides the vendor one, and `sk:update` skips it (the hash registry
detects your modifications).

### Day-to-day

```bash
php artisan site:install              # DESTRUCTIVE: migrate:fresh (drops ALL tables) + seed +
                                      # passport keys + admin. Local/dev only — blocked on
                                      # production-like envs; never suggest it on a DB with data
php artisan env:sync                  # propagate .env keys → .env.example, secrets left blank
                                      # (--reverse: list .env.example keys missing from .env)
php artisan wayfinder:generate --skip-actions  # regenerate @/routes after route changes (actions unused)
php artisan file-manager:purge-trash  # permanently delete expired file-manager trash
                                      # (--days=N, --chunk=N 1-5000 default 500; takes a cache
                                      #  lock, exits non-zero when an item was left behind)
composer dev                          # serve + queue + pail + vite (concurrent; Laravel's own script)
```

Scheduled by the package itself, so do not add them again (an entry of your own
replaces the kit's): `datatable:purge-exports` hourly, `webhooks:purge` daily. The
server still needs the `schedule:run` cron.

### Moving media to another disk

```bash
php artisan sk:storage-migrate --from=public --to=s3     # copy; rerun to resume (--chunk=100). New
                                      # uploads go to the target at once: also run queue:restart
php artisan sk:storage-migrate --verify=s3               # check every file on the target
php artisan sk:storage-purge-source --source=public --target=s3 --dry-run   # then without
                                      # --dry-run: DELETES the source copies; production also needs --force
```
