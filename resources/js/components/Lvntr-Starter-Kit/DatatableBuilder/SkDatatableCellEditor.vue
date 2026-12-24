<script setup lang="ts">
    import { trans } from 'laravel-vue-i18n';
    import { useId } from 'vue';
    import type { EditableType, FilterOption } from './core';

    /** The value a cell sends: an empty input is always `null`. */
    type CellValue = string | number | null;

    interface Props {
        type: EditableType;
        /** The row's present value. */
        value: unknown;
        /** Column label: the accessible name of the control. */
        label: string;
        options?: FilterOption[];
        controlProps?: Record<string, unknown>;
        saving?: boolean;
        error?: string;
    }

    const props = withDefaults(defineProps<Props>(), {
        options: () => [],
        controlProps: () => ({}),
        saving: false,
        error: '',
    });

    const emit = defineEmits<{ save: [value: CellValue]; cancel: [] }>();

    const rootRef = ref<HTMLElement | null>(null);
    const errorId = `sk-dt-editor-${useId()}`;

    function normalize(value: unknown): CellValue {
        if (value === null || value === undefined || value === '') return null;
        if (props.type === 'number') {
            const number = String(value).trim() === '' ? NaN : Number(value);
            return Number.isFinite(number) ? number : null;
        }
        if (props.type === 'select') {
            return typeof value === 'boolean' ? Number(value) : (value as string | number);
        }
        return String(value);
    }

    const initial = normalize(props.value);
    const draft = ref<CellValue>(initial);

    /** `1` and `"1"` name the same option. */
    function isSame(a: CellValue, b: CellValue): boolean {
        return a === null || b === null ? a === b : String(a) === String(b);
    }

    const isDirty = computed(() => !isSame(draft.value, initial));

    // ── Number ───────────────────────────────────────────────────────────────────
    // InputNumber reports a value the user never typed: on blur it re-reads its own
    // formatted (rounded, clamped) text. Only what follows a real input counts.
    let numberTouched = false;

    function onNumberInput(value: unknown): void {
        numberTouched = true;
        draft.value = normalize(value);
    }

    function onNumberCommit(value: unknown): void {
        if (numberTouched) draft.value = normalize(value);
    }

    // ── Select ───────────────────────────────────────────────────────────────────

    const translatedOptions = computed(() => props.options.map((o) => ({ ...o, label: trans(o.label) })));
    const selected = computed(() => props.options.find((o) => isSame(normalize(o.value), draft.value))?.value ?? null);
    let listOpen = false;

    function setListOpen(open: boolean): void {
        listOpen = open;
    }

    // ── Accessibility ────────────────────────────────────────────────────────────

    const describedBy = computed(() => (props.error ? errorId : undefined));

    /** InputNumber and Select keep their focusable element inside: reach it through `pt`, over the caller's own. */
    const controlPt = computed(() => {
        const own = (props.controlProps.pt ?? {}) as Record<string, Record<string, unknown> | undefined>;
        const aria = { 'aria-describedby': describedBy.value };

        return props.type === 'number'
            ? { ...own, pcInputText: { ...own.pcInputText, root: { ...(own.pcInputText?.root as object), ...aria } } }
            : { ...own, label: { ...own.label, ...aria } };
    });

    const disabled = computed(() => props.saving || props.controlProps.disabled === true);

    function focus(): void {
        const control = rootRef.value?.querySelector<HTMLElement>('input, [role="combobox"]');
        control?.focus();
        if (control instanceof HTMLInputElement) control.select();
        // The browser reveals only the input: on a phone the buttons would stay outside the table's scroll area.
        rootRef.value?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
    }

    onMounted(focus);

    // A disabled control loses the focus: give it back once the save has failed,
    // unless the user has moved on.
    watch(
        () => props.saving,
        async (saving) => {
            if (saving) return;
            await nextTick();
            const active = document.activeElement;
            if (!active || active === document.body || rootRef.value?.contains(active)) focus();
        },
    );

    // ── Save / cancel ────────────────────────────────────────────────────────────

    function save(): void {
        if (props.saving) return;
        if (isDirty.value) emit('save', draft.value);
        else emit('cancel');
    }

    function cancel(): void {
        if (!props.saving) emit('cancel');
    }

    /**
     * Capture phase: a closed Select opens its list on Enter and stops Escape itself.
     * While the list is open both keys belong to it.
     */
    function onKeydownCapture(event: KeyboardEvent): void {
        if (event.isComposing || listOpen) return;

        if (event.key === 'Escape') {
            // Also keeps a surrounding dialog open.
            event.preventDefault();
            event.stopPropagation();
            cancel();
        } else if (event.key === 'Enter' && props.type === 'select' && !isButton(event.target)) {
            event.preventDefault();
            event.stopPropagation();
            save();
        }
    }

    /** Bubble phase: InputNumber has committed its value by now. */
    function onKeydown(event: KeyboardEvent): void {
        if (event.key !== 'Enter' || event.isComposing || props.type === 'select' || isButton(event.target)) return;
        // Never submits a surrounding form.
        event.preventDefault();
        save();
    }

    function isButton(target: EventTarget | null): boolean {
        return target instanceof HTMLElement && target.closest('button') !== null;
    }

    defineExpose({ isDirty: (): boolean => isDirty.value, focus });
</script>

<template>
    <div
        ref="rootRef"
        class="sk-dt-editor"
        @keydown.capture="onKeydownCapture"
        @keydown="onKeydown"
    >
        <div class="sk-dt-editor__row">
            <InputText
                v-if="type === 'text'"
                v-bind="controlProps"
                :model-value="(draft as string) ?? ''"
                size="small"
                class="sk-dt-editor__control"
                :aria-label="label"
                :aria-describedby="describedBy"
                :disabled="disabled"
                :invalid="!!error"
                @update:model-value="(value) => (draft = normalize(value))"
            />
            <InputNumber
                v-else-if="type === 'number'"
                v-bind="controlProps"
                :model-value="initial as number"
                size="small"
                class="sk-dt-editor__control"
                :aria-label="label"
                :pt="controlPt"
                :disabled="disabled"
                :invalid="!!error"
                @input="(event) => onNumberInput(event.value)"
                @update:model-value="onNumberCommit"
            />
            <Select
                v-else
                v-bind="controlProps"
                :model-value="selected"
                :options="translatedOptions"
                option-label="label"
                option-value="value"
                size="small"
                class="sk-dt-editor__control"
                :aria-label="label"
                :pt="controlPt"
                :disabled="disabled"
                :invalid="!!error"
                @update:model-value="(value) => (draft = normalize(value))"
                @before-show="setListOpen(true)"
                @before-hide="setListOpen(false)"
            />
            <Button
                icon="pi pi-check"
                size="small"
                :loading="saving"
                :aria-label="$t('sk-button.save')"
                @click="save"
            />
            <Button
                icon="pi pi-times"
                size="small"
                severity="secondary"
                variant="text"
                :disabled="saving"
                :aria-label="$t('sk-button.cancel')"
                @click="cancel"
            />
        </div>
        <small v-if="error" :id="errorId" class="sk-dt-editor__error" role="alert">{{ error }}</small>
    </div>
</template>
