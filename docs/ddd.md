# DDD

This document explains the domain-first structure used by the starter kit. It is a DDD-style organization centered around domains instead of controllers.

## Goal

The main goal is to keep business rules out of large controllers and move them into predictable domain folders.

## Domain Structure

Typical structure after installation:

```text
app/Domain/
├── Auth/
├── Role/
│   └── BulkActions/
└── User/
    └── BulkActions/
```

Domains that are fully managed by the package and run from vendor are not scaffolded into `app/` on a fresh install. See [Vendor-resident domains](#vendor-resident-domains) below.

### Vendor-resident domains

The following domains have their **runtime layer** (Actions, DTOs, Queries, Events, Listeners, Services) inside the package (`src/Domain/`, `Lvntr\StarterKit\Domain\`). They are not copied into your app on install.

| Domain | Vendor namespace |
|---|---|
| `FileManager` | `Lvntr\StarterKit\Domain\FileManager\` |
| `Shared` | `Lvntr\StarterKit\Domain\Shared\` |
| `ActivityLog` | `Lvntr\StarterKit\Domain\ActivityLog\` |
| `Logs` | `Lvntr\StarterKit\Domain\Logs\` |
| `Session` | `Lvntr\StarterKit\Domain\Session\` |
| `Media` | `Lvntr\StarterKit\Domain\Media\` |
| `ApiClient` | `Lvntr\StarterKit\Domain\ApiClient\` |
| `ApiRoute` | `Lvntr\StarterKit\Domain\ApiRoute\` |
| `Role` | `Lvntr\StarterKit\Domain\Role\` |
| `Setting` | `Lvntr\StarterKit\Domain\Setting\` |
| `User` | `Lvntr\StarterKit\Domain\User\` |

**Import compatibility:** controllers and providers that use `App\Domain\<Module>\...` import paths continue to work — `StarterKitServiceProvider` registers `class_alias` entries that resolve them to the vendor namespace. A local `app/Domain/<Module>/` copy, if present, always takes precedence (the guard skips the alias when the file exists on disk).

**Surface ownership is split per module.** Models always stay app-owned (so policy discovery and route-model binding keep working). For **user-facing** modules (`User`, `Role`, Dashboard, Auth, Profile) the Controllers, FormRequests, Vue pages, and route files are scaffolded into your app. For **vendor-first behaviour** modules (Files, Logs, Activity Logs, API Routes, Settings, …) the entire HTTP + Vue surface runs from the package — only their Models live in `app/`; run `sk:eject <Module>` to take ownership. See the Module Ownership table in the [README](../README.md).

**Existing app copies:** if your project was installed before a domain moved to vendor, your existing `app/Domain/<Module>/` files are preserved and continue to work. Removing them is optional — see [UPGRADE.md](./UPGRADE.md) for reconcile steps.

Inside a domain you will usually see these layers:

- `Actions` for write operations and use-case orchestration
- `DTOs` for carrying validated data
- `Queries` for list and datatable query logic
- `Events` for domain events
- `Listeners` for side effects such as logging
- `Repositories` or `Contracts` when the domain needs abstraction

## Request Flow

Typical flow:

1. Controller receives the request.
2. Form Request validates it.
3. DTO normalizes the payload.
4. Action performs the business operation.
5. Event is fired if side effects are needed.
6. Listener reacts without bloating the controller.
7. Response returns through `to_api()` or an Inertia redirect.

## Rules Of Thumb

- keep controllers thin
- keep validation in Form Requests
- keep complex writes in Actions
- keep reusable list logic in Queries
- keep side effects in Listeners
- keep kit-level shared cross-domain code under `src/Domain/Shared`; use `app/Domain/Shared` only for project-owned or ejected code

## Why It Helps

- better readability in large admin projects
- easier testing of business operations
- safer refactoring over time
- less duplication between web and API controllers

## Related Commands

The domain structure is supported by scaffolding commands, but the command reference lives in [artisan-commands.md](./artisan-commands.md). This file exists specifically to keep DDD guidance separate from command documentation.

### `make:sk-domain` core flags

Beyond the domain name and `--fields=`, the wizard's layer/ID/Vue choices can all be passed non-interactively:

| Flag | What it does |
| --- | --- |
| `--fields="name:string,age:integer"` | Comma-separated `field:type` pairs. Available types: `string`, `integer`, `bigInteger`, `unsignedBigInteger`, `float`, `decimal`, `boolean`, `text`, `longText`, `json`, `date`, `dateTime`, `timestamp`, `translatable`, `media`. Omit to be prompted field-by-field. |
| `--id-type=id\|uuid\|ulid` | Primary key strategy. `id` (default) is an auto-increment bigint; `uuid`/`ulid` add the matching `HasUuids`/`HasUlids` concern and switch the migration's `id` column. Prompts interactively when omitted — skipped entirely with `--from-migration` (detected from the file). |
| `--api` / `--no-api` | Force-generate or force-skip the API controller + routes. Prompts (default: yes) when neither is passed. |
| `--admin` / `--no-admin` | Force-generate or force-skip the Admin controller + routes. Prompts (default: yes) when neither is passed. |
| `--events` / `--no-events` | Force-generate or force-skip the Created/Updated/Deleted events and their logging listeners. Prompts (default: yes) when neither is passed. |
| `--soft-deletes` / `--no-soft-deletes` | Force-enable or force-disable `SoftDeletes` on the model and migration. Prompts (default: yes) when neither is passed — skipped entirely with `--from-migration` (detected from the file). |
| `--vue=none\|empty\|full` | Vue page generation mode; only applies when the Admin layer is generated (forced to `none` otherwise). `full` scaffolds Index (DataTable) + Create/Edit (FormBuilder); `empty` scaffolds an empty Index page only; `none` skips Vue generation. Prompts interactively (default: `full`) when omitted. |
| `--vue-fields` / `--no-vue-fields` | Only relevant with `--vue=full`. Include the model's fields in the generated DataTable columns and FormBuilder, or generate an id-only skeleton. Prompts (default: yes) when neither is passed and fields exist. |
| `--from-migration=<filename>` | Parse fields, ID type, and soft-deletes from an existing migration file instead of `--fields`/`--id-type`/prompts, e.g. `--from-migration=2026_03_21_create_products_table.php`. Accepts a full or partial filename (glob-matched under `database/migrations/`). |

### `make:sk-domain` v2 opt-in flags

Calling the command without any flags preserves the v13.5.x behavior (backward compatible).

**Individual flags:**

| Flag | What it generates |
| --- | --- |
| `--with-policy` | Policy class |
| `--with-factory` | Factory |
| `--with-seeder` | Seeder |
| `--with-test` | Feature test |
| `--with-relations` | Relation scaffold (use together with `--relations`) |
| `--with-permissions` | Registers the resource in `config/permission-resources.php` |
| `--with-export` | CSV export for the datatable (see below) |
| `--dry-run` | Lists the files without writing anything |

**Bulk syntax** — pass any combination of `policy`, `factory`, `seeder`, `test`, `permissions`, `relations`, `export` in one flag (individual `--with-*` flags are additive on top of it):

```bash
php artisan make:sk-domain Article --with=policy,factory,test
```

**Relations syntax:**

```bash
php artisan make:sk-domain Article --with-relations --relations="belongsTo:User,hasMany:Comment,morphTo:commentable"
```

Supported relation types: `belongsTo`, `hasMany`, `morphTo`. Passing `--relations=` implies `--with-relations`.

**Examples:**

```bash
# Domain only — v13.5.x behavior, backward compatible
php artisan make:sk-domain Article

# Policy and factory
php artisan make:sk-domain Article --with-policy --with-factory

# Bulk syntax
php artisan make:sk-domain Article --with=policy,factory,test

# With relations
php artisan make:sk-domain Article --with-relations --relations="belongsTo:User,hasMany:Comment"

# Full
php artisan make:sk-domain Article --with=policy,factory,seeder,test,relations --relations="belongsTo:User,morphTo:commentable"
```

### Relations and passwords

| | Generated for `belongsTo:Customer` |
| --- | --- |
| Database | `customer_id`, with a foreign key to the related table |
| Requests | required and `exists:`; `sometimes` in the API update |
| DTO, model, Resource, factory | `customer_id`; the factory makes a related record |
| Full Vue pages | a select that searches on the server; no table column |

The select reads `{resource}.customers.options`, which needs the related resource's own permission (`customers.read`), so generate that module with `--with-permissions`; without the permission the select is refused. Generate the related module and run its migration first: the command then finds its key type, its table and the column that names a record (`name`, `title`, `label`, `email` or `code`). Without one the select shows ids, and a `TODO` in the controller marks the place to change. For `belongsTo:User` the select lists only the users the Users table would show; the request still accepts the id of any existing user, so add your own rule if that matters. With `--from-table` or `--from-migration` the column is used only if it already exists. A factory generated with `--with=factory` creates the related record too; the command warns when that model has no factory that fills its columns.

For a model in a sub-namespace write its path: `belongsTo:School/Student` uses `App\Models\School\Student` and the column `student_id`.

`morphTo` adds a nullable `{name}_type` / `{name}_id` pair. Both are text, so the target can have an integer, UUID or ULID key. Forms and requests never ask for it, because the type is a class name; set it in your code: `$comment->commentable()->associate($post)->save()`.

A field named `password` gets a password input and a confirmation, is stored hashed, and is left unchanged when an edit sends it empty.

### Translatable and media fields, export, dry run

Field types `translatable` and `media` (`--fields="title:translatable,gallery:media"`):

| | `translatable` | `media` |
| --- | --- | --- |
| Database | `json` column | no column; files are stored through Media Library |
| Model | `HasTranslations`, `$translatable` | `HasMedia`, `HasMediaCollections`, raw `media` relation hidden |
| Requests | primary content language required, others optional; `max:255` | `nullable`, `array`, `max:20`; each item is checked by `MediaItem` |
| Resource | `title` (all languages, `Record<string, string>`), `title_current` (string) | `gallery?: number[]`, `gallery_media?: Array<{ id, name, url, size, mime_type }>` |
| Full Vue pages | `FB.translatableText()` with `maxLength(255)`; the table shows `title_current`, searches every language and sorts by the text it shows | `FB.fileUpload().multiple()` with `deferExistingRemoval()`; no table column |

In a request, a `media` key takes an array of ids (files to keep) and new files. `null` or `[]` removes all files; a missing key keeps them. Removed files are deleted when the record is saved, and a save that only changes files dispatches no `Updated` event. If a save fails, the record and its files stay as they were. In a domain with a media field no field can be named `media`, and a media field named `files` shares the File Manager's collection name. On MariaDB 10.7+ and PostgreSQL a media field needs `--id-type=uuid`, because the media table stores the owner in a uuid column; the command stops otherwise, and also while the media table has not been migrated yet.

Default file limits: `jpg`, `jpeg`, `png`, `webp`, `pdf`; 10 MB per file (`10240` KB); 20 files. They are written into the generated `Store*Request` / `Update*Request` classes (Admin and API) and the `FB.fileUpload()` call in the form component; change them in both places. For a single file, use `.fileLimit(1)` in the form and `'max:1'` instead of `'max:20'` in the requests. The value stays an array.

For a multi-line translatable input, change `FB.translatableText()` to `FB.translatableTextarea()` in the form and remove its `.maxLength(255)` call (the textarea builder has no such method); adjust `max:255` in the requests if the text can be longer.

**`--with-export`** (same as `--with=export`) needs the Admin layer and `--vue=full`, and implies `--with-permissions`. It adds `export()` to the Admin controller, an `export` route (`{resource}.export`), `builder()` and `export()` on the datatable query, and `.exportable()` on the table, shown to users who have `{resource}.export`. A `password` field is left out of the table and the export. With `--no-vue-fields` the table and the export have only the id. No role receives the permission: assign it in `config/permission-resources.php`, then run `php artisan sk:seed-permissions`. If the resource is already registered without `export`, the command does not edit it and tells you what to add. For results above `export_max_rows`, see [Large exports (queue)](datatable.md#large-exports-queue); the generated `builder()` takes no user argument, so add one if rows must be limited per user.

**`--dry-run`** lists the files the run would create, update or skip and writes nothing; add `-v` to print their contents. It does not ask for the final confirmation.

In the interactive wizard, when you type the fields there and pass no `--with*` option or `--relations`, one extra question offers the opt-ins (`export` only with the Admin layer and full Vue pages). An unknown field type is generated as `string`, with a warning.
