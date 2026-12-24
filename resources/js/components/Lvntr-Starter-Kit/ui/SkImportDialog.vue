<script setup lang="ts">
    /**
     * SkImportDialog
     *
     * CSV import for a table: pick a file, match its columns, read the errors,
     * confirm. The file is sent twice (preview and import) and every check runs on
     * the server. Opened by `DB.table().importable(key)`; `importKey` is registered
     * with `DatatableImports::register()`.
     *
     * Own <Dialog>, not useDialog(): that one is a single global host.
     */
    import { trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import Dialog from 'primevue/dialog';
    import Message from 'primevue/message';
    import Select from 'primevue/select';
    import { useToast } from 'primevue/usetoast';
    import { computed, ref, useId, watch } from 'vue';
    import { ApiError, useApi } from '@/composables/useApi';
    import { withBasePath } from '@/composables/useBasePath';

    interface ImportColumn {
        key: string;
        label: string;
        required: boolean;
    }

    interface ImportPreview {
        headers: string[];
        /** Column key → header index; unmapped columns are absent. */
        mapping: Record<string, number>;
        /** Labels of the required columns that are not mapped. */
        missing: string[];
        rows: number;
        sample: Record<string, string | null>[];
        /** Keyed `rows.{row}.{column}`; capped by the server, `error_count` is the full count. */
        errors: Record<string, string[]>;
        error_count: number;
    }

    interface Failure {
        text: string;
        /** Repeats the failed request; null when only another file or mapping can help. */
        retry: (() => void) | null;
    }

    interface Props {
        importKey: string;
    }

    const props = defineProps<Props>();
    const visible = defineModel<boolean>('visible', { required: true });
    const emit = defineEmits<{
        /** The rows were written; the host refreshes its list. */
        imported: [count: number];
    }>();

    /** A refused import can list an error for every row of the file. */
    const MAX_SHOWN_ERRORS = 100;

    // Errors are shown inside the dialog, next to what caused them.
    const api = useApi({ toast: false });
    const id = useId();

    let toast: ReturnType<typeof useToast> | null = null;
    try {
        toast = useToast();
    } catch {
        // No ToastService in this app — the import works without it
    }

    const baseUrl = computed(() => `/datatable-imports/${encodeURIComponent(props.importKey)}`);
    const templateUrl = computed(() => withBasePath(`${baseUrl.value}/template`));

    const columns = ref<ImportColumn[]>([]);
    const file = ref<File | null>(null);
    const headers = ref<string[]>([]);
    const mapping = ref<Record<string, number | null>>({});
    /** Server's verdict on the current file and mapping; null until there is one. */
    const preview = ref<ImportPreview | null>(null);
    const failure = ref<Failure | null>(null);
    const previewing = ref(false);
    const importing = ref(false);
    const dragOver = ref(false);

    // ── Requests ────────────────────────────────────────────────────────────────

    /** Only the latest request of a kind may write: a slow earlier answer is dropped. */
    let columnsToken = 0;
    let previewToken = 0;

    function describeFailure(error: unknown, retry: Failure['retry'] = null): Failure {
        if (!(error instanceof ApiError)) return { text: trans('sk-message.network_error'), retry };

        const { errors } = error.body;
        return {
            text: errors?.file?.[0] ?? errors?.mapping?.[0] ?? error.message,
            retry: error.status === 422 ? null : retry,
        };
    }

    async function loadColumns(): Promise<void> {
        const token = ++columnsToken;
        failure.value = null;

        try {
            const response = await api.get<{ columns: ImportColumn[] }>(baseUrl.value);
            if (token === columnsToken) columns.value = response.columns;
        } catch (error) {
            if (token === columnsToken) failure.value = describeFailure(error, () => void loadColumns());
        }
    }

    function formData(withMapping: boolean): FormData {
        const body = new FormData();
        body.append('file', file.value!);
        if (withMapping) {
            // Unmapped columns are sent too: without any `mapping` field the server would guess again.
            for (const { key } of columns.value) body.append(`mapping[${key}]`, String(mapping.value[key] ?? ''));
        }
        return body;
    }

    /** Without a mapping the server matches the headers itself. */
    async function loadPreview(withMapping: boolean): Promise<void> {
        const token = ++previewToken;
        previewing.value = true;
        failure.value = null;
        // They failed to load when the dialog opened; the mapping cannot be shown without them.
        if (!columns.value.length) void loadColumns();

        try {
            const response = await api.post<ImportPreview>(`${baseUrl.value}/preview`, formData(withMapping));
            if (token !== previewToken) return;
            headers.value = response.headers;
            mapping.value = { ...response.mapping };
            preview.value = response;
        } catch (error) {
            if (token !== previewToken) return;
            // The old verdict belongs to another mapping: it must not enable the import.
            preview.value = null;
            failure.value = describeFailure(error, () => void loadPreview(withMapping));
        } finally {
            if (token === previewToken) previewing.value = false;
        }
    }

    async function runImport(): Promise<void> {
        if (!canImport.value) return;
        importing.value = true;
        failure.value = null;

        try {
            const { imported } = await api.post<{ imported: number }>(baseUrl.value, formData(true));
            toast?.add({
                severity: 'success',
                summary: '',
                detail: trans('sk-datatable.import_success', { count: String(imported) }),
                group: 'bc',
                life: 5000,
            });
            emit('imported', imported);
            visible.value = false;
        } catch (error) {
            const rowErrors = Object.entries((error instanceof ApiError && error.body.errors) || {}).filter(([key]) =>
                key.startsWith('rows.'),
            );

            if (rowErrors.length && preview.value) {
                preview.value = {
                    ...preview.value,
                    errors: Object.fromEntries(rowErrors),
                    error_count: rowErrors.length,
                };
            } else {
                // The import button stays enabled after a failure that is not about the file.
                failure.value = describeFailure(error);
                if (error instanceof ApiError && error.status === 422) preview.value = null;
            }
        } finally {
            importing.value = false;
        }
    }

    // ── File and mapping ────────────────────────────────────────────────────────

    function clearFile(): void {
        previewToken++;
        previewing.value = false;
        file.value = null;
        headers.value = [];
        mapping.value = {};
        preview.value = null;
    }

    function chooseFile(chosen: File | null | undefined): void {
        dragOver.value = false;
        if (!chosen || importing.value) return;
        clearFile();
        file.value = chosen;
        void loadPreview(false);
    }

    function onFileInput(event: Event): void {
        const input = event.target as HTMLInputElement;
        const chosen = input.files?.[0];
        // Picking the same, corrected file again must fire `change` too.
        input.value = '';
        chooseFile(chosen);
    }

    function mapColumn(key: string, index: number | null): void {
        const next = { ...mapping.value };
        // The server refuses one header for two columns: the latest choice wins.
        for (const other of Object.keys(next)) {
            if (index !== null && next[other] === index) next[other] = null;
        }
        next[key] = index;
        mapping.value = next;
        void loadPreview(true);
    }

    // `immediate`: the host mounts this dialog already open. Another key is
    // another table: a file checked for the old one must not be sent to it.
    watch(
        [visible, () => props.importKey],
        ([open]) => {
            columns.value = [];
            columnsToken++;
            clearFile();
            failure.value = null;
            dragOver.value = false;
            if (open) void loadColumns();
        },
        { immediate: true },
    );

    /** Closing during the import would hide its outcome. */
    function onVisibleChange(open: boolean): void {
        if (!importing.value) visible.value = open;
    }

    // ── View ────────────────────────────────────────────────────────────────────

    const canImport = computed(
        () =>
            preview.value !== null &&
            columns.value.length > 0 &&
            // The server refuses an import without a single mapped column.
            Object.keys(preview.value.mapping).length > 0 &&
            preview.value.missing.length === 0 &&
            preview.value.error_count === 0 &&
            preview.value.rows > 0 &&
            !previewing.value &&
            !importing.value,
    );

    const headerOptions = computed(() => [
        { label: trans('sk-datatable.import_not_mapped'), value: null },
        // By index: headers can be blank or repeated.
        ...headers.value.map((header, index) => ({ label: header || `#${index + 1}`, value: index })),
    ]);

    /** The sample rows carry only the mapped columns. */
    const sampleColumns = computed(() => {
        const mapped = preview.value?.mapping ?? {};
        return columns.value.filter(({ key }) => mapped[key] !== undefined);
    });

    const shownErrors = computed(() =>
        Object.entries(preview.value?.errors ?? {})
            .slice(0, MAX_SHOWN_ERRORS)
            .map(([key, messages]) => {
                // `rows.{row}.{column}`, or `rows.{row}` when the whole row was refused.
                const [, row = '', column = ''] = /^rows\.(\d+)(?:\.(.+))?$/.exec(key) ?? [];
                return {
                    key,
                    row: trans('sk-datatable.import_row', { row }),
                    column: columns.value.find((c) => c.key === column)?.label ?? column,
                    message: messages.join(' '),
                };
            }),
    );
</script>

<template>
    <Dialog
        :visible="visible"
        :header="trans('sk-datatable.import_title')"
        modal
        :closable="!importing"
        :draggable="false"
        :style="{ width: '48rem' }"
        :breakpoints="{ '820px': '95vw' }"
        :pt="{ mask: { class: 'sk-dlg__mask--dark' } }"
        @update:visible="onVisibleChange"
    >
        <div class="flex flex-col gap-5" :aria-busy="previewing || importing">
            <div class="flex flex-col gap-2">
                <label
                    :for="`${id}-file`"
                    class="sk-fb__upload-zone focus-within:outline-2 focus-within:-outline-offset-2 focus-within:outline-primary-500"
                    :class="{
                        'sk-fb__upload-zone--dragover': dragOver,
                        'sk-fb__upload-zone--disabled': importing,
                    }"
                    @dragenter.prevent="dragOver = true"
                    @dragover.prevent="dragOver = true"
                    @dragleave="dragOver = false"
                    @drop.prevent="chooseFile($event.dataTransfer?.files[0])"
                >
                    <span class="sk-fb__upload-inner">
                        <span class="sk-fb__upload-icon"><i class="pi pi-cloud-upload" aria-hidden="true" /></span>
                        <span class="sk-fb__upload-text max-w-full break-all text-center">
                            {{ file ? file.name : trans('sk-datatable.import_drop_file') }}
                        </span>
                        <span class="text-sm font-medium text-primary-600 dark:text-primary-400">
                            {{ trans('sk-datatable.import_choose_file') }}
                        </span>
                    </span>
                    <!-- Visually hidden, not `hidden`: it has to take keyboard focus. -->
                    <input
                        :id="`${id}-file`"
                        type="file"
                        class="sr-only"
                        accept=".csv,.txt"
                        autofocus
                        :disabled="importing"
                        @change="onFileInput"
                    >
                </label>
                <a
                    :href="templateUrl"
                    class="inline-flex items-center gap-2 self-start text-sm font-medium text-primary-600 hover:underline dark:text-primary-400"
                >
                    <i class="pi pi-download" aria-hidden="true" />
                    {{ trans('sk-datatable.import_download_template') }}
                </a>
            </div>

            <!-- Message carries role="alert" -->
            <Message v-if="failure" severity="error" :closable="false">
                <span class="flex flex-wrap items-center gap-3">
                    {{ failure.text }}
                    <Button
                        v-if="failure.retry"
                        :label="trans('sk-button.retry')"
                        icon="pi pi-refresh"
                        size="small"
                        severity="danger"
                        outlined
                        @click="failure.retry()"
                    />
                </span>
            </Message>

            <p v-if="previewing && !headers.length" class="flex items-center gap-2 text-sm text-surface-500" role="status">
                <i class="pi pi-spin pi-spinner" aria-hidden="true" />
                {{ trans('sk-common.loading') }}
            </p>

            <section v-if="headers.length && columns.length" :aria-labelledby="`${id}-mapping`">
                <h3 :id="`${id}-mapping`" class="mb-3 flex items-center gap-2 text-sm font-semibold">
                    {{ trans('sk-datatable.import_mapping') }}
                    <i v-if="previewing" class="pi pi-spin pi-spinner text-surface-400" aria-hidden="true" />
                </h3>
                <div class="grid gap-x-4 gap-y-3 sm:grid-cols-2">
                    <div v-for="column in columns" :key="column.key" class="flex min-w-0 flex-col gap-1">
                        <span :id="`${id}-col-${column.key}`" class="text-sm font-medium">
                            {{ column.label }}
                            <template v-if="column.required">
                                <span class="text-red-500" aria-hidden="true">*</span>
                                <span class="sr-only">({{ trans('sk-datatable.import_required') }})</span>
                            </template>
                        </span>
                        <Select
                            :model-value="mapping[column.key] ?? null"
                            :options="headerOptions"
                            option-label="label"
                            option-value="value"
                            :placeholder="trans('sk-datatable.import_not_mapped')"
                            :aria-labelledby="`${id}-col-${column.key}`"
                            :disabled="importing"
                            class="w-full"
                            @update:model-value="(index: number | null) => mapColumn(column.key, index)"
                        />
                    </div>
                </div>
            </section>

            <template v-if="preview && columns.length">
                <Message v-if="preview.missing.length" severity="warn" :closable="false">
                    {{ trans('sk-datatable.import_missing_columns', { columns: preview.missing.join(', ') }) }}
                </Message>

                <section v-if="preview.error_count" class="flex flex-col gap-2">
                    <!-- Only the count is announced; the list is read on demand. -->
                    <Message severity="error" :closable="false">
                        {{ trans('sk-datatable.import_error_count', { count: String(preview.error_count) }) }}
                    </Message>
                    <div
                        class="max-h-60 overflow-auto rounded-md border border-surface-200 dark:border-surface-700"
                        tabindex="0"
                        role="region"
                        :aria-label="trans('sk-datatable.import_error_count', { count: String(preview.error_count) })"
                    >
                        <table class="w-full text-sm">
                            <tbody>
                                <tr
                                    v-for="error in shownErrors"
                                    :key="error.key"
                                    class="border-b border-surface-100 align-top last:border-b-0 dark:border-surface-800"
                                >
                                    <th scope="row" class="whitespace-nowrap px-3 py-2 text-left font-medium">
                                        {{ error.row }}
                                    </th>
                                    <td class="px-3 py-2 text-surface-500 dark:text-surface-400">{{ error.column }}</td>
                                    <td class="w-full px-3 py-2">{{ error.message }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="preview.error_count > shownErrors.length" class="text-sm text-surface-500">
                        {{ trans('sk-datatable.import_errors_truncated', { count: String(shownErrors.length) }) }}
                    </p>
                </section>

                <section :aria-labelledby="`${id}-sample`">
                    <div class="mb-2 flex flex-wrap items-baseline justify-between gap-2">
                        <h3 :id="`${id}-sample`" class="text-sm font-semibold">
                            {{ trans('sk-datatable.import_sample') }}
                        </h3>
                        <span class="text-sm text-surface-500" role="status">
                            {{ trans('sk-datatable.import_row_count', { count: String(preview.rows) }) }}
                        </span>
                    </div>
                    <div
                        v-if="preview.sample.length && sampleColumns.length"
                        class="overflow-x-auto rounded-md border border-surface-200 dark:border-surface-700"
                        tabindex="0"
                        role="region"
                        :aria-labelledby="`${id}-sample`"
                    >
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-surface-200 text-surface-500 dark:border-surface-700">
                                    <th
                                        v-for="column in sampleColumns"
                                        :key="column.key"
                                        scope="col"
                                        class="whitespace-nowrap px-3 py-2 text-left font-semibold"
                                    >
                                        {{ column.label }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="(row, index) in preview.sample"
                                    :key="index"
                                    class="border-b border-surface-100 last:border-b-0 dark:border-surface-800"
                                >
                                    <td
                                        v-for="column in sampleColumns"
                                        :key="column.key"
                                        class="max-w-60 truncate px-3 py-2"
                                    >
                                        {{ row[column.key] ?? '–' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </template>
        </div>

        <template #footer>
            <Button
                severity="secondary"
                text
                :label="trans('sk-button.cancel')"
                :disabled="importing"
                @click="visible = false"
            />
            <Button
                icon="pi pi-upload"
                :label="trans('sk-datatable.import_start')"
                :loading="importing"
                :disabled="!canImport"
                @click="runImport"
            />
        </template>
    </Dialog>
</template>
