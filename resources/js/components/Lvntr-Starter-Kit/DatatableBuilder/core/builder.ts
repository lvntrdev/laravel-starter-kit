// resources/js/datatable/builder.ts

import type {
    ActionConfig,
    ActionSeverity,
    ButtonSize,
    ButtonVariant,
    ColumnConfig,
    CreateButtonConfig,
    DataTableConfig,
    EditableConfig,
    FilterConfig,
    FilterOption,
    FilterPlacement,
    FilterType,
    IdColumnConfig,
    MenuActionConfig,
    MenuButtonConfig,
    MessageConfig,
    SavedViewsOptions,
    TagColor,
    TagSeverity,
} from './types';

export class ColumnBuilder<_T = unknown> {
    private config: Partial<ColumnConfig> = { sortable: true };

    label(label: string): this {
        this.config.label = label;
        return this;
    }

    key(key: string): this {
        this.config.key = key;
        return this;
    }

    sortable(sortable: boolean): this {
        this.config.sortable = sortable;
        return this;
    }

    /** Custom HTML renderer. An `escape` helper is passed as the second argument for XSS-safe output. */
    render(fn: (row: _T, escape: (value: unknown) => string) => string): this {
        this.config.render = fn as (row: unknown, escape: (value: unknown) => string) => string;
        return this;
    }

    /**
     * Render cell as a PrimeVue Tag.
     * 'definition': label/severity resolved from DB definitions (set the definition key via tagKey).
     * 'value': the raw cell value is the label — optionally mapped via tagLabels(), coloured via colors().
     */
    tag(type: 'definition' | 'value' = 'definition', tagKey?: string): this {
        this.config.tag = type;
        if (tagKey) {
            this.config.tagKey = tagKey;
        }
        return this;
    }

    /** Definition key or row property key used to resolve the tag severity. */
    tagKey(key: string): this {
        this.config.tagKey = key;
        return this;
    }

    /** Label map for value-mode tags – maps the raw cell value to a display label (e.g. role key → name). */
    tagLabels(map: Record<string, string>): this {
        this.config.tagLabels = map;
        return this;
    }

    /** Row property holding the tag severity (e.g. a backend-seeded color column). Overridden by colors(). */
    tagSeverityKey(key: string): this {
        this.config.tagSeverityKey = key;
        return this;
    }

    /** Tailwind color map for the tag – overrides the definition severity color. */
    colors(map: Record<string, TagColor>): this {
        this.config.colors = map;
        return this;
    }

    /** Icon map – keys are matched against the tagKey value. Uses definition icon when not provided. */
    icons(map: Record<string, string>): this {
        this.config.icons = map;
        return this;
    }

    /** Icon position: 'left' (default) or 'right'. */
    tagIconPos(pos: 'left' | 'right'): this {
        this.config.tagIconPos = pos;
        return this;
    }

    /** Use soft (lighter) tag style. */
    tagSoft(enabled = true): this {
        this.config.tagSoft = enabled;
        return this;
    }

    /** Use rounded (pill) tag style. */
    tagRounded(enabled = true): this {
        this.config.tagRounded = enabled;
        return this;
    }

    /** Use outlined (border only) tag style. */
    tagOutlined(enabled = true): this {
        this.config.tagOutlined = enabled;
        return this;
    }

    /** Pin this column so it stays visible while scrolling horizontally. */
    sticky(): this {
        this.config.sticky = true;
        return this;
    }

    /** Start hidden — the user can enable the column from the column menu. */
    hidden(): this {
        this.config.visible = false;
        return this;
    }

    /** Set initial visibility (column menu state). Default: true. */
    visible(visible: boolean): this {
        this.config.visible = visible;
        return this;
    }

    /** Lock the column: always visible, cannot be hidden from the column menu. */
    locked(enabled = true): this {
        this.config.locked = enabled;
        return this;
    }

    /**
     * Let the user change this value inside the cell. Saved with PATCH `url(row)` and
     * `{ [key]: value }`; an empty value is sent as `null`, a 422 is read from `errors[key]`.
     *
     * @example .editable({ type: 'number', url: (row) => products.price.url(row.id), props: { maxFractionDigits: 2 } })
     * @example .tag('definition').tagKey('orderStatus').editable({ type: 'select', url: (row) => orders.status.url(row.id) })
     */
    editable(config: EditableConfig<_T>): this {
        this.config.editable = { ...config } as EditableConfig;
        return this;
    }

    build(): ColumnConfig {
        if (!this.config.key) {
            throw new Error('Column must have a key');
        }
        if (this.config.editable) {
            this.config.editable = this.resolveEditable(this.config.key, this.config.editable);
        }
        return this.config as ColumnConfig;
    }

    private resolveEditable(key: string, editable: EditableConfig): EditableConfig {
        if (typeof editable.url !== 'function') {
            throw new Error(`Editable column "${key}" must have a url callback`);
        }
        if (key.includes('.')) {
            throw new Error(`Editable column "${key}" cannot have a dot in its key`);
        }
        if (editable.type !== 'select' || editable.options) return editable;

        const definitionKey =
            editable.definitionKey ?? (this.config.tag === 'definition' ? this.config.tagKey : undefined);
        if (!definitionKey) {
            throw new Error(`Editable select column "${key}" must have options or a definitionKey`);
        }
        return { ...editable, definitionKey };
    }
}

export class FilterBuilder {
    private config: Partial<FilterConfig> = { type: 'select', placement: 'panel' };

    key(key: string): this {
        this.config.key = key;
        return this;
    }

    label(label: string): this {
        this.config.label = label;
        return this;
    }

    type(type: FilterType): this {
        this.config.type = type;
        return this;
    }

    options(options: FilterOption[]): this {
        this.config.options = options;
        return this;
    }

    /** Load filter options from the definition system. */
    definitionOptions(key: string): this {
        this.config.definitionKey = key;
        return this;
    }

    /** Load filter options from a remote URL (GET → { data: FilterOption[] }). */
    optionsUrl(url: string): this {
        this.config.optionsUrl = url;
        return this;
    }

    /**
     * Search the filter options on the server while the user types. Same endpoint
     * contract as `FB.select().remoteSearch()`. Makes this a `select` filter.
     */
    remoteSearch(url: string): this {
        this.config.type = 'select';
        this.config.remote = true;
        return this.optionsUrl(url);
    }

    placeholder(placeholder: string): this {
        this.config.placeholder = placeholder;
        return this;
    }

    /** Show this filter directly in the toolbar instead of the filter panel. */
    inline(): this {
        this.config.placement = 'inline';
        return this;
    }

    /** Set filter placement: 'inline' (toolbar) or 'panel' (filter box, default). */
    placement(placement: FilterPlacement): this {
        this.config.placement = placement;
        return this;
    }

    build(): FilterConfig {
        if (!this.config.key) {
            throw new Error('Filter must have a key');
        }
        return this.config as FilterConfig;
    }
}

export class ActionBuilder<T = unknown> {
    private config: Partial<ActionConfig<T>> = {};

    icon(icon: string): this {
        this.config.icon = icon;
        return this;
    }

    severity(severity: ActionSeverity): this {
        this.config.severity = severity;
        return this;
    }

    size(size: ButtonSize): this {
        this.config.size = size;
        return this;
    }

    variant(variant: ButtonVariant): this {
        this.config.variant = variant;
        return this;
    }

    rounded(enabled = true): this {
        this.config.rounded = enabled;
        return this;
    }

    raised(enabled = true): this {
        this.config.raised = enabled;
        return this;
    }

    text(enabled = true): this {
        this.config.text = enabled;
        return this;
    }

    outlined(enabled = true): this {
        this.config.outlined = enabled;
        return this;
    }

    label(label: string): this {
        this.config.label = label;
        return this;
    }

    tooltip(tooltip: string): this {
        this.config.tooltip = tooltip;
        return this;
    }

    handle(fn: (row: T) => void): this {
        this.config.handle = fn;
        return this;
    }

    /** Conditionally show this action per row. */
    visible(fn: (row: T) => boolean): this {
        this.config.visible = fn;
        return this;
    }

    /** Conditionally disable this action per row. */
    disabled(fn: (row: T) => boolean): this {
        this.config.disabled = fn;
        return this;
    }

    build(): ActionConfig<T> {
        if (!this.config.icon || !this.config.handle) {
            throw new Error('Action must have an icon and a handle callback');
        }
        return this.config as ActionConfig<T>;
    }
}

export class MenuActionBuilder<T = unknown> {
    private config: Partial<MenuActionConfig<T>> = {};

    label(label: string): this {
        this.config.label = label;
        return this;
    }

    icon(icon: string): this {
        this.config.icon = icon;
        return this;
    }

    separator(enabled = true): this {
        this.config.separator = enabled;
        return this;
    }

    handle(fn: (row: T) => void): this {
        this.config.handle = fn;
        return this;
    }

    /** Conditionally show this menu action per row. */
    visible(fn: (row: T) => boolean): this {
        this.config.visible = fn;
        return this;
    }

    /** Conditionally disable this menu action per row. */
    disabled(fn: (row: T) => boolean): this {
        this.config.disabled = fn;
        return this;
    }

    build(): MenuActionConfig<T> {
        if (!this.config.label || !this.config.handle) {
            throw new Error('MenuAction must have a label and a handle callback');
        }
        return this.config as MenuActionConfig<T>;
    }
}

export class TableBuilder<T = unknown> {
    private config: DataTableConfig<T> = {
        route: '',
        sortable: true,
        pagination: true,
        searchable: true,
        isCard: true,
        columnToggle: true,
        perPage: 10,
        idColumn: { visible: true, key: 'id' },
        columns: [],
        filters: [],
        actions: [],
        menuActions: [],
        menuButton: { icon: 'pi pi-ellipsis-v', severity: 'secondary', size: 'small' },
    };

    route(url: string | { url: string } | ((...args: unknown[]) => { url: string })): this {
        if (typeof url === 'function') {
            this.config.route = url().url;
        } else if (typeof url === 'string') {
            this.config.route = url;
        } else {
            this.config.route = url.url;
        }
        return this;
    }

    sortable(enabled: boolean): this {
        this.config.sortable = enabled;
        return this;
    }

    pagination(enabled: boolean): this {
        this.config.pagination = enabled;
        return this;
    }

    searchable(enabled: boolean): this {
        this.config.searchable = enabled;
        return this;
    }

    isCard(enabled = true): this {
        this.config.isCard = enabled;
        return this;
    }

    cardTitle(title: string): this {
        this.config.cardTitle = title;
        return this;
    }

    cardSubtitle(subtitle: string): this {
        this.config.cardSubtitle = subtitle;
        return this;
    }

    /** Toolbar heading shown to the left of the search input. */
    title(title: string): this {
        this.config.title = title;
        return this;
    }

    /** Toolbar sub-heading shown under the title. */
    subtitle(subtitle: string): this {
        this.config.subtitle = subtitle;
        return this;
    }

    /**
     * Notice strip between the toolbar and the table head.
     *
     * @example .message('users.readonly_notice', 'warn')
     * @example .message({ text: 'users.quota_hit', severity: 'danger', closable: true })
     */
    message(message: string | MessageConfig, severity: TagSeverity = 'info'): this {
        this.config.message = typeof message === 'string' ? { text: message, severity } : { severity, ...message };
        return this;
    }

    /** Show/hide the column visibility & order menu button. Default: true. */
    columnToggle(enabled: boolean): this {
        this.config.columnToggle = enabled;
        return this;
    }

    /**
     * Let users save the current search/sort/filters/columns as named views. Default: off.
     *
     * The views stay in the browser. `server` is a key registered with
     * `DatatableViews::register()`: they then live in the user's account, can be shared
     * and one of them can open the table. `null` falls back to the browser.
     *
     * @example .savedViews()
     * @example .savedViews({ server: 'users' })
     */
    savedViews(options: boolean | SavedViewsOptions = true): this {
        delete this.config.viewsKey;
        if (typeof options === 'boolean') {
            this.config.savedViews = options;
            return this;
        }
        this.config.savedViews = true;
        if (options.server) this.config.viewsKey = options.server;
        return this;
    }

    /**
     * Toolbar CSV download of the table's current search/sort/filters/visible columns.
     * Accepts the same shapes as route(); `null`/`false` leaves export off (e.g. no permission).
     *
     * `queue` is a key registered with `DatatableExports::register()`: a result above the
     * direct row cap is then prepared in the background instead of disabling the button.
     *
     * @example .exportable(can('users.export') ? users.export.url() : null)
     * @example .exportable(can('users.export') ? users.export.url() : null, { queue: 'users' })
     */
    exportable(
        url: string | { url: string } | ((...args: unknown[]) => { url: string }) | null | false,
        options: { queue?: string } = {},
    ): this {
        if (url === null || url === false) {
            this.config.exportUrl = null;
        } else if (typeof url === 'function') {
            this.config.exportUrl = url().url;
        } else if (typeof url === 'string') {
            this.config.exportUrl = url;
        } else {
            this.config.exportUrl = url.url;
        }
        this.config.exportQueue = this.config.exportUrl ? options.queue : undefined;
        return this;
    }

    /**
     * Toolbar CSV import. `key` is registered with `DatatableImports::register()`;
     * `null`/`false` leaves import off (e.g. no permission).
     *
     * @example .importable(can('users.import') ? 'users' : null)
     */
    importable(key: string | null | false): this {
        this.config.importKey = key || null;
        return this;
    }

    /**
     * The table state lives in the page URL, which only one table can own: give the
     * other tables of the page `.syncUrl(false)`, or they read each other's page and
     * search. Their state still survives a reload.
     */
    syncUrl(enabled = true): this {
        this.config.syncUrl = enabled;
        return this;
    }

    perPage(count: number): this {
        this.config.perPage = count;
        return this;
    }

    /** Configure the built-in ID column. Pass `false` to hide it. */
    idColumn(config: IdColumnConfig | false): this {
        this.config.idColumn = config === false ? { visible: false } : { visible: true, key: 'id', ...config };
        return this;
    }

    addColumns(...columns: ColumnBuilder<T>[]): this {
        this.config.columns.push(...columns.map((c) => c.build()));
        return this;
    }

    addFilters(...filters: FilterBuilder[]): this {
        this.config.filters.push(...filters.map((f) => f.build()));
        return this;
    }

    addActions(...actions: ActionBuilder<T>[]): this {
        this.config.actions.push(...actions.map((a) => a.build()));
        return this;
    }

    addMenuActions(...menuActions: MenuActionBuilder<T>[]): this {
        this.config.menuActions.push(...menuActions.map((m) => m.build()));
        return this;
    }

    /** Customize the three-dot menu button appearance. */
    menuButton(config: MenuButtonConfig): this {
        this.config.menuButton = { ...this.config.menuButton, ...config };
        return this;
    }

    create(config: CreateButtonConfig): this {
        this.config.createButton = config;
        return this;
    }

    build(): DataTableConfig<T> {
        if (!this.config.route) {
            throw new Error('DataTable must have a route');
        }
        return { ...this.config };
    }
}
