# Definitions

Definitions are a shared lookup system for label/value pairs used across forms, filters, and tags.

## Storage and Management

Definitions are database-backed records. A list (all rows with the same `key`) is one of two kinds:

| | System list | Customer list |
|---|---|---|
| Comes from | `definitions()` in the seeder | **Settings → Definitions**, or `starters()` in the seeder |
| Label, color, icon | editable in the panel | editable in the panel |
| Add, delete, reorder, deactivate entries | only in the seeder | in the panel |
| `is_system` | `true` | `false` |

Keep a list in `definitions()` when code compares its values (`$user->status === 'active'`). Use a customer list for departments, tags, cancel reasons and the like. `key` and `value` never change after creation, because records store the value.

- Migration: `database/migrations/2026_03_12_001950_create_definitions_table.php`
- Seeder: `database/seeders/_02_DefinitionSeeder.php`

## Settings → Definitions

Reading needs `settings.read`, changes need `settings.update`. Every active interface language (Settings > General) has its own label; adding, editing or deleting an entry is written to the audit log, and every change clears the definitions cache.

- The color is picked from a list that shows the tag it gives: `success`, `info`, `warn`, `danger`, `secondary`, `contrast`, or a color name: `red`, `orange`, `amber`, `yellow`, `lime`, `green`, `emerald`, `teal`, `cyan`, `sky`, `blue`, `indigo`, `violet`, `purple`, `fuchsia`, `pink`, `rose`, `slate`.
- The icon is picked from a searchable grid of PrimeIcons. Another icon class can only come from the seeder; the panel keeps it until you pick a new icon.
- An inactive entry disappears from every list, and records that already use it no longer show its label.
- An app that ejected the Settings page does not get the tab by itself. Render `DefinitionsTab` from `@lvntr/pages/Admin/Settings/components/DefinitionsTab.vue` in your copy.

## Seeding

`_02_DefinitionSeeder` hands its two arrays to `SyncDefinitionsAction`:

- `definitions()`: system lists. Each run inserts, updates and restores them, and soft-deletes entries you removed from the array. The label, color and icon of an entry edited in the panel are kept.
- `starters()`: customer lists with a first set of entries. They are inserted only while the key has no row; after that the panel owns them. Moving a key from `definitions()` to `starters()` opens an existing list to the panel.
- Lists created in the panel are never touched. If `definitions()` gets a key the customer already uses, the seeder stops with an error instead of taking the list over.

> **A seeder from an older version deletes customer lists.** Its `cleanRemovedRows()` soft-deletes every key that is missing from its own array. `sk:doctor` warns about it (`definition-seeder`); see [UPGRADE.md](UPGRADE.md).

## Database Columns

The `definitions` table has the following columns:

| Column | Type | Notes |
|---|---|---|
| `key` | string | indexed; groups related definitions |
| `value` | string | the stored value |
| `label` | string | human-readable display label |
| `explanation` | text | nullable; additional description |
| `severity` | string | nullable; e.g. `info`, `warn`, `danger` |
| `icon` | string | nullable; icon identifier |
| `is_active` | boolean | defaults to `true` |
| `order` | integer | defaults to `0`; controls sort order |
| `visibility` | boolean | defaults to `true` |
| `is_system` | boolean | defaults to `true`; locks the list in the panel |
| `customized_at` | timestamp | nullable; when the panel last edited a system entry |
| `lang` | string(35) | defaults to `en`; supports i18n |

A unique constraint is enforced on `(key, value, lang)`.

> **Why `lang` is 35 characters, not 255.** The composite unique index over three default 255-character `utf8mb4` columns measures 3060 bytes against InnoDB's 3072-byte key limit — one character of headroom on any one column away from breaking outright. The `2026_08_31_120000_narrow_definitions_unique_index_columns` migration narrows `lang` to 35, the widest locale value the kit accepts anywhere (`content_languages.code`), leaving ~892 bytes of headroom; `key` and `value` keep their published 255. The migration measures every existing row first — soft-deleted ones included — and **refuses, leaving the schema unchanged, if a single row would be truncated**. Both directions end by asserting the unique index exists (name, uniqueness and the exact `{key, value, lang}` column set), so a table that arrives with a drifted or missing index gets the real one rebuilt instead of being recorded as migrated without its guarantee. See [UPGRADE.md](UPGRADE.md).

## Access Points

- web service route: `/definitions`
- API route: `/api/v1/definitions`
- frontend composable: `useDefinition()`

## Frontend Benefits

Definitions make it easy to:

- populate select options
- render status tags consistently
- share the same meaning across pages and modules

## Common Methods

From `useDefinition()`:

- `load(keys)`
- `loadAll()`
- `list(key)`
- `options(key)`
- `find(key, value)`
- `clearCache()`

