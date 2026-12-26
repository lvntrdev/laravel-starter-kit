# Composables

Kit composables are shipped inside the package and run directly from the vendor library by default — they no longer need to be copied into the consumer app. Imports throughout the application use `@/composables/<name>` (or the bare `@/composables` barrel) exactly as before. The barrel exports only the common ones; import the others, such as `useNotifications` or `useCommandPalette`, by name. A Vite `customResolver` plus a matching tsconfig path entry resolve those paths **local-first, then vendor**: if a file exists under the consumer's `resources/js/composables/` it wins, otherwise the vendor copy is used automatically.

**`useAdminMenu`** is the only composable that still ships as an editable stub (`resources/js/composables/useAdminMenu.ts`). It depends on the consumer's generated `@/routes/*` files and is the project's own menu definition, so it must remain editable. The `@/composables/index.ts` barrel also stays as a stub.

### Upgrading composables via Composer

Because the kit composables live in the package, they are updated when you run `composer update lvntr/laravel-starter-kit -W`. No manual file copying is required.

### Publishing composables for customization

To edit a composable, publish it to the consumer app first:

```bash
php artisan sk:publish --tag=composables
```

This copies the current vendor versions into `resources/js/composables/`. Once a local copy exists the local-first resolver picks it up automatically — no alias changes or build config edits are needed.

### Migration note for existing installs

Projects created before this change already have all composables under `resources/js/composables/`. The local-first resolver means those local copies continue to be used, so **nothing breaks**. The trade-off is that those projects will not receive upstream composable fixes via `composer update` until the unmodified files are removed. To opt into vendor-managed upgrades, delete the composables you have not customized from `resources/js/composables/` — keeping `useAdminMenu.ts`, `index.ts`, and any file you have intentionally edited. The kit never auto-deletes local files.

## Commonly Used Composables

- `useApi` for JSON requests using the API response envelope
- `useCan` for permission and role checks from Inertia shared props
- `useDefinition` for cached definition loading
- `useDialog` for dialog state and remote-loading flows
- `useImageLightbox` for fullscreen image preview from FileManager and file-upload fields
- `useConfirm` for confirmation actions
- `useFlash` for flash message handling
- `useDarkMode` for dark mode persistence
- `useTheme` for applying the active runtime theme (`main`/`aura`)
- `usePageLoading` for Inertia loading state
- `useRefreshBus` for forcing table or widget refreshes
- `useSidebar` for responsive sidebar state
- `useUrlTab` for tab state synced to the URL
- `useAdminMenu` and `useMenuBuilder` for admin navigation composition
- `useCommandPalette` for the Cmd/Ctrl+K command palette state
- `useNotifications` for the topbar notification bell

## Core Request and Dialog Helpers

### useApi()

Small `fetch()` wrapper for the project's `to_api()` / `ApiResponse` JSON envelope.

- Adds `Accept: application/json` and `X-Requested-With: XMLHttpRequest`
- Adds `X-XSRF-TOKEN` when available
- Unwraps the `data` payload
- Throws `ApiError` on failed responses
- Can show PrimeVue toast errors unless `toast: false` is passed

```ts
const api = useApi();

const user = await api.get<User>('/api/v1/users/1');
await api.post('/api/v1/users', { name: 'John Doe' });
await api.put('/api/v1/users/1', { name: 'Jane Doe' });
await api.patch('/api/v1/users/1', { status: 'active' });
await api.delete('/api/v1/users/1');
```

### useConfirm()

PrimeVue `ConfirmationService` wrapper with two helpers:

- `confirmDelete(onAccept, message?, icon?)`
- `confirmAction({ message, onAccept, header?, icon?, acceptLabel?, rejectLabel?, acceptClass? })`

```ts
const { confirmDelete, confirmAction } = useConfirm();

confirmDelete(() => {
    console.log('Delete accepted');
});

confirmAction({
    message: 'Publish this record now?',
    acceptLabel: 'Publish',
    onAccept: () => console.log('Confirmed'),
});
```

### useDialog()

Global dialog manager used together with `@lvntr/components/ui/AppDialog.vue`.

- `open(component, props?, header?, options?)`
- `openAsync(component, url, header?, options?, baseProps?)`
- `close()`
- `setLoading(val)`
- `setFooter(footer)` / `patchFooter(partial)` — replace or patch the dialog footer buttons
- `state` — the shared reactive dialog state

`useDialog()` itself takes no arguments. Options: `refreshKey`, `width`, `footer`, `darkMask`; `openAsync` also accepts `mapResponse(data)` to turn the API response into component props.

If `refreshKey` is provided in options, `onSuccess` and `onCancel` callbacks are injected automatically.

### useImageLightbox()

Shared fullscreen image preview state rendered through the global `ImageLightbox` overlay in `AdminLayout.vue`.

- `open(url, name?, items?, index?)` — pass `items` (and the starting `index`) to page through a gallery
- `next()` / `prev()` — move through `items`
- `close()`
- `state.visible`, `state.url`, `state.name`, `state.items`, `state.index`

Use this for images. For non-image files, keep using `useDialog()` with `FilePreviewModal`.

## Authorization and Navigation

### useCan()

Reads permission and role data from Inertia shared props.

- `can(permission)`
- `canAny(permissions)`
- `hasRole(role)`

### useAdminMenu()

Defines the project's admin sidebar items and delegates visibility and active-state behavior to `useMenuBuilder()`.

### useMenuBuilder()

Shared menu helper for sidebar-style navigation.

- Filters top-level items and child items by permission and role
- Removes empty section headers after filtering
- Detects active links for both plain URLs and URLs with query parameters
- Keeps parent groups open when one of their children is active

```ts
const allItems: MenuItem[] = [{ title: 'sk-menu.dashboard', href: '/dashboard' }];

return useMenuBuilder(allItems);
```

### useUrlTab()

Keeps a tab selection in sync with a query string key such as `?tab=security`. `tabs` accepts a plain array (a `reactive` one included — mutations are tracked live, so a tab list that changes after mount, e.g. one filtered by permission, stays in sync), a `ref`, or a getter (`MaybeRefOrGetter<TabDefinition[]>`), read through `toValue()` on every access. Setting the active tab to its current value is a no-op (no navigation fires); setting it to the list's first entry removes the query param instead of writing it; any `#hash` on the current URL is preserved across the switch. An optional third argument, `{ history: 'push' | 'replace' }`, controls the history entry written on a switch — `'replace'` (default) overwrites the current entry, `'push'` gives each switch its own. `SkTabs` no longer builds on this composable directly — it owns an internal, equivalent active-tab state so its behavior never depends on whichever copy of `useUrlTab` an app has published.

### useRefreshBus()

Simple global refresh bus for components such as DataTable. Registered callbacks are automatically cleaned up on component unmount.

- `on(key, callback)` — register a refresh callback
- `refresh(...keys)` — trigger one or more named refresh callbacks
- `refreshAll()` — trigger all registered callbacks

```ts
const bus = useRefreshBus();

bus.on('users-table', () => fetchData());
bus.refresh('users-table');
```

### useCommandPalette()

Shared open state of the admin command palette (`SkCommandPalette`). Returns `{ isOpen, openPalette, closePalette, togglePalette }`.

- `useCommandPalette({ shortcut: true })` installs the **Cmd+K** (macOS) / **Ctrl+K** shortcut for as long as the calling component is mounted. `AdminLayout.vue` does this; outside the admin layout Ctrl+K keeps its browser meaning. One `keydown` listener exists however many layouts are mounted.
- Any trigger button calls `openPalette()` (the topbar search button in `AdminHeader.vue` does).
- The layout builds the palette entries (`CommandItem`: `id`, `label`, `group`, `icon`, `href` or `action`, `keywords`) from the sidebar menu and the settings tabs, filtered by the same permission/role rules, plus a dark-mode toggle and a Profile link, and passes them as `:items`. The palette component loads lazily on the first open.

```ts
const { isOpen } = useCommandPalette({ shortcut: true }); // AdminLayout
const { openPalette } = useCommandPalette();              // a trigger button
```

#### Record search

From two characters on, the palette also asks `GET /admin/search?q=` (250 ms debounce) and lists matching records. The kit searches users and roles; add your own record types in a service provider's `boot()`:

```php
use Lvntr\StarterKit\Facades\GlobalSearch;

GlobalSearch::register('orders', 'orders.read', fn (string $term, User $user) => Order::query()
    ->where('number', 'like', "%{$term}%")
    ->limit(5)->get()
    ->map(fn (Order $order) => [
        'title' => $order->number,
        'subtitle' => $order->customer_name,
        'url' => route('orders.show', $order),
    ]), label: 'menu.orders', icon: 'pi pi-shopping-cart');
```

- A provider runs only for users who have its permission; `null` opens it to every signed-in user.
- **The permission covers the type, not the row.** If a user may see only some records, scope the query with the `$user` you receive.
- At most five rows per provider are shown. A provider that throws is reported and skipped; the others still answer.
- Registering `users` or `roles` again replaces the kit's provider; `GlobalSearch::forget('roles')` removes it.
- To replace the route, create `routes/web/global-search-route.php`.

### useNotifications()

Database notifications of the signed-in user, behind the topbar bell (`SkNotificationBell` / `SkNotificationPanel`). Returns `{ unreadCount, items, loading, loadError, hasMore, refreshCount, load, loadMore, markRead, markAllRead }` (state is read-only refs).

- State is module-level, so the bell and its lazily loaded panel share one unread count and one list. It is reset when the signed-in user changes.
- `useNotifications({ autoRefresh: true })` (the bell) refreshes the count on mount and when the window regains focus or becomes visible, throttled to once per 30 seconds. There is no polling.
- The count refresh fails **silently**: any error keeps the last known count, with no toast and no retry. `load()` sets `loadError` instead of toasting.
- `load(page = 1)` replaces the list on page 1 and appends later pages; `loadMore()` loads the next page. `markRead(id)` and `markAllRead()` return `false` when the request failed (the error toast is shown).
- `connectNotifications(() => echo())`, called once in `resources/js/app.ts`, adds live updates over Laravel Echo: a toast and a fresh count for every pushed notification. `openNotificationUrl(url, download?)` follows a notification link the way the bell does; pass `true` when the link is a file download.
- Endpoints, `data` convention, live updates and user preferences: `docs/notifications.md`.

```ts
const { unreadCount } = useNotifications({ autoRefresh: true });    // the bell
const { items, load, markRead, markAllRead } = useNotifications();   // the panel
```

## UI State Helpers

### useSidebar()

Handles desktop collapse state and mobile drawer state for the admin sidebar.

### useDarkMode()

Persists dark mode in local storage and toggles the `.dark` class on `<html>`.

### useTheme()

Applies the active runtime theme (`main`, `aura`) to `<html>` via the `data-sk-theme` attribute, driven by the admin-wide `appearance.theme` value from Inertia shared props.

- `theme` — the resolved runtime theme name (`undefined` during a partial reload that omits the `appearance` prop)
- `runtimeThemes` — the set of instantly-switchable themes; falls back to `['main', 'aura']` when the server omits `runtime_themes`
- `applyTheme(value)` — sets or removes `data-sk-theme` on `<html>`

### usePageLoading()

Tracks Inertia navigation state using `inertia:start` and `inertia:finish` browser events.

### useFlash()

Returns `{ flash, hasFlash }` — read-only computeds over the Inertia shared `flash` prop (`success`, `error`, `warning`, `info`). `hasFlash` is `true` when any of them is set. Flash is set from the backend (`back()->with('success', …)`), not by assigning to `flash`.

In this project, flash messages are displayed in `AdminLayout.vue`, not inside the composable itself.

## Definition Helpers

### useDefinition()

Loads definition records from the authenticated `/definitions` endpoint and stores them in a shared reactive cache.

- `load(keys)` — loads only the requested keys; deduplicates through shared cache
- `loadAll()` — loads all available definition keys
- `list(key, filter?)` — returns raw definition items, optionally filtered
- `options(key, filter?)` — returns items as `{ label, value }` pairs for selects
- `find(key, value)` — looks up a single item by value
- `invalidate(keyOrKeys?)` — drops one or more keys from the cache so the next `load()` refetches them; with no argument it behaves like `clearCache()`
- `clearCache()` — resets the reactive cache
- `loaded` — reactive boolean that becomes `true` once any load completes

Typical keys in this project include `userStatus`, `gender`, `identityType`, and `yesNo`.

```ts
const { load, options, find } = useDefinition();

await load(['userStatus', 'gender']);

const statusOptions = options('userStatus');
const activeStatus = find('userStatus', 'active');
```

`list()` and `options()` accept an optional `filter` object with `only` or `except` arrays when you need a subset of a definition list:

```ts
// Only show active and pending statuses
const filteredOptions = options('userStatus', { only: ['active', 'pending'] });

// Exclude a specific status
const filteredOptions = options('userStatus', { except: ['archived'] });
```

## DataTable Selection

### useDatatableSelection()

Manages row selection and bulk action submission for `SkDatatable`. Consumer pages import this directly — it is the recommended way to add checkboxes and bulk actions to any index screen.

**Types exported:**

```ts
type BulkSelectionMode = 'page' | 'all';

interface BulkActionPayload {
    action: string;
    ids: (string | number)[];
    select_all_filtered: boolean;
    filter_snapshot: Record<string, unknown>;
    [key: string]: unknown;
}

interface BulkActionResult {
    processed: number;
    skipped: number;
    failed: Array<{ id: number | string; reason: string }>;
    message: string;
}
```

**Signature:**

```ts
const selection = useDatatableSelection({
    bulkUrl: string;       // Absolute URL for the bulk endpoint (use Wayfinder: users.bulk.url())
    idKey?: string;        // Row property used as ID — default: 'id'
    onSuccess?: () => void; // Called after a successful bulk action (refresh the table here)
});
```

**Returns:**

| Property / Method | Type | Description |
|---|---|---|
| `selectedIds` | `Ref<Set<string\|number>>` | Currently selected row IDs |
| `selectionMode` | `Ref<BulkSelectionMode>` | `'page'` (current page) or `'all'` (cross-page filtered) |
| `submitting` | `Ref<boolean>` | True while the bulk request is in flight |
| `selectedCount` | `ComputedRef<number>` | Number of selected IDs |
| `hasSelection` | `ComputedRef<boolean>` | True when at least one row is selected |
| `isAllFilteredMode` | `ComputedRef<boolean>` | True when cross-page selection is active |
| `toggleRow(row)` | function | Select or deselect one row |
| `isRowSelected(row)` | function | Returns true if row is selected |
| `togglePageSelection(rows, selected)` | function | Select or deselect all rows on the current page |
| `isPageFullySelected(rows)` | function | True when every row on the page is selected |
| `isPagePartiallySelected(rows)` | function | True when some (not all) rows on the page are selected |
| `selectAllFiltered()` | function | Activate cross-page mode — backend recomputes from filters |
| `clearSelection()` | function | Clear all selected IDs and reset to page mode |
| `executeBulkAction(action, filterSnapshot?, overrideUrl?)` | function | Post the bulk payload via Inertia router |

**Usage:**

```ts
import { useDatatableSelection } from '@/composables/useDatatableSelection';
import { useRefreshBus } from '@/composables/useRefreshBus';
import users from '@/routes/users';

const bus = useRefreshBus();

const selection = useDatatableSelection({
    bulkUrl: users.bulk.url(),
    idKey: 'id',
    onSuccess: () => bus.refresh('users-table'),
});

// Bind to SkDatatable:
// <SkDatatable :selection="selection" ...>

// Trigger a bulk delete with current filters:
selection.executeBulkAction('delete', activeFilterSnapshot.value);
```

Pass `selection` to `<SkDatatable :selection="selection">` — this renders the checkbox column. Bulk action buttons go in the `#bulk-actions` slot; while rows are selected, `SkDatatable` shows a floating dark action bar at the bottom of the viewport. See `docs/datatable.md` for the full bulk-action pattern including the backend `BulkAction` interface.

## Internal Composables

The composables below are used by vendor UI and are not intended to be called directly from consumer pages. They are listed for reference.

### useFileShare() — Internal

Used by the vendor `Files` module (`ShareLinkModal`, `MyShareLinksDrawer`) to create and revoke signed share links for FileManager media. Consumer pages do not call this directly — share link actions are available through the built-in Files UI. See `docs/file-manager.md` for the share link API.

- `createShare(mediaId: number, ttlHours: number): Promise<ShareLinkResult | null>` — creates a signed share link (TTL: 1–720 hours); returns `{ url, expires_at, token_hash }` or `null` on error
- `revokeShare(mediaId: number, token: string): Promise<boolean>` — revokes an existing link by token hash
- `listShares(mediaId: number): Promise<IssuedShareLink[] | null>` — lists the file's active links as `{ token_hash, expires_at, created_at }` (no URL, no signature); `null` on error. Feeds the "Active Share Links" drawer (`MyShareLinksDrawer`)

### useAccentColor() — Internal

Used by `AdminLayout` and the Appearance tab to manage the per-user accent color preference and sidebar surface. Consumers interact with accent color through the header popover, not by calling this composable directly. See `docs/theme.md` for the accent color system.

### useAppearanceDefaults() — Internal

Reads the global appearance defaults (accent color, dark mode, sidebar style, logo and favicon URLs) from Inertia shared props on every page load. Used by `useAccentColor`, `useDarkMode`, and layouts to seed initial state before any per-user override is applied.

### getXsrfToken() — Internal

Exported from `useCsrf.ts`. Single source of truth for reading the Laravel `XSRF-TOKEN` cookie — `useApi()`, the FileManager upload XHR, and the rich-text editor's image upload all read through this so cookie parsing stays consistent. Returns `''` when the cookie is absent (SSR, or not yet set).

- `getXsrfToken(): string`

### withBasePath() — Internal

Exported from `useBasePath.ts`. Adds the app's deploy sub-path to a hand-written root-relative URL. Use it for raw `fetch`/`XMLHttpRequest`/`axios` calls and for hand-written Inertia URLs (`router.post('/logout')`, `<Link href="/login">`), which otherwise drop the sub-path. `useApi()` already applies it. Wayfinder URLs already carry the prefix and are returned unchanged.

- `withBasePath(path: string): string`

## Recommendation

When a UI behavior appears in more than one page, move it into a composable before repeating it inline.
