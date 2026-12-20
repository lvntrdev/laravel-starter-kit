<script setup lang="ts">
    import { ApiError, useApi } from '@/composables/useApi';
    import { useConfirm } from '@/composables/useConfirm';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import { formatDateTime } from '@lvntr/components/utils/datetime';
    import { trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import ProgressBar from 'primevue/progressbar';
    import Select from 'primevue/select';
    import Tag from 'primevue/tag';
    import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

    export interface StorageMigrationReportRow {
        media_id: number;
        status: string;
        key: string | null;
        message: string | null;
    }

    export interface StorageMigrationRun {
        id: number;
        mode: 'migrate' | 'verify';
        from_disk: string | null;
        to_disk: string;
        status: 'pending' | 'running' | 'completed' | 'completed_with_errors' | 'failed';
        total: number;
        processed: number;
        migrated: number;
        skipped: number;
        missing: number;
        mismatched: number;
        failed: number;
        remaining_on_source: number | null;
        report: StorageMigrationReportRow[] | null;
        error: string | null;
        started_at: string | null;
        finished_at: string | null;
    }

    interface StatusPayload {
        active: StorageMigrationRun | null;
        last: StorageMigrationRun | null;
        last_verify: StorageMigrationRun | null;
        disks: { value: string; configured: boolean }[];
        queue_sync: boolean;
        /** rclone is installed on the server. */
        rclone: boolean;
    }

    interface Props {
        /** The current `media_disk`; preselected as the source when configured. */
        currentDisk?: string | null;
    }

    const props = withDefaults(defineProps<Props>(), { currentDisk: null });

    const emit = defineEmits<{ started: [run: StorageMigrationRun] }>();

    // Vendor routes settings.storage-migration.{status,start,verify}
    // (src/routes/storage-migration.php). A vendor page cannot rely on the
    // app's Wayfinder output containing routes added after its last generate,
    // so the paths are pinned here like SkImpersonationBanner's LEAVE_URL.
    const URLS = {
        status: '/settings/storage-migration/status',
        start: '/settings/storage-migration/start',
        verify: '/settings/storage-migration/verify',
    } as const;

    const POLL_MS = 3000;
    const CLI_COMMAND = 'php artisan sk:storage-migrate';

    // Same labels as the driver picker in StorageTab (`do` is Spaces).
    const DISK_LABELS: Record<string, string> = {
        local: 'sk-setting.storage.local',
        do: 'sk-setting.storage.spaces',
        hetzner: 'sk-setting.storage.hetzner',
        r2: 'sk-setting.storage.r2',
        s3: 'sk-setting.storage.s3',
    };

    const TAG_SEVERITY: Record<StorageMigrationRun['status'], string> = {
        pending: 'secondary',
        running: 'info',
        completed: 'success',
        completed_with_errors: 'warn',
        failed: 'danger',
    };

    // Errors are rendered inline; a toast per failed 3s poll would flood the page.
    const api = useApi({ toast: false });
    const { confirmAction } = useConfirm();

    const status = ref<StatusPayload | null>(null);
    const loading = ref(false);
    const loadError = ref(false);
    const busy = ref<'start' | 'verify' | null>(null);
    const actionError = ref<string | null>(null);
    const fromDisk = ref<string | null>(null);
    const toDisk = ref<string | null>(null);

    let timer: ReturnType<typeof setTimeout> | null = null;
    let requestSeq = 0;
    let disposed = false;
    let seeded = false;

    function diskLabel(value: string | null): string {
        if (!value) return '—';
        return DISK_LABELS[value] ? trans(DISK_LABELS[value]) : value;
    }

    function isConfigured(value: string | null): boolean {
        return !!value && !!status.value?.disks.some((disk) => disk.value === value && disk.configured);
    }

    function diskOptions(exclude: string | null) {
        return (status.value?.disks ?? []).map((disk) => ({
            value: disk.value,
            label: disk.configured
                ? diskLabel(disk.value)
                : `${diskLabel(disk.value)} (${trans('sk-storage.ui.not_configured')})`,
            disabled: !disk.configured || disk.value === exclude,
        }));
    }

    const fromOptions = computed(() => diskOptions(null));
    const toOptions = computed(() => diskOptions(fromDisk.value));
    const hasUnconfigured = computed(() => !!status.value?.disks.some((disk) => !disk.configured));
    const queueSync = computed(() => status.value?.queue_sync === true);

    const engineHint = computed(() => {
        if (!status.value?.rclone) return 'sk-storage.ui.rclone_missing';
        return toDisk.value === 'local' ? 'sk-storage.ui.rclone_local_target' : 'sk-storage.ui.rclone_ready';
    });

    const canStart = computed(
        () =>
            !queueSync.value &&
            busy.value === null &&
            isConfigured(fromDisk.value) &&
            isConfigured(toDisk.value) &&
            fromDisk.value !== toDisk.value,
    );
    const canVerify = computed(() => !queueSync.value && busy.value === null && isConfigured(toDisk.value));

    const active = computed(() => status.value?.active ?? null);

    // A pending run (or one that has not counted its rows yet) has no ratio.
    const indeterminate = computed(() => !active.value || active.value.status === 'pending' || active.value.total <= 0);
    const percent = computed(() => {
        const run = active.value;
        if (!run || run.total <= 0) return 0;
        return Math.min(100, Math.round((run.processed / run.total) * 100));
    });

    const resultBlocks = computed(() => {
        const blocks: { key: string; title: string; run: StorageMigrationRun }[] = [];
        const last = status.value?.last ?? null;
        const lastVerify = status.value?.last_verify ?? null;

        if (last) blocks.push({ key: 'last', title: 'sk-storage.ui.last_run', run: last });
        if (lastVerify && lastVerify.id !== last?.id) {
            blocks.push({ key: 'last_verify', title: 'sk-storage.ui.last_verify', run: lastVerify });
        }

        return blocks;
    });

    function counters(run: StorageMigrationRun) {
        const list = [
            { key: 'migrated', value: run.migrated },
            { key: 'skipped', value: run.skipped },
            { key: 'missing', value: run.missing },
            { key: 'mismatched', value: run.mismatched },
            { key: 'failed', value: run.failed },
        ];
        if (run.mode === 'migrate' && run.remaining_on_source !== null) {
            list.push({ key: 'remaining_on_source', value: run.remaining_on_source });
        }
        return list;
    }

    function direction(run: StorageMigrationRun): string {
        return run.from_disk ? `${diskLabel(run.from_disk)} → ${diskLabel(run.to_disk)}` : diskLabel(run.to_disk);
    }

    function runStatusLabel(run: StorageMigrationRun): string {
        return trans(`sk-storage.run_status.${run.status}`);
    }

    function reasonMessage(error: unknown): string {
        if (error instanceof ApiError) {
            // `errors.reason` is a scalar in the I11 contract; tolerate the
            // envelope's `string[]` shape as well.
            const raw = (error.body.errors as Record<string, unknown> | undefined)?.reason;
            const reason = Array.isArray(raw) ? raw[0] : raw;
            if (typeof reason === 'string' && reason !== '') {
                return trans(`sk-storage.reason.${reason}`);
            }
            return error.message;
        }
        return trans('sk-message.network_error');
    }

    function clearTimer(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    // Chained timeout, not an interval: the next poll is armed only after the
    // previous response, so a slow server never stacks requests.
    function schedule(): void {
        clearTimer();
        if (!disposed && status.value?.active) {
            timer = setTimeout(() => void load(), POLL_MS);
        }
    }

    /**
     * First payload only: preselect the last migration's pair (so its target
     * can be verified straight away — `media_disk` already points at it),
     * else the current disk as the source.
     */
    function seedSelection(data: StatusPayload): void {
        if (seeded) return;
        seeded = true;

        const last = data.last;
        if (last?.mode === 'migrate' && isConfigured(last.from_disk) && isConfigured(last.to_disk)) {
            fromDisk.value = last.from_disk;
            toDisk.value = last.to_disk;
        } else if (isConfigured(props.currentDisk)) {
            fromDisk.value = props.currentDisk;
        }
    }

    async function load(): Promise<void> {
        clearTimer();
        const seq = ++requestSeq;
        loading.value = true;

        try {
            const data = await api.get<StatusPayload>(URLS.status);
            if (disposed || seq !== requestSeq) return;
            status.value = data;
            loadError.value = false;
            seedSelection(data);
        } catch {
            if (disposed || seq !== requestSeq) return;
            loadError.value = true;
        } finally {
            if (!disposed && seq === requestSeq) {
                loading.value = false;
                schedule();
            }
        }
    }

    async function submit(kind: 'start' | 'verify', payload: Record<string, string>): Promise<void> {
        busy.value = kind;
        actionError.value = null;

        try {
            const data = await api.post<{ run: StorageMigrationRun }>(URLS[kind], payload);
            if (disposed) return;
            if (status.value) status.value = { ...status.value, active: data.run };
            if (kind === 'start') emit('started', data.run);
            schedule();
        } catch (error) {
            if (disposed) return;
            actionError.value = reasonMessage(error);
            // e.g. `already_running`: surface the run that blocks this one.
            void load();
        } finally {
            busy.value = null;
        }
    }

    function confirmStart(): void {
        if (!canStart.value || !fromDisk.value || !toDisk.value) return;
        const from = fromDisk.value;
        const to = toDisk.value;

        confirmAction({
            header: trans('sk-storage.ui.confirm_header'),
            message: trans('sk-storage.ui.confirm_message', { from: diskLabel(from), to: diskLabel(to) }),
            icon: 'pi pi-exclamation-triangle',
            acceptLabel: trans('sk-storage.ui.confirm_accept'),
            onAccept: () => void submit('start', { from, to }),
        });
    }

    function runVerify(): void {
        if (!canVerify.value || !toDisk.value) return;
        void submit('verify', { disk: toDisk.value });
    }

    function onFromChange(value: string | null): void {
        fromDisk.value = value;
        if (value !== null && value === toDisk.value) toDisk.value = null;
    }

    onMounted(() => void load());

    // StorageTab re-reads the status after a storage settings save.
    defineExpose({ load });

    onBeforeUnmount(() => {
        disposed = true;
        clearTimer();
    });
</script>

<template>
    <SkCard flush>
        <template #title>{{ trans('sk-storage.ui.title') }}</template>
        <template #subtitle>{{ trans('sk-storage.ui.subtitle') }}</template>

        <template #content>
            <div
                v-if="!status && loading"
                class="flex items-center gap-2 px-6 py-8 text-surface-500 dark:text-surface-400"
            >
                <i class="pi pi-spin pi-spinner" />
            </div>

            <div v-else-if="!status && loadError" class="flex items-center gap-3 px-6 py-6" data-test="load-error">
                <span class="flex items-center gap-1.5 text-[13px] text-red-600 dark:text-red-400">
                    <i class="pi pi-times-circle text-xs" />
                    {{ trans('sk-storage.ui.load_error') }}
                </span>
                <Button :label="trans('sk-storage.ui.retry')" icon="pi pi-refresh" size="small" text @click="load" />
            </div>

            <div v-else-if="status" class="flex flex-col">
                <!-- Active run: live progress -->
                <section v-if="active" class="flex flex-col gap-3 px-6 py-5" data-test="active">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="text-base font-semibold text-surface-900 dark:text-surface-0">
                            {{
                                trans(
                                    active.mode === 'verify'
                                        ? 'sk-storage.ui.active_verify'
                                        : 'sk-storage.ui.active_migrate',
                                )
                            }}
                        </span>
                        <span class="text-[13px] text-surface-500 dark:text-surface-400">{{ direction(active) }}</span>
                        <Tag :value="runStatusLabel(active)" :severity="TAG_SEVERITY[active.status]" />
                    </div>

                    <div class="flex max-w-xl flex-col gap-1.5">
                        <ProgressBar
                            :value="percent"
                            :mode="indeterminate ? 'indeterminate' : 'determinate'"
                            :show-value="false"
                            class="h-2"
                            :aria-label="trans('sk-storage.ui.title')"
                        />
                        <span
                            class="text-[13px] tabular-nums text-surface-600 dark:text-surface-300"
                            data-test="progress"
                        >
                            <template v-if="active.status === 'pending'">{{ trans('sk-storage.ui.waiting') }}</template>
                            <template v-else>
                                {{
                                    trans('sk-storage.ui.progress', {
                                        processed: String(active.processed),
                                        total: String(active.total),
                                    })
                                }}
                            </template>
                        </span>
                    </div>

                    <dl class="flex flex-wrap gap-x-6 gap-y-1.5 text-[13px]">
                        <div v-for="item in counters(active)" :key="item.key" class="flex items-baseline gap-1.5">
                            <dt class="text-surface-500 dark:text-surface-400">
                                {{ trans(`sk-storage.ui.counter.${item.key}`) }}
                            </dt>
                            <dd
                                class="font-semibold tabular-nums"
                                :class="
                                    item.value === 0
                                        ? 'text-surface-400 dark:text-surface-500'
                                        : 'text-surface-900 dark:text-surface-0'
                                "
                            >
                                {{ item.value }}
                            </dd>
                        </div>
                    </dl>
                </section>

                <!-- Idle: pick source and target -->
                <section v-else class="flex flex-col gap-3 px-6 py-5" data-test="idle">
                    <div class="grid max-w-2xl gap-4 sm:grid-cols-2">
                        <div class="flex flex-col gap-1.5">
                            <label
                                for="sk-migration-from"
                                class="text-sm font-medium text-surface-700 dark:text-surface-200"
                            >
                                {{ trans('sk-storage.ui.from') }}
                            </label>
                            <Select
                                input-id="sk-migration-from"
                                :model-value="fromDisk"
                                :options="fromOptions"
                                option-label="label"
                                option-value="value"
                                option-disabled="disabled"
                                :placeholder="trans('sk-storage.ui.select_disk')"
                                class="w-full"
                                data-test="from"
                                @update:model-value="onFromChange"
                            />
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label
                                for="sk-migration-to"
                                class="text-sm font-medium text-surface-700 dark:text-surface-200"
                            >
                                {{ trans('sk-storage.ui.to') }}
                            </label>
                            <Select
                                v-model="toDisk"
                                input-id="sk-migration-to"
                                :options="toOptions"
                                option-label="label"
                                option-value="value"
                                option-disabled="disabled"
                                :placeholder="trans('sk-storage.ui.select_disk')"
                                class="w-full"
                                data-test="to"
                            />
                        </div>
                    </div>

                    <!-- Actions live in the section, not the card footer: SkCard reads
                         its footer slot once, so a footer that appears after the
                         status loads would never render. -->
                    <div class="flex flex-wrap items-center gap-2.5">
                        <Button
                            :label="trans('sk-storage.ui.start')"
                            icon="pi pi-arrow-right-arrow-left"
                            severity="primary"
                            :loading="busy === 'start'"
                            :disabled="!canStart"
                            data-test="start"
                            @click="confirmStart"
                        />
                        <Button
                            :label="trans('sk-storage.ui.verify')"
                            icon="pi pi-check-square"
                            severity="secondary"
                            outlined
                            :loading="busy === 'verify'"
                            :disabled="!canVerify"
                            data-test="verify"
                            @click="runVerify"
                        />
                    </div>

                    <small
                        class="flex items-start gap-1.5 text-xs leading-snug text-surface-500 dark:text-surface-400"
                        data-test="engine-hint"
                    >
                        <i class="pi pi-bolt mt-0.5 text-xs" />
                        <span>{{ trans(engineHint) }}</span>
                    </small>

                    <small
                        v-if="queueSync"
                        class="flex items-start gap-1.5 text-[13px] leading-snug text-amber-600 dark:text-amber-400"
                        data-test="queue-sync-hint"
                    >
                        <i class="pi pi-exclamation-circle mt-0.5 text-xs" />
                        <span>{{ trans('sk-storage.ui.queue_sync_hint', { command: CLI_COMMAND }) }}</span>
                    </small>

                    <small
                        v-if="hasUnconfigured"
                        class="text-xs leading-snug text-surface-500 dark:text-surface-400"
                        data-test="unconfigured-hint"
                    >
                        {{ trans('sk-storage.ui.unconfigured_hint') }}
                    </small>

                    <small
                        v-if="actionError"
                        class="flex items-center gap-1.5 text-[13px] text-red-600 dark:text-red-400"
                        role="alert"
                        data-test="action-error"
                    >
                        <i class="pi pi-times-circle text-xs" />
                        {{ actionError }}
                    </small>
                </section>

                <!-- Finished runs: summary + problem rows -->
                <section
                    v-for="block in resultBlocks"
                    :key="block.key"
                    class="flex flex-col gap-3 border-t border-surface-200 px-6 py-5 dark:border-surface-700"
                    :data-test="`result-${block.key}`"
                >
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="text-sm font-semibold text-surface-900 dark:text-surface-0">
                            {{ trans(block.title) }}
                        </span>
                        <span class="text-[13px] text-surface-500 dark:text-surface-400">
                            {{ direction(block.run) }}
                        </span>
                        <Tag :value="runStatusLabel(block.run)" :severity="TAG_SEVERITY[block.run.status]" />
                        <span v-if="block.run.finished_at" class="text-[13px] text-surface-500 dark:text-surface-400">
                            {{ trans('sk-storage.ui.finished_at') }}: {{ formatDateTime(block.run.finished_at) }}
                        </span>
                    </div>

                    <dl class="flex flex-wrap gap-x-6 gap-y-1.5 text-[13px]">
                        <div v-for="item in counters(block.run)" :key="item.key" class="flex items-baseline gap-1.5">
                            <dt class="text-surface-500 dark:text-surface-400">
                                {{ trans(`sk-storage.ui.counter.${item.key}`) }}
                            </dt>
                            <dd
                                class="font-semibold tabular-nums"
                                :class="
                                    item.value === 0
                                        ? 'text-surface-400 dark:text-surface-500'
                                        : 'text-surface-900 dark:text-surface-0'
                                "
                            >
                                {{ item.value }}
                            </dd>
                        </div>
                    </dl>

                    <p v-if="block.run.error" class="text-[13px] text-red-600 dark:text-red-400">
                        {{ trans('sk-storage.ui.error') }}: {{ block.run.error }}
                    </p>

                    <div
                        v-if="block.run.report?.length"
                        class="max-h-72 overflow-auto rounded-md border border-surface-200 dark:border-surface-700"
                    >
                        <table class="w-full" :aria-label="trans('sk-storage.ui.report')">
                            <thead
                                class="sticky top-0 border-b border-surface-200 bg-surface-50 dark:border-surface-700 dark:bg-surface-800"
                            >
                                <tr
                                    class="text-left text-xs font-semibold uppercase tracking-wider text-surface-500 dark:text-surface-400"
                                >
                                    <th class="w-24 px-4 py-2.5">{{ trans('sk-storage.ui.col_media') }}</th>
                                    <th class="px-4 py-2.5">{{ trans('sk-storage.ui.col_status') }}</th>
                                    <th class="px-4 py-2.5">{{ trans('sk-storage.ui.col_key') }}</th>
                                    <th class="px-4 py-2.5">{{ trans('sk-storage.ui.col_message') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-surface-200 dark:divide-surface-700">
                                <tr
                                    v-for="(row, index) in block.run.report"
                                    :key="`${row.media_id}-${index}`"
                                    class="text-[13px] text-surface-700 dark:text-surface-200"
                                >
                                    <td class="px-4 py-2 tabular-nums">#{{ row.media_id }}</td>
                                    <td class="whitespace-nowrap px-4 py-2">
                                        {{ trans(`sk-storage.status.${row.status}`) }}
                                    </td>
                                    <td
                                        class="max-w-xs truncate px-4 py-2 font-mono text-xs"
                                        :title="row.key ?? undefined"
                                    >
                                        {{ row.key ?? '—' }}
                                    </td>
                                    <td class="px-4 py-2 text-surface-500 dark:text-surface-400">
                                        {{ row.message ?? '—' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <p
                    v-if="status.last && !status.last_verify && !active"
                    class="border-t border-surface-200 px-6 py-4 text-[13px] text-surface-500 dark:border-surface-700 dark:text-surface-400"
                >
                    {{ trans('sk-storage.ui.never_verified') }}
                </p>
            </div>
        </template>

    </SkCard>
</template>
