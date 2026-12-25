<script setup lang="ts">
    /**
     * SkCommandPalette
     *
     * Search-and-jump dialog over a flat list of commands, opened with Cmd/Ctrl+K
     * (see `useCommandPalette`). The host decides WHAT is listed — and therefore
     * filters by permission before passing `items`; this component only searches,
     * groups (in first-seen order) and runs the chosen entry.
     *
     * Below those come records from the backend (`GET /admin/search`): users,
     * roles and whatever the app registered with the GlobalSearch facade. The
     * server filters them by permission, so they are not searched again here.
     *
     * Focus stays in the search input; the highlighted option is announced via
     * `aria-activedescendant`. On close, focus goes back to whatever had it
     * before the palette opened, if that element is still on the page.
     */
    import { router } from '@inertiajs/vue3';
    import { trans } from 'laravel-vue-i18n';
    import Dialog from 'primevue/dialog';
    import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
    import type { CommandItem } from '@/composables/useCommandPalette';
    import { useApi } from '@/composables/useApi';
    import { withBasePath } from '@/composables/useBasePath';
    import { useCommandPalette } from '@/composables/useCommandPalette';

    defineOptions({ name: 'SkCommandPalette' });

    interface Props {
        items: CommandItem[];
    }

    const props = defineProps<Props>();

    const { isOpen, closePalette } = useCommandPalette();

    const baseId = `sk-cmdk-${useId()}`;
    const listId = `${baseId}-list`;
    const optionId = (index: number): string => `${baseId}-opt-${index}`;

    const inputRef = ref<HTMLInputElement | null>(null);
    const listRef = ref<HTMLElement | null>(null);
    const query = ref('');
    const activeIndex = ref(0);
    let returnFocusTo: HTMLElement | null = null;

    /**
     * Case- and diacritic-insensitive key. NFD + mark strip folds ş/ç/ğ/ö/ü and
     * the dot of `İ` (which lowercases to `i` + U+0307); dotless `ı` has no
     * decomposition, so it is mapped explicitly. `I`, `İ`, `ı` and `i` all match.
     */
    function fold(value: string): string {
        return value
            .toLocaleLowerCase()
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .replace(/ı/g, 'i');
    }

    /** Mirrors GlobalSearchRegistry::MIN_LENGTH. */
    const MIN_RECORD_QUERY = 2;
    const RECORD_DEBOUNCE_MS = 250;

    interface RecordGroup {
        key: string;
        label: string;
        items: Array<{ title: string; subtitle: string | null; url: string; icon: string }>;
    }

    // Silent: with no answer the palette still finds pages, settings and commands.
    const api = useApi({ toast: false });
    const recordGroups = ref<RecordGroup[]>([]);
    const searchingRecords = ref(false);
    let recordTimer: ReturnType<typeof setTimeout> | undefined;
    // Bumped on every change of the text, so a late answer to an older one is dropped.
    let recordRequest = 0;

    function resetRecords(): void {
        clearTimeout(recordTimer);
        recordRequest++;
        recordGroups.value = [];
        searchingRecords.value = false;
    }

    function searchRecords(term: string): void {
        resetRecords();
        if (term.length < MIN_RECORD_QUERY) return;

        const request = recordRequest;
        searchingRecords.value = true;
        recordTimer = setTimeout(async () => {
            let found: RecordGroup[] = [];
            try {
                found = await api.get<RecordGroup[]>(`/admin/search?q=${encodeURIComponent(term)}`);
            } catch {
                // Offline, throttled or an older backend: local results only.
            }
            if (request !== recordRequest) return;
            recordGroups.value = found;
            searchingRecords.value = false;
        }, RECORD_DEBOUNCE_MS);
    }

    const searchable = computed(() =>
        props.items.map((item) => ({
            item,
            haystack: [item.label, ...(item.keywords ?? [])].map(fold),
        })),
    );

    interface ResultItem extends CommandItem {
        subtitle?: string | null;
    }

    interface ResultGroup {
        key: string;
        label: string;
        headingId: string;
        entries: Array<{ item: ResultItem; index: number }>;
    }

    const groups = computed<ResultGroup[]>(() => {
        const needle = fold(query.value.trim());
        const matched = needle
            ? searchable.value.filter((entry) => entry.haystack.some((text) => text.includes(needle)))
            : searchable.value;

        const byGroup = new Map<string, { label: string; items: ResultItem[] }>();
        for (const { item } of matched) {
            const bucket = byGroup.get(item.group);
            if (bucket) bucket.items.push(item);
            else byGroup.set(item.group, { label: item.group, items: [item] });
        }

        // Prefixed key: a record group may carry the same heading as a local one.
        for (const group of recordGroups.value) {
            byGroup.set(`records:${group.key}`, {
                label: group.label,
                items: group.items.map((row, position) => ({
                    id: `records:${group.key}:${position}`,
                    label: row.title,
                    subtitle: row.subtitle,
                    group: group.label,
                    icon: row.icon,
                    href: row.url,
                })),
            });
        }

        // Indices follow the rendered order, so ↑/↓ walk the list top to bottom.
        let index = 0;
        return [...byGroup].map(([key, { label, items }], groupIndex) => ({
            key,
            label,
            headingId: `${baseId}-group-${groupIndex}`,
            entries: items.map((item) => ({ item, index: index++ })),
        }));
    });

    const results = computed(() => groups.value.flatMap((group) => group.entries.map((entry) => entry.item)));

    // Clamped, so a shrinking `items` list can never leave the highlight dangling.
    const currentIndex = computed(() => (activeIndex.value < results.value.length ? activeIndex.value : 0));
    const activeDescendant = computed(() => (results.value.length > 0 ? optionId(currentIndex.value) : undefined));

    watch(query, (value) => {
        searchRecords(value.trim());
        activeIndex.value = 0;
        if (listRef.value) listRef.value.scrollTop = 0;
    });

    // Remember the focused element BEFORE the dialog moves focus into itself
    // (pre-flush watcher; `immediate` covers the first open, which mounts us).
    watch(
        isOpen,
        (open) => {
            resetRecords();
            if (!open || typeof document === 'undefined') return;
            query.value = '';
            activeIndex.value = 0;
            const focused = document.activeElement;
            returnFocusTo = focused instanceof HTMLElement && focused !== document.body ? focused : null;
        },
        { immediate: true },
    );

    function focusInput(): void {
        nextTick(() => inputRef.value?.focus());
    }

    function restoreFocus(): void {
        const target = returnFocusTo;
        returnFocusTo = null;
        if (target?.isConnected) target.focus({ preventScroll: true });
    }

    function scrollActiveIntoView(): void {
        nextTick(() => {
            document.getElementById(optionId(currentIndex.value))?.scrollIntoView?.({ block: 'nearest' });
        });
    }

    function move(step: 1 | -1): void {
        const count = results.value.length;
        if (count === 0) return;
        activeIndex.value = (currentIndex.value + step + count) % count;
        scrollActiveIntoView();
    }

    function run(item: CommandItem | undefined): void {
        if (!item) return;
        if (item.action) item.action();
        else if (item.href) router.visit(withBasePath(item.href));
        closePalette();
    }

    function onKeydown(event: KeyboardEvent): void {
        if (event.isComposing) return;

        switch (event.key) {
            case 'ArrowDown':
                event.preventDefault();
                move(1);
                break;
            case 'ArrowUp':
                event.preventDefault();
                move(-1);
                break;
            case 'Enter':
                event.preventDefault();
                run(results.value[currentIndex.value]);
                break;
            case 'Escape':
                event.preventDefault();
                closePalette();
                break;
        }
    }

    function onVisibleChange(visible: boolean): void {
        if (!visible) closePalette();
    }

    // The open flag outlives this component; an unmount while open (browser Back)
    // must not reopen the palette on the next page.
    onBeforeUnmount(() => {
        resetRecords();
        closePalette();
    });
</script>

<template>
    <Dialog
        :visible="isOpen"
        modal
        position="top"
        :draggable="false"
        dismissable-mask
        close-on-escape
        block-scroll
        :show-header="false"
        :style="{ width: '40rem' }"
        :breakpoints="{ '768px': '95vw' }"
        :pt="{
            root: { class: 'sk-dlg', 'aria-label': trans('sk-command-palette.title') },
            mask: { class: 'sk-dlg__mask' },
        }"
        @update:visible="onVisibleChange"
        @show="focusInput"
        @after-hide="restoreFocus"
    >
        <template #container>
            <div class="flex max-h-[70vh] min-h-0 flex-col">
                <div class="flex items-center gap-3 border-b border-surface-200 px-4 focus-within:border-primary-500 dark:border-surface-700 dark:focus-within:border-primary-400">
                    <i
                        class="pi pi-search text-surface-400"
                        aria-hidden="true"
                    />
                    <!-- Focus indication: the search row's bottom border (focus-within). -->
                    <input
                        ref="inputRef"
                        v-model="query"
                        type="text"
                        role="combobox"
                        autofocus
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        class="h-12 min-w-0 flex-1 border-0 bg-transparent text-sm text-surface-800 outline-none placeholder:text-surface-400 dark:text-surface-0"
                        :placeholder="trans('sk-command-palette.placeholder')"
                        :aria-label="trans('sk-command-palette.title')"
                        aria-autocomplete="list"
                        :aria-expanded="results.length > 0"
                        :aria-controls="listId"
                        :aria-activedescendant="activeDescendant"
                        @keydown="onKeydown"
                    >
                    <i
                        v-if="searchingRecords"
                        class="pi pi-spin pi-spinner text-sm text-surface-400"
                        aria-hidden="true"
                    />
                    <kbd class="hidden rounded border border-surface-200 px-1.5 py-0.5 font-sans text-[0.7rem] text-surface-500 sm:inline-block dark:border-surface-700">
                        Esc
                    </kbd>
                </div>

                <div
                    v-show="results.length > 0"
                    :id="listId"
                    ref="listRef"
                    role="listbox"
                    class="min-h-0 flex-1 overflow-y-auto py-1"
                    :aria-label="trans('sk-command-palette.title')"
                >
                    <div
                        v-for="group in groups"
                        :key="group.key"
                        role="group"
                        :aria-labelledby="group.headingId"
                    >
                        <div
                            :id="group.headingId"
                            role="presentation"
                            class="px-4 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-surface-500"
                        >
                            {{ group.label }}
                        </div>
                        <div
                            v-for="entry in group.entries"
                            :id="optionId(entry.index)"
                            :key="entry.item.id"
                            role="option"
                            :aria-selected="entry.index === currentIndex"
                            class="mx-1 flex cursor-pointer items-center gap-3 rounded-[5px] px-3 py-2 text-sm"
                            :class="
                                entry.index === currentIndex
                                    ? 'bg-primary-50 text-primary-700 dark:bg-primary-500/15 dark:text-primary-200'
                                    : 'text-surface-700 dark:text-surface-200'
                            "
                            @mousemove="activeIndex = entry.index"
                            @mousedown.prevent
                            @click="run(entry.item)"
                        >
                            <i
                                class="w-4 shrink-0 text-center text-sm"
                                :class="[entry.item.icon ?? 'pi pi-angle-right', entry.index === currentIndex ? '' : 'text-surface-400']"
                                aria-hidden="true"
                            />
                            <span class="min-w-0 flex-1 truncate">
                                {{ entry.item.label }}
                                <span
                                    v-if="entry.item.subtitle"
                                    class="ml-2 text-xs text-surface-500"
                                >{{ entry.item.subtitle }}</span>
                            </span>
                            <i
                                v-if="entry.index === currentIndex"
                                class="pi pi-arrow-right shrink-0 text-xs"
                                aria-hidden="true"
                            />
                        </div>
                    </div>
                </div>

                <div
                    v-if="results.length === 0"
                    role="status"
                    class="flex flex-col items-center gap-2 px-4 py-8 text-center"
                >
                    <i
                        class="pi pi-search text-lg text-surface-400"
                        aria-hidden="true"
                    />
                    <span class="text-sm text-surface-500">
                        {{ trans(searchingRecords ? 'sk-command-palette.searching' : 'sk-command-palette.empty') }}
                    </span>
                </div>

                <div class="border-t border-surface-200 px-4 py-2 text-xs text-surface-500 dark:border-surface-700">
                    {{ trans('sk-command-palette.hint') }}
                </div>
            </div>
        </template>
    </Dialog>
</template>
