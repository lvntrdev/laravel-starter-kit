<script setup lang="ts">
    /**
     * Select / MultiSelect whose options are searched on the server while the user
     * types. Everything not declared as a prop here (`disabled`, `invalid`, `pt`,
     * `input-id`, `show-clear`, …) falls through to the PrimeVue control.
     */
    import MultiSelect from 'primevue/multiselect';
    import Select from 'primevue/select';
    import { trans } from 'laravel-vue-i18n';
    import { useApi } from '@/composables/useApi';
    import { resolveRemoteOptions, searchRemoteOptions, type RemoteOption } from '../utils/remoteOptions';

    interface Props {
        modelValue: unknown;
        /** Search endpoint; null while a field it depends on is still empty. */
        url: string | null;
        multiple?: boolean;
        optionLabel?: string;
        optionValue?: string;
        placeholder?: string;
    }

    const props = withDefaults(defineProps<Props>(), {
        multiple: false,
        optionLabel: 'label',
        optionValue: 'value',
        placeholder: undefined,
    });

    const emit = defineEmits<{
        'update:modelValue': [value: unknown];
        /** Single mode: the option behind the new value, null when cleared. */
        picked: [option: RemoteOption | null];
    }>();

    const api = useApi();

    const query = ref('');
    const results = ref<RemoteOption[]>([]);
    const searching = ref(false);
    const searchFailed = ref(false);
    const resolving = ref(false);

    /** Every option seen so far by its value: the source of the selected labels. */
    const known = shallowReactive(new Map<string, RemoteOption>());

    const idOf = (option: RemoteOption): string => String(option[props.optionValue]);

    const selectedValues = computed<unknown[]>(() => {
        if (props.multiple) return Array.isArray(props.modelValue) ? props.modelValue : [];

        return props.modelValue === null || props.modelValue === undefined || props.modelValue === ''
            ? []
            : [props.modelValue];
    });

    /**
     * What PrimeVue renders. It reads the selected label from `options`, so a selected
     * value the current results do not contain is put on top. Selected rows keep the
     * model's own value: PrimeVue compares strictly and the server may say 5 for "5".
     *
     * PrimeVue also filters `options` by the typed text itself, which would hide a row
     * the server matched on another column. Every row carries that text in
     * `searchText`, the only field it filters on, so all of them pass.
     */
    const options = computed<RemoteOption[]>(() => {
        const selected = new Map(
            selectedValues.value.map((value) => {
                const id = String(value);
                const option = known.get(id) ?? {
                    [props.optionLabel]: resolving.value ? trans('sk-common.loading') : id,
                };

                return [id, { ...option, [props.optionValue]: value }];
            }),
        );
        const found = results.value.map((option) => {
            const id = idOf(option);
            const current = selected.get(id);
            selected.delete(id);

            return current ?? option;
        });

        return [...selected.values(), ...found].map((option) => ({ ...option, searchText: query.value }));
    });

    const emptyText = computed(() => {
        if (searching.value) return trans('sk-common.loading');

        return searchFailed.value ? trans('sk-common.options_load_error') : undefined;
    });

    // ── Search ──────────────────────────────────────────────────────────────────

    /** Only the latest request may write: a slow earlier answer is dropped. */
    let searchToken = 0;

    async function search(): Promise<void> {
        const token = ++searchToken;

        if (!props.url) {
            results.value = [];
            searching.value = false;
            return;
        }

        searching.value = true;
        searchFailed.value = false;

        try {
            const rows = await searchRemoteOptions(api.get, props.url, query.value.trim());
            if (token !== searchToken) return;
            rows.forEach((row) => known.set(idOf(row), row));
            results.value = rows;
        } catch {
            // useApi has already shown the error.
            if (token !== searchToken) return;
            results.value = [];
            searchFailed.value = true;
        } finally {
            if (token === searchToken) searching.value = false;
        }
    }

    const searchSoon = useDebounceFn(search, 300);

    function onFilter(event: { value: string }): void {
        query.value = event.value ?? '';
        // From now on, not from the delayed search(): an answer to the previous text
        // arriving in between would be listed as a match for the new one.
        searchToken++;
        searching.value = true;
        void searchSoon();
    }

    function onOpen(): void {
        query.value = '';
        void search();
    }

    // ── Labels of the selected values ───────────────────────────────────────────

    let resolveToken = 0;

    async function resolveSelected(): Promise<void> {
        const missing = selectedValues.value.filter((value) => !known.has(String(value)));
        const token = ++resolveToken;

        resolving.value = false;
        if (!props.url || missing.length === 0) return;

        resolving.value = true;
        try {
            const rows = await resolveRemoteOptions(api.get, props.url, missing);
            if (token === resolveToken) rows.forEach((row) => known.set(idOf(row), row));
        } catch {
            // useApi has already shown the error; the raw value stays visible.
        } finally {
            if (token === resolveToken) resolving.value = false;
        }
    }

    onMounted(resolveSelected);
    watch(() => selectedValues.value.map(String).join('\n'), resolveSelected);
    watch(
        () => props.url,
        () => {
            // Another parent record: none of the old options apply.
            searchToken++;
            searching.value = false;
            known.clear();
            results.value = [];
            void resolveSelected();
        },
    );

    function update(value: unknown): void {
        emit('update:modelValue', value);
        if (!props.multiple) emit('picked', known.get(String(value)) ?? null);
    }
</script>

<template>
    <MultiSelect
        v-if="multiple"
        :model-value="(modelValue as unknown[] | null)"
        display="chip"
        :options="options"
        :option-label="optionLabel"
        :option-value="optionValue"
        :placeholder="placeholder"
        filter
        :filter-fields="['searchText']"
        reset-filter-on-hide
        :show-toggle-all="false"
        :loading="searching || resolving"
        :empty-message="emptyText"
        :empty-filter-message="emptyText"
        @update:model-value="update"
        @before-show="onOpen"
        @filter="onFilter"
    />
    <Select
        v-else
        :model-value="modelValue"
        :options="options"
        :option-label="optionLabel"
        :option-value="optionValue"
        :placeholder="placeholder"
        filter
        :filter-fields="['searchText']"
        reset-filter-on-hide
        :loading="searching || resolving"
        :empty-message="emptyText"
        :empty-filter-message="emptyText"
        @update:model-value="update"
        @before-show="onOpen"
        @filter="onFilter"
    />
</template>
