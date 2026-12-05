<script setup lang="ts">
    import { inject } from 'vue';
    import { trans } from 'laravel-vue-i18n';
    import type { FieldConfig, RepeaterFieldConfig, SelectFieldConfig } from '../core';
    import { emptyRepeaterRow } from '../core/builder';
    import { labelId } from '../core/ids';
    import { SK_FORM_RENDER_CTX, colSpanClassMap, colsClassMap } from '../core/renderContext';
    import SkFormFieldRenderer from '../SkFormFieldRenderer.vue';
    import type { RenderCtx } from '../SkFormFieldRenderer.vue';

    type Row = Record<string, unknown>;

    interface Props {
        field: RepeaterFieldConfig;
        modelValue: unknown;
        /** Per-row child errors, `<key>.<i>.` prefix already stripped (index = row). */
        errors?: Record<string, string>[];
        disabled?: boolean;
    }

    const props = withDefaults(defineProps<Props>(), {
        errors: undefined,
        disabled: false,
    });

    const emit = defineEmits<{
        update: [Row[]];
    }>();

    const INLINE_LABEL_TYPES = new Set(['checkbox', 'toggle-button', 'toggle-switch']);

    const rows = computed<Row[]>(() => (Array.isArray(props.modelValue) ? (props.modelValue as Row[]) : []));

    const cols = computed(() => {
        const n = props.field.cols ?? props.field.fields.length;
        return Math.min(Math.max(n, 1), 12);
    });
    const gridClass = computed(() => colsClassMap[cols.value] ?? 'grid-cols-1');

    const rootCtx = inject(SK_FORM_RENDER_CTX, null);
    const processing = computed(() => rootCtx?.value.processing === true);

    // Row structure is frozen while a submission is in flight: the 422 that comes
    // back is indexed by the order that was submitted.
    const locked = computed(() => props.disabled || processing.value);
    const canAdd = computed(
        () => !locked.value && (props.field.max === undefined || rows.value.length < props.field.max),
    );
    const canRemove = computed(() => !locked.value && rows.value.length > (props.field.min ?? 0));
    const canSort = computed(() => props.field.sortable === true && !locked.value);

    // ── Stable row identity ─────────────────────────────────────────────────────
    // A local uid list permuted in lockstep with the rows. Index keys would
    // re-bind input state to the wrong row on reorder/remove; a uid stored IN the
    // row would leak into the payload and isDirty.
    let uid = 0;
    const rowIds = ref<number[]>([]);

    // Side effect: keeps the uid list as long as the rows when the value is
    // replaced from outside (load, reset). Own operations update both in
    // lockstep first, so the lengths already match and this is a no-op.
    watch(
        () => rows.value.length,
        (len) => {
            const ids = rowIds.value;
            if (ids.length === len) return;
            rowIds.value =
                len > ids.length
                    ? [...ids, ...Array.from({ length: len - ids.length }, () => ++uid)]
                    : ids.slice(0, len);
        },
        { immediate: true },
    );

    // Errors arrive indexed by the row POSITION at submit time (`items.0.price`).
    // Snapshot which row id owned each index when they arrived, so a later
    // move/remove keeps every message on the row it was raised for (a removed
    // row's errors simply disappear). Keyed on content: the parent rebuilds the
    // array on every render, and re-snapshotting then would undo the remap.
    // A submission that ends re-snapshots too, so a second 422 with identical
    // content (but raised for the rows' new order) is not mapped by the old one.
    const errorOwners = ref<number[]>([]);
    watch(
        [() => JSON.stringify(props.errors ?? []), processing],
        ([, busy]) => {
            if (!busy) errorOwners.value = [...rowIds.value];
        },
        { immediate: true },
    );

    // ── Immutable row operations ────────────────────────────────────────────────

    function updateCell(index: number, childKey: string, value: unknown): void {
        emit(
            'update',
            rows.value.map((row, i) => (i === index ? { ...row, [childKey]: value } : row)),
        );
    }

    function addRow(): void {
        if (!canAdd.value) return;
        rowIds.value = [...rowIds.value, ++uid];
        emit('update', [...rows.value, emptyRepeaterRow(props.field.fields)]);
    }

    function removeRow(index: number): void {
        if (!canRemove.value) return;
        rowIds.value = rowIds.value.filter((_, i) => i !== index);
        emit(
            'update',
            rows.value.filter((_, i) => i !== index),
        );
    }

    function moveItem<T>(list: T[], from: number, to: number): T[] {
        const next = [...list];
        const [item] = next.splice(from, 1);
        next.splice(to, 0, item);
        return next;
    }

    function moveRow(from: number, to: number): void {
        if (!canSort.value || from === to || to < 0 || to >= rows.value.length) return;
        rowIds.value = moveItem(rowIds.value, from, to);
        emit('update', moveItem(rows.value, from, to));
    }

    // Keyboard reorder: the moved row's DOM node is re-inserted, which drops
    // focus — put it back on the same control (or its sibling once disabled).
    const rootEl = ref<HTMLElement | null>(null);

    function moveByKeyboard(index: number, dir: -1 | 1): void {
        const id = rowIds.value[index];
        moveRow(index, index + dir);
        void nextTick(() => {
            const row = rootEl.value?.querySelector(`[data-row-id="${id}"]`);
            const target =
                row?.querySelector(`[data-move="${dir}"]:not(:disabled)`) ??
                row?.querySelector(`[data-move="${-dir}"]:not(:disabled)`);
            (target as HTMLElement | null | undefined)?.focus();
        });
    }

    // ── Native drag & drop (handle only — a draggable row hijacks text selection) ──

    const dragIndex = ref<number | null>(null);
    const dropIndex = ref<number | null>(null);

    function onDragStart(index: number, event: DragEvent): void {
        dragIndex.value = index;
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            // Firefox needs data for the drag to start.
            event.dataTransfer.setData('text/plain', String(index));
        }
    }

    function onDragEnter(index: number): void {
        if (dragIndex.value !== null) dropIndex.value = index;
    }

    function onDrop(index: number): void {
        if (dragIndex.value !== null) moveRow(dragIndex.value, index);
        onDragEnd();
    }

    function onDragEnd(): void {
        dragIndex.value = null;
        dropIndex.value = null;
    }

    function rowStateClass(index: number): string {
        if (dragIndex.value === index) return 'border-surface-200 dark:border-surface-700 opacity-50';
        if (dropIndex.value === index) return 'border-primary bg-surface-50 dark:bg-surface-800';
        return 'border-surface-200 dark:border-surface-700';
    }

    // ── Per-row render context ──────────────────────────────────────────────────
    // Each child is cloned per row with key `<key>.<i>.<child>`: ids/labels stay
    // unique across rows and the key equals Laravel's error path. The row ctx
    // maps it back to `rows[i][child]`.

    const childByKey = computed(() => new Map(props.field.fields.map((c) => [c.key, c])));

    /** Standalone fallback (SkFormInput used outside SkForm): static options only. */
    const fallbackCtx = computed<RenderCtx>(() => ({
        config: { layout: 'vertical', cols: cols.value, fields: [] },
        getValue: () => undefined,
        setValue: () => {},
        getOptions: (f) => (f as SelectFieldConfig).options ?? [],
        isVisible: () => true,
        isDisabled: () => props.disabled,
        isLoading: () => false,
        optionError: () => false,
        hasInlineLabel: (f) => INLINE_LABEL_TYPES.has(f.type),
        hasInlineFieldLabel: (f) => !INLINE_LABEL_TYPES.has(f.type) && f.labelPlacement === 'inline',
        isControlRight: (f) => f.controlPosition === 'right',
        isTranslatableField: () => false,
        displayLabel: (f) => (f.translateLabel === false ? f.label : trans(f.label)),
        translatableErrorsFor: () => undefined,
        activeErrors: {},
        colsClassMap,
        colSpanClassMap,
        currentValues: {},
    }));

    function rowPrefix(index: number): string {
        return `${props.field.key}.${index}.`;
    }

    const rowFields = computed<FieldConfig[][]>(() =>
        rows.value.map((_, i) =>
            props.field.fields.map((c) => ({ ...c, key: `${rowPrefix(i)}${c.key}` }) as FieldConfig),
        ),
    );

    const rowCtxs = computed<RenderCtx[]>(() => {
        const base = rootCtx?.value ?? fallbackCtx.value;
        return rows.value.map((row, i) => {
            const prefix = rowPrefix(i);
            const childKey = (k: string): string => (k.startsWith(prefix) ? k.slice(prefix.length) : k);
            const original = (f: FieldConfig): FieldConfig => childByKey.value.get(childKey(f.key)) ?? f;
            const errorIndex = errorOwners.value.indexOf(rowIds.value[i]);
            const rowErrors = (errorIndex >= 0 ? props.errors?.[errorIndex] : undefined) ?? {};
            return {
                ...base,
                config: { ...base.config, layout: 'vertical', cols: cols.value },
                getValue: (k) => row[childKey(k)],
                setValue: (k, v) => updateCell(i, childKey(k), v),
                getOptions: (f) => base.getOptions(original(f)),
                isVisible: (f) => (f.visible ? f.visible(row) : true),
                isDisabled: (f) => props.disabled || (f.disabled ? f.disabled(row) : false),
                isLoading: () => false,
                optionError: () => false,
                isTranslatableField: () => false,
                translatableErrorsFor: () => undefined,
                repeaterErrorsFor: () => undefined,
                activeErrors: Object.fromEntries(Object.entries(rowErrors).map(([k, v]) => [`${prefix}${k}`, v])),
                currentValues: row,
            };
        });
    });

    function childSpanClass(child: FieldConfig): string | undefined {
        if (!child.colSpan) return undefined;
        return colSpanClassMap[Math.min(Math.max(child.colSpan, 1), cols.value)];
    }

    const addLabel = computed(() => trans(props.field.addLabel ?? 'sk-common.add_row'));
    const addWrapClass = computed(() =>
        rows.value.length === 0
            ? 'flex justify-center rounded-md border border-dashed border-surface-300 p-4 dark:border-surface-600'
            : 'flex',
    );
</script>

<template>
    <div
        :id="field.key"
        ref="rootEl"
        role="group"
        :aria-labelledby="labelId(field)"
        class="sk-fb__repeater flex w-full flex-col gap-3"
    >
        <div
            v-for="(_row, i) in rows"
            :key="rowIds[i] ?? `row-${i}`"
            :data-row-id="rowIds[i]"
            class="sk-fb__repeater-row flex items-start gap-2 rounded-md border p-3 transition-colors"
            :class="rowStateClass(i)"
            @dragenter.prevent="onDragEnter(i)"
            @dragover.prevent
            @drop.prevent="onDrop(i)"
        >
            <span
                v-if="canSort"
                class="sk-fb__repeater-handle flex shrink-0 cursor-grab self-center px-1 text-surface-400 dark:text-surface-500"
                draggable="true"
                aria-hidden="true"
                @dragstart="onDragStart(i, $event)"
                @dragend="onDragEnd"
            >
                <i class="pi pi-bars" />
            </span>

            <div class="sk-fb__grid min-w-0 flex-1" :class="gridClass">
                <template v-for="child in rowFields[i]" :key="child.key">
                    <SkFormFieldRenderer v-if="child.hidden" :field="child" :ctx="rowCtxs[i]" />
                    <div
                        v-else-if="rowCtxs[i].isVisible(child)"
                        class="sk-fb__section-field"
                        :class="[child.cssClass, childSpanClass(child)]"
                    >
                        <SkFormFieldRenderer :field="child" :ctx="rowCtxs[i]" />
                    </div>
                </template>
            </div>

            <div class="sk-fb__repeater-actions flex shrink-0 items-center gap-0.5 self-center">
                <template v-if="field.sortable">
                    <Button
                        v-tooltip.top="$t('sk-common.move_up')"
                        type="button"
                        icon="pi pi-arrow-up"
                        severity="secondary"
                        variant="text"
                        size="small"
                        data-move="-1"
                        :disabled="!canSort || i === 0"
                        :aria-label="$t('sk-common.move_up')"
                        @click="moveByKeyboard(i, -1)"
                    />
                    <Button
                        v-tooltip.top="$t('sk-common.move_down')"
                        type="button"
                        icon="pi pi-arrow-down"
                        severity="secondary"
                        variant="text"
                        size="small"
                        data-move="1"
                        :disabled="!canSort || i === rows.length - 1"
                        :aria-label="$t('sk-common.move_down')"
                        @click="moveByKeyboard(i, 1)"
                    />
                </template>
                <Button
                    v-tooltip.top="$t('sk-common.remove_row')"
                    type="button"
                    icon="pi pi-trash"
                    severity="danger"
                    variant="text"
                    size="small"
                    data-action="remove"
                    :disabled="!canRemove"
                    :aria-label="$t('sk-common.remove_row')"
                    @click="removeRow(i)"
                />
            </div>
        </div>

        <div :class="addWrapClass">
            <Button
                type="button"
                :label="addLabel"
                icon="pi pi-plus"
                severity="secondary"
                outlined
                size="small"
                data-action="add"
                :disabled="!canAdd"
                @click="addRow"
            />
        </div>
    </div>
</template>
