# Datatable

The starter kit ships with a reusable datatable stack made of two parts:

- frontend `SkDatatable` component
- backend `DatatableQueryBuilder`

## Imports

```ts
import { DB } from '@lvntr/components/DatatableBuilder/core';
import SkDatatable from '@lvntr/components/DatatableBuilder/SkDatatable.vue';
```

## Frontend Builder

Use the fluent `DB` API to configure the table:

```vue
<script setup lang="ts">
    import { DB } from '@lvntr/components/DatatableBuilder/core';
    import SkDatatable from '@lvntr/components/DatatableBuilder/SkDatatable.vue';
    import users from '@/routes/users';

    interface UserRow {
        id: string;
        full_name: string;
        email: string;
        role: string;
        status: string;
        created_at: string;
    }

    const tableConfig = DB.table<UserRow>()
        .route(users.dtApi.url())
        .addColumns(
            DB.column<UserRow>().label('sk-common.full_name').key('full_name'),
            DB.column<UserRow>().key('email'),
            DB.column<UserRow>().label('sk-common.role').key('role'),
            DB.column<UserRow>().key('status').tag('definition').tagKey('userStatus').tagOutlined(),
        )
        .addFilters(DB.filter().key('status').definitionOptions('userStatus'))
        .addActions(
            DB.action<UserRow>()
                .icon('pi pi-pencil')
                .severity('warn')
                .label('sk-button.edit')
                .handle((row) => console.log(row.id)),
        )
        .build();
</script>

<template>
    <SkDatatable :config="tableConfig" refresh-key="users-table" />
</template>
```

Main capabilities:

- server-side pagination, search, sorting, and filters
- inline or panel filters
- row actions and menu actions
- definition-backed tags
- sticky columns

## Table Builder API

- `route(url)` — accepts a string, a Wayfinder result object, or a callback returning `{ url }`
- `sortable(enabled)`
- `pagination(enabled)`
- `searchable(enabled)`
- `isCard(enabled)`
- `cardTitle(title)`
- `cardSubtitle(subtitle)`
- `title(title)` — toolbar heading rendered to the left of the search input
- `subtitle(subtitle)` — sub-heading shown under the toolbar title
- `message(text | config, severity?)` — notice strip between the toolbar and the table head
- `columnToggle(enabled)` — show/hide the column visibility & order menu button (default: `true`)
- `savedViews(enabled = true | { server: key })` — show the saved-views menu (default: off); `server` keeps the views in the account — see [Saved Views](#saved-views)
- `exportable(url | null, { queue? })` — toolbar CSV export button (default: off) — see [Export (CSV)](#export-csv)
- `importable(key | null)` — toolbar CSV import button (default: off) — see [Import (CSV)](#import-csv)
- `syncUrl(enabled = true)`: keep page, search, sort and filters in the page URL (default: `true`); see [Two tables and template refs](#two-tables-and-template-refs)
- `perPage(count)`
- `idColumn(config | false)`
- `addColumns(...columns)`
- `addFilters(...filters)`
- `addActions(...actions)`
- `addMenuActions(...menuActions)`
- `menuButton(config)`
- `create(config)`

### Two tables and template refs

Only one table of a page can own the page URL. Give every other table `DB.table().syncUrl(false)`, or they read each other's page and search. Their state still survives a reload.

`SkDatatable` exposes `refresh`, `pageData`, `total` and `filters` through a template ref. `filters` holds the active filter values by filter key, and writing one filters the table:

```ts
const table = ref<InstanceType<typeof SkDatatable>>();

table.value!.filters.status = 'failed';
```

## Toolbar Message

A notice strip rendered between the toolbar (search/filters) and the table head.

```ts
DB.table<UserDTO>()
    .message('users.readonly_notice', 'warn')
    // or, with the full config
    .message({ text: 'users.quota_hit', severity: 'danger', icon: 'pi pi-ban', closable: true })
```

The text is passed through the translator, like every other builder label. `severity`
accepts the same vocabulary as tags and actions — `info` (default), `success`, `warn`,
`danger`, `secondary`, `contrast` — and is mapped onto PrimeVue's `Message` severities
(`danger` → `error`).

For a message whose content changes at runtime, use the `#message` slot instead; it
replaces the configured one:

```vue
<SkDatatable :config="config">
    <template #message>
        <Message v-if="importFailed" severity="error" closable>{{ importError }}</Message>
    </template>
</SkDatatable>
```

## Column Builder

- `key(string)`
- `label(string)`
- `sortable(boolean)`
- `render((row, escape) => string)`
- `tag('definition' | 'value', tagKey?)`
- `tagKey(key)`
- `tagLabels(map)` — value-mode label map (raw cell value → display label)
- `tagSeverityKey(key)` — row property holding the tag severity (e.g. a backend-seeded color column); `colors()` wins when both match
- `colors(map)`
- `icons(map)`
- `tagIconPos('left' | 'right')`
- `tagSoft(enabled = true)`
- `tagRounded(enabled = true)`
- `tagOutlined(enabled = true)`
- `sticky()`
- `hidden()` — start hidden; the user can enable the column from the column menu
- `visible(boolean)` — initial column-menu visibility (default: `true`)
- `locked(enabled = true)` — always visible, cannot be hidden from the column menu
- `editable(config)` — change the value inside the cell, see [Cell editing](#cell-editing)

Tag rendering is definition-driven. Use `tag('definition')` when the column value maps to a definition key such as `userStatus`. `SkDatatable` resolves the label, severity, and icon from the definitions payload, and you can still override the visual layer with `colors({...})`, `icons({...})`, `tagSoft()`, `tagRounded()`, `tagOutlined()`, and `tagIconPos()`.

```ts
DB.column<UserRow>()
    .key('status')
    .tag('definition', 'userStatus')
    .colors({
        active: 'emerald',
        inactive: 'rose',
    })
    .icons({
        active: 'pi pi-check-circle',
        inactive: 'pi pi-times-circle',
    })
    .tagIconPos('right')
    .tagOutlined()
    .tagRounded();
```

For values that are not definitions (dynamic data such as role keys), use value mode: the raw cell value becomes the tag label, optionally mapped through `tagLabels()` and coloured through `colors()`.

```ts
DB.column<UserRow>()
    .key('role')
    .tag('value')
    .tagLabels(Object.fromEntries(roleOptions.map((o) => [o.value, o.label])))
    .tagSeverityKey('role_color') // color seeded via config/permission-resources.php → role_colors
    .tagSoft();
```

Notes:

- `tagKey()` points to the definition group key, for example `userStatus`
- `colors()` and `icons()` are matched against the current row value
- when you do not override them, `SkDatatable` uses the severity and icon returned by `useDefinition()`
- in value mode no definition lookup happens — label comes from `tagLabels()` (falling back to the raw value), severity only from `colors()`

## Cell editing

`editable()` puts a pencil button in the cell. It opens a text field, a number field or a select; Enter or the check button saves, Escape or the cross cancels. The table sends `PATCH url(row)` with `{ [column key]: value }`, shows the `errors[key]` message of a 422 under the field, and reads the rows again after a save.

| Option | Meaning |
| --- | --- |
| `type` | `'text'`, `'number'` or `'select'` |
| `url(row)` | Endpoint of the row |
| `options` | Options of a `select`; labels pass through the translator |
| `definitionKey` | Definition behind a `select` without `options`; defaults to the column's `tag('definition', key)` |
| `when(row)` | Rows it returns `false` for get no button |
| `props` | Passed to the PrimeVue control, for example `{ maxFractionDigits: 2 }` |

A column key with a dot cannot be editable, and a row without an id has no button.

### Route

The route is named so that no permission is derived from it (`quick` is not a known action), and carries its own `check.permission`.

```php
// routes/web/product-route.php
use App\Http\Controllers\Admin\ProductController;
use Illuminate\Support\Facades\Route;

Route::patch('products/{product}/quick', [ProductController::class, 'quick'])
    ->middleware('check.permission:products.update')
    ->name('products.quick');
```

### Controller

Validate only the editable fields, each with `sometimes` because one request carries one field, authorize the record (here through a `ProductPolicy`) and update only what was validated. An empty input arrives as `null`.

```php
// app/Http/Controllers/Admin/ProductController.php
public function quick(Request $request, Product $product)
{
    Gate::authorize('update', $product);

    $data = $request->validate([
        'price' => ['sometimes', 'required', 'numeric', 'min:0'],
        'status' => ['sometimes', 'required', 'in:draft,active'],
    ]);

    $product->update($data);

    ProductUpdated::dispatch($product);

    return to_api();
}
```

### Column

```ts
import products from '@/routes/products';

const { can } = useCan();
const canEdit = () => can('products.update');

DB.column<Product>()
    .key('price')
    .editable({
        type: 'number',
        url: (row) => products.quick.url(row.id),
        props: { maxFractionDigits: 2 },
        when: canEdit,
    });

DB.column<Product>()
    .key('status')
    .tag('definition', 'productStatus')
    .editable({ type: 'select', url: (row) => products.quick.url(row.id), when: canEdit });
```

### What to keep in mind

- `when` only hides the button. The server must check the permission and the row's state again.
- The kit dispatches no event for a cell edit. Dispatch your own domain event, as the controller above does.
- The last save wins: there is no check whether someone else changed the value in the meantime.
- Any 2xx JSON envelope from `ApiResponse` / `to_api()`, or a 204, counts as saved, and its data is ignored. A redirect or `back()` is a failure, and so is plain `response()->json($product)` without the envelope.

## Filter Builder

- `key(string)`
- `label(string)`
- `type('select' | 'select-button' | 'date' | 'daterange')`
- `options([...])`
- `definitionOptions(key)`
- `optionsUrl(url)`
- `remoteSearch(url)`: a `select` filter searched on the server while typing, for large tables ([endpoint contract](formbuilder.md#searching-large-tables-remotesearch))
- `placeholder(string)`
- `inline()`
- `placement('inline' | 'panel')`

`inline()` filters render directly in the toolbar; `panel` filters (the default) live behind the funnel button in a popover. The funnel button and popover appear **only when at least one `panel` filter exists** — if every filter is `inline()`, the funnel/popover is hidden entirely and inline filters are not duplicated inside it.

A `date` filter sends `filter[{key}]` as `YYYY-MM-DD`. A `daterange` filter sends `filter[{key}_from]` and `filter[{key}_to]` in the same format. On the server, add both with `->filterable([...DatatableQueryBuilder::dateRangeFilters('created_at')])`; both days are included, in the user's display timezone.

Free-text searching is handled by the table-level search box through `searchable(true)`, not by a dedicated text filter type.

## Row Actions

### Inline actions

Use `DB.action()` for buttons rendered directly in the row.

- `icon`
- `severity`
- `size`
- `variant`
- `rounded`
- `raised`
- `text`
- `outlined`
- `label`
- `tooltip`
- `visible(fn)`
- `disabled(fn)`: shows the action but does not let it run
- `handle(fn)`

A button's accessible name is its `label`, or its `tooltip` when it has no label. Give every icon-only action a `tooltip`. The three-dot button is named by `sk-datatable.row_actions`.

### Menu actions

Use `DB.menuAction()` for actions inside the three-dot dropdown menu.

- `label`
- `icon`
- `separator`
- `visible(fn)`
- `disabled(fn)`: shows the action but does not let it run
- `handle(fn)`

## Bulk Actions

Bulk actions let the user select multiple rows — across pages — and run a single backend operation on all of them. Selection can cover an explicit set of IDs or every row matching the current filter state.

### Frontend

Create a selection with the `useDatatableSelection()` composable and pass it to `SkDatatable` through the `selection` prop — this renders the checkbox column. Provide the bulk buttons through the `#bulk-actions` slot: while rows are selected, `SkDatatable` shows a **floating dark action bar** pinned bottom-center, with a built-in selected-count label and a clear (×) button; the slot content renders between them. Slotted PrimeVue buttons are restyled as ghost buttons on the dark surface automatically (use `variant="text"`; `severity="danger"` turns rose).

```vue
<script setup lang="ts">
    const selection = useDatatableSelection({
        bulkUrl: users.bulk.url(),
        idKey: 'id',
        onSuccess: () => bus.refresh('users-table'),
    });
</script>

<template>
    <SkDatatable :config="tableConfig" :selection="selection" refresh-key="users-table">
        <template #bulk-actions>
            <Button
                :label="$t('sk-datatable.bulk_delete')"
                icon="pi pi-trash"
                size="small"
                severity="danger"
                variant="text"
                @click="confirmBulkDelete(totalFiltered)"
            />
        </template>
    </SkDatatable>
</template>
```

The legacy pattern — rendering a `.sk-dt-bulk-toolbar` block inside the `#toolbar` slot — keeps working; the floating bar only appears when a `#bulk-actions` slot is provided.

When an action calls `executeBulkAction()`, the composable posts the following payload:

```json
{
    "action": "delete",
    "ids": ["uuid-1", "uuid-2"],
    "select_all_filtered": false,
    "filter_snapshot": {}
}
```

When `select_all_filtered` is `true`, `ids` is empty and `filter_snapshot` carries the current filter state so the backend can reconstruct the filtered set.

Selection is preserved across page changes. `onSuccess` and `onError` Inertia router callbacks fire after the backend responds.

### Request Validation

`ids.*` is validated as `string|min:1|max:64`, which covers integer auto-increment keys, UUIDs (36 chars), and ULIDs (26 chars) without a type-specific rule. `ids` itself is required only in page mode; when `select_all_filtered` is `true` it may be empty or omitted, because the set is resolved from `filter_snapshot`. Any ids sent in either mode are still capped at 500.

### Backend

Implement the `App\Http\Contracts\BulkAction` interface:

```php
interface BulkAction
{
    public function getKey(): string;

    public function authorize(Authenticatable $user, Collection $items): Collection;

    public function handle(Collection $items): array;
}
```

- `getKey()`: the `action` key the table sends.
- `authorize()`: returns only the rows the user may act on. The rest are counted as skipped.
- `handle()`: returns `['processed' => int, 'failed' => [['id' => ..., 'reason' => ...]]]`.

For a delete action, extend `App\Http\BulkActions\BulkDeleteAction`. Its key is `delete`, and its `handle()` calls `deleteItem()` once per row; a row that throws goes to `failed` and the others are still deleted. **Its `authorize()` allows every row by default, so override it.**

Your controller finds the rows: from `ids`, or from `filter_snapshot` when `select_all_filtered` is `true`. `BulkActionDispatcher` then runs `authorize()`, and `handle()` inside a database transaction.

### Select-all-filtered fail-closed contract

When a query class implements cross-page selection (e.g. `UserBulkSelectionQuery`), it re-applies the datatable's own filter predicates — for the shipped Users table that's `status`, `role`, `search`, `created_at_from`, `created_at_to` — via `BulkFilterSnapshot::normalize()`. Any other **active** `filter[...]` key present in the client's `filter_snapshot` is rejected with a 422 (`sk-bulk.unknown_filters`) instead of being silently dropped, because dropping it would resolve a wider set than the one the user saw and filtered on. Only a `null` value or an empty array counts as inactive — the two shapes Spatie's `AllowedFilter` itself skips. An empty or whitespace-only string is an active value and is passed through verbatim (no trim), to be applied with the table's own predicate: an exact filter such as `status` yields the same empty set the table showed, while `search` and the date bounds ignore it exactly as the table does — so a blank value can never widen the bulk set, and a blank value on an unsupported key is rejected like any other active one. A literal `true` / `false` string is coerced to a boolean before it is applied — the same coercion Spatie's `QueryBuilderRequest` performs for the table — so both sides bind the identical PHP value (the table's `search` callback, for instance, receives `true` and searches `1`, not the word "true"); the word-search predicate itself is `DatatableQueryBuilder::applySearchWords()`, shared by the table's `search` filter and the bulk queries. `ids` are sent and validated as opaque strings (`string|min:1|max:64`) with no numeric coercion, so UUID/ULID primary keys pass through unchanged.

The controller registers the action, dispatches it, and returns an Inertia flash response, not JSON:

```php
$dispatcher = new BulkActionDispatcher;
$dispatcher->register($bulkDelete);

$result = $dispatcher->dispatch($request->user(), $request->validated('action'), $items);
// ['processed' => 12, 'skipped' => 1, 'failed' => [], 'message' => '...']

return back()->with('success', $result['message']);
```

`dispatch()` throws for a key that is not registered, so check `$dispatcher->has($key)` first. The shipped controller answers an unknown key with an `error` flash. It also adds a `warning` flash when the filtered set reaches the limit of 5,000 rows (`UserBulkSelectionQuery::MAX_ITEMS`), because the rows after that are left as they are.

### Stub Examples

**BulkDeleteUserAction** skips the user's own account and every user the policy does not let them delete:

```php
class BulkDeleteUserAction extends BulkDeleteAction
{
    public function authorize(Authenticatable $user, Collection $items): Collection
    {
        $items->loadMissing(['roles.permissions', 'permissions']);

        return $items->filter(
            fn (User $target): bool => ! $user->is($target) && $user->can('delete', $target),
        )->values();
    }

    protected function deleteItem(Model $model): void
    {
        app(DeleteUserAction::class)->execute($model, ($id = Auth::id()) === null ? null : (string) $id);
    }
}
```

**BulkDeleteRoleAction** works the same way. It needs `roles.delete`, and skips system roles, roles at or above the user's own level and roles with a permission the user does not have.

## Custom Cell Slots

`SkDatatable` exposes per-column slots using the `cell-{column.key}` naming pattern. Each slot receives:

- `row`: the full row object
- `value`: the resolved value for the current column key

Use PrimeVue's `<Tag>` (auto-imported, no import needed) when you want slot content to match the built-in badge styling. `severity` accepts the 6 PrimeVue severities and supported SK palette names (e.g. `indigo`, `emerald`); soft/outlined are opt-in via the `p-tag-soft` / `p-tag-outlined` classes:

```vue
<template>
    <SkDatatable :config="tableConfig">
        <template #cell-status="{ row, value }">
            <Tag :value="String(value)" :severity="row.is_active ? 'success' : 'danger'" rounded class="p-tag-soft" />
        </template>
    </SkDatatable>
</template>
```

When a matching `cell-*` slot exists, it overrides the built-in rendering for that column, including definition tags.

## Column Visibility & Ordering

The toolbar shows a column menu button with a live `visible/total` counter. From the menu the user can:

- toggle columns on/off — `locked()` columns stay visible and cannot be unchecked
- reorder columns by dragging the grip handle — the built-in ID and selection checkbox columns are fixed and never move
- restore everything with "Show all"

Column state (order + hidden set) persists in `localStorage` per table route, so it survives navigation; search, sort, page and filters live in `sessionStorage`. Disable the whole feature with `columnToggle(false)`.

## Saved Views

`savedViews()` adds a bookmark button to the toolbar. The user names the current search, sort, page size, filters and column order/visibility ("Active customers", "Added this month") and re-applies it later with one click; a saved name can be overwritten or deleted.

```ts
DB.table<User>().route(users.dtApi.url()).savedViews()
```

By default views are stored in `localStorage` under `dt:views:<route>` — per browser, not per account, so they do not follow the user to another device. Applying a view resets the page to 1 and clears the row selection. A filter or column the table no longer declares is ignored, and a sort on a column that is no longer sortable falls back to the default.

On every fetch, `SkDatatable` sends the visible column keys as a `columns=key1,key2` query param. Backends that don't opt in simply ignore it; backends that declare `DatatableQueryBuilder::columns()` shape their payload to the selection (see below).

### Views in the account

`savedViews({ server: key })` keeps the views in the user's account instead, so they follow the user to other devices and can be shared. Register the key with the permission that opens the table; the kit registers `users` (permission `users.read`), and its Users page uses it. Two keys cannot differ only in case. Run `php artisan migrate` for the two tables.

```php
// app/Providers/AppServiceProvider.php, boot()
use Lvntr\StarterKit\Facades\DatatableViews;

DatatableViews::register('orders', 'orders.read');
```

```ts
DB.table<Order>().route(orders.dtApi.url()).savedViews({ server: 'orders' })
```

The endpoints live under `/datatable-views/{key}`. A user keeps at most 50 own views per table; saving a name that already exists (case is ignored) replaces that view.

### Sharing

The owner shares a view with the users button. Sharing, and overwriting a view that is already shared, need the `saved-views.share` permission; stopping the share does not. A shared view is deleted by its owner or a `system_admin`. Stopping the share also removes it as other users' default. While impersonating, a view cannot be shared, and a shared one cannot be overwritten or deleted.

**A shared view shows its search text and filters to everyone who can open the table.** Do not share a view that searches for personal or confidential data.

### Defaults and opening order

The star button makes one view, own or shared, the user's default for that table. When the table opens, the first of these applies:

1. State of this table in the page URL (search, sort, page, page size, filters).
2. After a page reload, the state kept in `sessionStorage`.
3. The default view.
4. The table's own settings.

If the list of views cannot be loaded, the table opens without them.

### Views left in the browser

Views saved in this browser before the table switched to the account are listed separately in the menu. They can be applied, deleted or moved with **Save to my account**; the local copy is removed only after the server has stored it.

### Server-driven column list

When the backend declares its column list, the response carries a `columns` meta array. `SkDatatable` merges it over the local config by key: the server list controls availability, order, labels and default visibility — including columns that are **not** in the frontend config at all (e.g. initially hidden extras) — while the local `DB.column()` config keeps supplying the render layer (tags, custom render, sticky). Client-only columns missing from the server list keep rendering after it.

## Toolbar Slots

- `#toolbar-start` — rendered inside the actions group, **to the left of the create button** (e.g. an Export button)
- `#toolbar` — rendered after the create button (used by the bulk-action toolbar)
- `#toolbar-end` — rendered on the **right-hand side**, after the inline filter pills and the filter/columns buttons

```vue
<SkDatatable :config="tableConfig">
    <template #toolbar-start>
        <Button label="Export" icon="pi pi-download" severity="secondary" outlined />
    </template>
</SkDatatable>
```

## Backend Builder

Use `DatatableQueryBuilder` inside controllers or dedicated query classes:

```php
return DatatableQueryBuilder::for(User::query())
    ->searchable(['name', 'email'])
    ->sortable(['id', 'name', 'email', 'created_at'])
    ->filterable(['status'])
    ->columns([
        ['key' => 'name', 'locked' => true],
        'email',
        ['key' => 'created_at', 'visible' => false],
    ])
    ->alwaysInclude(['name'])
    ->defaultSort('-created_at')
    ->response();
```

### Column declaration & payload shaping

`columns()` declares the column list the table offers. Each entry is a key string or an array with optional `label`, `sortable`, `visible`, and `locked` flags. The list is returned as `columns` meta — so the frontend menu can offer initially-hidden columns — and enables payload shaping: **fail-closed** — the full row is only returned when the request carries no `columns` parameter at all. Once the parameter is present, every row is reduced to the `alwaysInclude()` keys (default `['id']`) plus whichever requested keys actually match a declared column key; a present parameter with no matching key still reduces rows to `alwaysInclude()` only — it never falls back to the full row. Use `alwaysInclude()` for fields row actions need regardless of visibility (names for confirm dialogs, URLs, etc.). Dot keys such as `role.name` keep their top-level `role` segment. Declared column keys must match the frontend column keys exactly, or the corresponding cells render empty.

### Search semantics

`searchable()` splits the incoming `filter[search]` value by whitespace into
words. Each word is matched against every listed column with `LIKE '%word%'`
(OR across columns), and **all words must match** (AND across words). So
`filter[search]=john doe` against `['name', 'email']` returns rows where each
of `john` and `doe` appears in at least one of name/email. `%` and `_` in the
search value are escaped and treated literally.

The default per-page count (when the caller does not call `perPage()` and no
`?per_page=` query param is present) is read from
`config('starter-kit.datatable.default_per_page')` (or the
`STARTER_KIT_DATATABLE_PER_PAGE` env var) and falls back to `10`.
`SkDatatable` always sends `per_page`, so this value only affects other
callers, such as API clients. Set the first page size of a table with
`DB.table().perPage(20)`.

`?per_page=` is capped at `config('starter-kit.datatable.max_per_page')` (or
the `STARTER_KIT_DATATABLE_MAX_PER_PAGE` env var) and falls back to `100`
when the key is absent. Higher requested values are silently clamped to the
ceiling — protects the server from accidental or hostile large-payload
requests without breaking legitimate callers.

## Export (CSV)

A table can offer a toolbar "Export" button that downloads the current result set as a CSV file: same search, filters, sort and visible columns the user sees.

**Backend** — end the chain with `->export('basename')` instead of `->response()`, in its own route and controller method (the builder needs `columns()`):

```php
// routes/web/product-route.php
Route::get('export', 'export')->name('export');   // route name: products.export

// ProductController
public function export(ProductDatatableQuery $query): StreamedResponse
{
    return $query->builder()->export('products');  // products-2026-12-05_101500.csv
}
```

The route must be named `<resource>.export`; `CheckResourcePermission` derives the required permission `<resource>.export` from it, so the download is gated like any other admin route. A consumer resource whose `config/permission-resources.php` entry lists explicit abilities (not `null`) must add `export`, and every app runs `php artisan sk:seed-permissions` to create the permission and grant it to roles.

**Frontend** — pass the export URL only when the user may use it:

```ts
DB.table<Product>()
    .route(products.dtApi.url())
    .exportable(can('products.export') ? products.export.url() : null)
```

`null`/`false` leaves the button off. The button is disabled while the table is empty or the filtered total exceeds `export_max_rows`; with the `queue` option it stays enabled up to `export_queued_max_rows` (see [Large exports (queue)](#large-exports-queue)).

**Config** (`config/starter-kit.php` → `datatable`):

| Key | Env | Default | Meaning |
|---|---|---|---|
| `export_max_rows` | `STARTER_KIT_DATATABLE_EXPORT_MAX_ROWS` | `10000` | A filtered result above this is refused with a 422, nothing is streamed |
| `export_delimiter` | `STARTER_KIT_DATATABLE_EXPORT_DELIMITER` | `,` | Single-character field separator. Set `;` for Turkish/EU Excel. A longer value falls back to `,` |

**What the file contains**

- UTF-8 with BOM (Excel opens Turkish characters correctly). No `sep=` line is written.
- Columns follow the table: without a `columns` parameter, declared columns not marked `visible => false`; with it, the requested columns that are declared, in requested order. Undeclared keys are never exported.
- `id` is always the first column, unless a declared column already is `id`.
- A column can carry `'definition' => '<key>'` (e.g. `['key' => 'status', 'definition' => 'userStatus']`) to export the definition's label instead of the raw value.
- Lists are joined with `, `; use a wildcard key such as `roles.*.name` for a list of objects. Booleans become `1`/`0`.
- Dates are written as `Y-m-d H:i:s` in the display timezone (`resolve_display_timezone()`), and so is the timestamp in the file name.
- Formula-injection guard: a text cell starting with `=`, `+`, `-`, `@`, tab, carriage return or line feed is prefixed with `'`. Plain numbers (`-5`) are left untouched.
- Every export writes an `audit` activity-log entry (event `export`, description `datatable.export`) with the resource, row count, filters and columns, before the download starts.

A failed direct export (403, or 422 over the row limit) opens as a JSON error page in the browser tab, since the download is a plain navigation.

### Large exports (queue)

A result above `export_max_rows` can be prepared on the queue instead. Register the table under a key and pass that key as the `queue` option. The direct export route stays: smaller results still download through it.

```php
use App\Models\User;
use Lvntr\StarterKit\Facades\DatatableExports;

// AppServiceProvider::boot()
DatatableExports::register(
    'products',          // key: letters, digits, - and _
    'products.export',   // required permission
    fn (User $user) => app(ProductDatatableQuery::class)->builder($user),
);
```

```ts
.exportable(can('products.export') ? products.export.url() : null, { queue: 'products' })
```

The closure receives the user who asked for the export and returns the `DatatableQueryBuilder` (with `columns()`, without `->response()`). The worker has no signed-in user, so narrow the rows with `$user`, never with `auth()`. The kit registers `users` (permission `users.export`) for its own Users table; `DatatableExports::forget('users')` removes it.

Above `export_max_rows` the button sends the current search, filters, sort and columns to `POST /datatable-exports/{key}`. When the file is ready, a [notification](notifications.md) in the bell links to the download. Only the same user can download it, and only while they hold the permission. The file is a snapshot: rows it holds stay in it when the user's row-level access is narrowed later. Shorten `export_retention_hours` if that matters.

| Key | Env | Default | Meaning |
|---|---|---|---|
| `export_queued_max_rows` | `STARTER_KIT_DATATABLE_EXPORT_QUEUED_MAX_ROWS` | `100000` | Row cap of a queued export |
| `export_disk` | `STARTER_KIT_DATATABLE_EXPORT_DISK` | `local` | Disk that holds the files |
| `export_retention_hours` | `STARTER_KIT_DATATABLE_EXPORT_RETENTION_HOURS` | `24` | How long a file can be downloaded (at least 1) |

**Server requirements**

- A running queue worker.
- A queue connection with `retry_after` above 600 seconds (on Amazon SQS, the queue's visibility timeout).
- An `export_disk` that the web and worker servers share (with separate servers, `local` does not work). It must never be public. On a local disk, run the worker and PHP-FPM as the same OS user: the files are stored private.
- The scheduler, for the hourly [`datatable:purge-exports`](artisan-commands.md#datatablepurge-exports).

## Import (CSV)

A table can offer a toolbar "Import CSV" button that creates records from a CSV file. The user downloads the template, chooses a file, matches its columns, sees a preview with row errors and confirms. The import only creates records; it does not update existing ones.

Write an action that extends `BaseCsvImportAction`, register it under a key and pass that key to `importable()`:

```php
namespace App\Domain\Product\Actions;

use App\Models\Product;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\Rule;
use Lvntr\StarterKit\Domain\DatatableImport\BaseCsvImportAction;

class ImportProductsAction extends BaseCsvImportAction
{
    public function authorize(Authenticatable $user): bool
    {
        return $user instanceof Authorizable && $user->can('products.create');
    }

    public function columns(Authenticatable $user): array
    {
        return [
            ['key' => 'sku', 'label' => 'SKU', 'required' => true, 'distinct' => true],
            ['key' => 'name', 'label' => 'validation.attributes.name', 'required' => true],
            ['key' => 'status', 'label' => 'validation.attributes.status', 'options' => ['active' => 'Active', 'passive' => 'Passive']],
        ];
    }

    public function rules(Authenticatable $user): array
    {
        return [
            'sku' => ['required', 'string', 'max:50', 'unique:products,sku'],
            'name' => ['required', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'passive'])],
        ];
    }

    public function importRow(array $row, Authenticatable $user): void
    {
        Product::create([
            'sku' => $row['sku'],
            'name' => $row['name'],
            'status' => $row['status'] ?? 'active',
        ]);
    }
}
```

```php
use App\Domain\Product\Actions\ImportProductsAction;
use Lvntr\StarterKit\Facades\DatatableImports;

// AppServiceProvider::boot()
DatatableImports::register(
    'products',                   // key: letters, digits, - and _
    'products.import',            // required permission
    ImportProductsAction::class,
);
```

```ts
.importable(can('products.import') && can('products.create') ? 'products' : null)
```

`null`/`false` leaves the button off. A consumer resource whose `config/permission-resources.php` entry lists explicit abilities (not `null`) must add `import`, then run `php artisan sk:seed-permissions`. No route is needed: the kit serves `/datatable-imports/{key}` and checks the registered permission and `authorize()` on every request. The kit registers `users` for its own Users table; `DatatableImports::forget('users')` removes it.

**The action**

| Method | Meaning |
|---|---|
| `columns($user)` | Columns a file may fill, in template order: `key`, `label` (translation key or text), and optionally `required` (the column must be matched), `distinct` (no repeated value in the file, ignoring case) and `options` (value => label; a cell may hold either) |
| `rules($user)` | Validation rules for one row, keyed by column key. `options` does not restrict a cell, so add a rule |
| `importRow(array $row, $user)` | Stores one valid row. It holds the matched columns only; an empty cell is `null` |
| `authorize($user)` | Optional extra check on top of the registered permission. Default `true` |
| `maxRows()` | Optional. Default `import_max_rows` |

**All or nothing.** Every row is validated before the first write, and all `importRow()` calls run in one database transaction. If any row fails, nothing is written and the failing rows are listed (the preview shows the first 100 errors). The file is sent for the preview and again for the import, and is not stored on the server. A successful import writes an `audit` activity-log entry (event `import`, description `datatable.import`) with the resource and row count.

**Mails and jobs.** `importRow()` runs inside the transaction, and a rollback cannot take back a mail or job that has already left. Queue them with `afterCommit()` (or implement `ShouldQueueAfterCommit` / `ShouldDispatchAfterCommit`), or start them from `DB::afterCommit()`.

**Accepted files**

- `.csv` or `.txt`; the first line is the header.
- Delimiter `,`, `;` or tab, detected from the header line.
- A row with more values than the header has columns is an error, so a shifted row is never stored.
- UTF-8 with or without BOM. A file that is not valid UTF-8 is read as `import_fallback_encoding`. UTF-16 and binary files (such as `.xlsx`) are refused.
- Headers are matched to the translated label or the column key, ignoring case, accents and punctuation; the user can change the matching.

The template is a header line with the translated labels, separated by `export_delimiter` (`,`, `;` or tab; any other value falls back to `,`). Preview and import share a limit of 30 requests per minute per user.

**Config** (`config/starter-kit.php` → `datatable`):

| Key | Env | Default | Meaning |
|---|---|---|---|
| `import_max_rows` | `STARTER_KIT_DATATABLE_IMPORT_MAX_ROWS` | `1000` | Data rows per file; a longer file is refused with a 422. The import runs inside the request |
| `import_max_kilobytes` | `STARTER_KIT_DATATABLE_IMPORT_MAX_KILOBYTES` | `2048` | Largest file; PHP's `upload_max_filesize` and `post_max_size` still apply |
| `import_fallback_encoding` | `STARTER_KIT_DATATABLE_IMPORT_FALLBACK_ENCODING` | `Windows-1254` | Encoding assumed for a file that is not valid UTF-8 |

## Recommended Pattern

For larger modules, keep datatable logic in `app/Domain/*/Queries/*DatatableQuery.php` and inject that query class into the controller.

## Expected Response Shape

`SkDatatable` expects a payload like:

```json
{
    "data": [],
    "total": 0,
    "per_page": 15,
    "current_page": 1,
    "last_page": 1,
    "from": null,
    "to": null,
    "export_max_rows": 10000,
    "export_queued_max_rows": 100000
}
```

`export_max_rows` and `export_queued_max_rows` are the [export](#export-csv) limits. `DatatableQueryBuilder::response()` adds them; a payload you build yourself can leave them out.

When the backend declares `columns()`, the payload additionally carries a `columns` array (`[{ "key": "email", "visible": false, ... }]`).

## Built-in Behavior

`SkDatatable` already includes:

- server-side search, sort, pagination, and filters
- automatic definition loading for tag columns and definition-backed filters
- definition-based tag labels, severities, and icons rendered through PrimeVue's `<Tag>`
- query string sync for shareable table URLs
- `sessionStorage` persistence between reloads
- optional refresh bus integration through `refresh-key`
- automatic per-page controls
- a column menu with visibility toggles and drag & drop ordering (ID/checkbox columns stay fixed)
- per-column data fetching: visible columns are sent as `columns=` and shaped server-side when enabled
- per-column custom render overrides through `cell-{column.key}` slots
- a `load` event that emits fetched rows

## Good Use Cases

- admin user lists
- role lists
- activity logs
- any resource that needs filters, actions, and server-side pagination
