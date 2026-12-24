<script setup lang="ts">
    /**
     * Settings > Failed jobs (system_admin only): what the queue gave up on, to be
     * retried or deleted one by one or all at once.
     */
    import { ApiError, useApi } from '@/composables/useApi';
    import { useConfirm } from '@/composables/useConfirm';
    import { useDialog } from '@/composables/useDialog';
    import { useRefreshBus } from '@/composables/useRefreshBus';
    import { DB } from '@lvntr/components/DatatableBuilder/core';
    import SkDatatable from '@lvntr/components/DatatableBuilder/SkDatatable.vue';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import { formatDateTime } from '@lvntr/components/utils/datetime';
    import { trans } from 'laravel-vue-i18n';
    import { Button, Message } from 'primevue';
    import Tooltip from 'primevue/tooltip';
    import { useToast } from 'primevue/usetoast';
    import { computed, onMounted, ref } from 'vue';
    import FailedJobDetail from './FailedJobDetail.vue';
    import {
        FAILED_JOBS_URL,
        type FailedJob,
        type FailedJobSummary,
        type FailedJobWithException,
        type RetryAllResult,
    } from './failedJobs';

    const vTooltip = Tooltip;

    const TABLE_KEY = 'failed-jobs-table';

    const api = useApi();
    const toast = useToast();
    const dialog = useDialog();
    const bus = useRefreshBus();
    const { confirmAction } = useConfirm();

    const summary = ref<FailedJobSummary | null>(null);
    const loadError = ref('');
    /** The action whose request is on its way; one at a time. */
    const busy = ref<'retry-all' | 'delete-all' | `retry-${number}` | `delete-${number}` | null>(null);
    const retryResult = ref<RetryAllResult | null>(null);

    const bulkLocked = computed(() => busy.value !== null || !summary.value?.total);

    /** Counts of nothing are left out, except how many went back to their queues. */
    const retryResultLines = computed(() => {
        if (!retryResult.value) return [];
        const { retried, skipped, remaining } = retryResult.value;

        return [
            { key: 'retried_all', count: retried },
            ...(skipped ? [{ key: 'skipped', count: skipped }] : []),
            ...(remaining ? [{ key: 'remaining', count: remaining }] : []),
        ].map(({ key, count }) => trans(`sk-failed-jobs.messages.${key}`, { count: String(count) }));
    });

    async function loadSummary(): Promise<void> {
        loadError.value = '';
        try {
            summary.value = await api.get<FailedJobSummary>(`${FAILED_JOBS_URL}/summary`);
        } catch (error) {
            // useApi already showed it; this stays while there is nothing else to show.
            loadError.value = error instanceof ApiError ? error.message : trans('sk-message.network_error');
        }
    }

    onMounted(() => void loadSummary());

    function refresh(): void {
        bus.refresh(TABLE_KEY);
        void loadSummary();
    }

    /** Refreshes after an error as well: the row may be gone, or half of the jobs retried. */
    async function perform(action: NonNullable<typeof busy.value>, request: () => Promise<void>): Promise<void> {
        busy.value = action;
        retryResult.value = null;
        try {
            await request();
        } catch {
            // useApi already showed the error.
        } finally {
            busy.value = null;
            refresh();
        }
    }

    function notify(detail: string): void {
        toast.add({ severity: 'success', summary: trans('sk-failed-jobs.title'), detail, group: 'bc', life: 3000 });
    }

    function openDetail(job: FailedJob): void {
        void dialog.openAsync<FailedJobWithException>(
            FailedJobDetail,
            `${FAILED_JOBS_URL}/${job.id}`,
            trans('sk-failed-jobs.detail_title'),
            { width: '720px', icon: 'pi pi-exclamation-circle', mapResponse: (data) => ({ job: data }) },
        );
    }

    function retry(job: FailedJob): void {
        confirmAction({
            header: trans('sk-failed-jobs.retry'),
            message: trans('sk-failed-jobs.confirm.retry', { name: job.name }),
            icon: 'pi pi-replay',
            acceptLabel: trans('sk-failed-jobs.retry'),
            onAccept: () =>
                perform(`retry-${job.id}`, async () => {
                    await api.post(`${FAILED_JOBS_URL}/${job.id}/retry`);
                    notify(trans('sk-failed-jobs.messages.retried'));
                }),
        });
    }

    function remove(job: FailedJob): void {
        confirmAction({
            header: trans('sk-failed-jobs.delete'),
            message: trans('sk-failed-jobs.confirm.delete', { name: job.name }),
            icon: 'pi pi-trash',
            acceptLabel: trans('sk-failed-jobs.delete'),
            acceptClass: 'p-button-danger',
            onAccept: () =>
                perform(`delete-${job.id}`, async () => {
                    await api.delete(`${FAILED_JOBS_URL}/${job.id}`);
                    notify(trans('sk-message.deleted', { entity: trans('sk-failed-jobs.entity') }));
                }),
        });
    }

    // Both bulk actions send the `up_to` that belongs to the count in the question,
    // so a job that fails while the question is open is left alone.
    function retryAll(): void {
        if (!summary.value) return;
        const { total, up_to } = summary.value;

        confirmAction({
            header: trans('sk-failed-jobs.retry_all'),
            message: trans('sk-failed-jobs.confirm.retry_all', { count: String(total) }),
            icon: 'pi pi-replay',
            acceptLabel: trans('sk-failed-jobs.retry_all'),
            onAccept: () =>
                perform('retry-all', async () => {
                    retryResult.value = await api.post<RetryAllResult>(`${FAILED_JOBS_URL}/retry-all`, { up_to });
                }),
        });
    }

    function removeAll(): void {
        if (!summary.value) return;
        const { total, up_to } = summary.value;

        confirmAction({
            header: trans('sk-failed-jobs.delete_all'),
            message: trans('sk-failed-jobs.confirm.delete_all', { count: String(total) }),
            icon: 'pi pi-trash',
            acceptLabel: trans('sk-failed-jobs.delete_all'),
            acceptClass: 'p-button-danger',
            onAccept: () =>
                perform('delete-all', async () => {
                    const { deleted } = await api.delete<{ deleted: number }>(FAILED_JOBS_URL, { up_to });
                    notify(trans('sk-failed-jobs.messages.flushed', { count: String(deleted) }));
                }),
        });
    }

    const tableConfig = computed(() =>
        DB.table<FailedJob>()
            .route(`${FAILED_JOBS_URL}/dt`)
            .title('sk-failed-jobs.title')
            .subtitle('sk-failed-jobs.subtitle')
            .searchable(false)
            .idColumn(false)
            .addColumns(
                // A column and not a row action: an action has one tooltip for all rows,
                // and a disabled button never shows its own. First and pinned: as the last
                // one it lies under the pinned row actions on a laptop already.
                DB.column<FailedJob>().label('sk-failed-jobs.retry').key('can_retry').sortable(false).locked().sticky(),
                DB.column<FailedJob>().label('sk-failed-jobs.fields.name').key('name').sortable(false),
                DB.column<FailedJob>().label('sk-failed-jobs.fields.queue').key('queue'),
                DB.column<FailedJob>().label('sk-failed-jobs.fields.connection').key('connection').hidden(),
                DB.column<FailedJob>()
                    .label('sk-failed-jobs.fields.failed_at')
                    .key('failed_at')
                    .render((row, escape) => escape(formatDateTime(row.failed_at))),
                DB.column<FailedJob>()
                    .label('sk-failed-jobs.fields.error')
                    .key('error')
                    .sortable(false)
                    .render(
                        ({ error }, escape) =>
                            `<span class="block max-w-72 truncate" title="${escape(error)}">${escape(error)}</span>`,
                    ),
            )
            .addFilters(
                DB.filter()
                    .key('queue')
                    .label('sk-failed-jobs.fields.queue')
                    .options((summary.value?.queues ?? []).map((queue) => ({ label: queue, value: queue })))
                    .inline(),
            )
            .addActions(
                DB.action<FailedJob>()
                    .icon('pi pi-eye')
                    .severity('info')
                    .tooltip('sk-failed-jobs.show_detail')
                    .handle(openDetail),
                DB.action<FailedJob>()
                    .icon('pi pi-trash')
                    .severity('danger')
                    .tooltip('sk-failed-jobs.delete')
                    .disabled(() => busy.value !== null)
                    .handle(remove),
            )
            .build(),
    );
</script>

<template>
    <!-- The subtitle is one long line by default and the two buttons do not wrap: both
         would run out of a phone's screen. The queue filter is hidden there by default,
         and it is the only way to narrow this table. (Tailwind reads a bare `_` as a space, hence `\_`.) -->
    <div
        v-if="summary && !summary.unavailable_reason"
        class="sm:[&_.sk-dt-toolbar\_\_head]:flex-1! [&_.sk-dt-toolbar\_\_head]:min-w-0! [&_.sk-dt-toolbar\_\_subtitle]:whitespace-normal! [&_.sk-dt-toolbar\_\_actions]:flex-wrap! [&_.sk-dt-pillwrap]:block!"
    >
        <SkDatatable :config="tableConfig" :refresh-key="TABLE_KEY">
            <template #toolbar>
                <Button
                    :label="$t('sk-failed-jobs.retry_all')"
                    icon="pi pi-replay"
                    :loading="busy === 'retry-all'"
                    :disabled="bulkLocked"
                    @click="retryAll"
                />
                <Button
                    :label="$t('sk-failed-jobs.delete_all')"
                    icon="pi pi-trash"
                    severity="danger"
                    outlined
                    :loading="busy === 'delete-all'"
                    :disabled="bulkLocked"
                    @click="removeAll"
                />
            </template>

            <template #toolbar-end>
                <button type="button" class="sk-dt-colbtn" :aria-label="$t('sk-button.refresh')" @click="refresh">
                    <i class="pi pi-refresh" aria-hidden="true" />
                </button>
            </template>

            <template v-if="retryResult" #message>
                <Message
                    :severity="retryResult.skipped || retryResult.remaining || retryResult.stopped_by ? 'warn' : 'success'"
                    closable
                    @close="retryResult = null"
                >
                    <p v-for="line in retryResultLines" :key="line">{{ line }}</p>
                    <p v-if="retryResult.stopped_by" class="break-words">{{ retryResult.stopped_by }}</p>
                </Message>
            </template>

            <template #cell-can_retry="{ row }">
                <!-- One turn, to give the row its type. The tooltip is on the wrapper: a
                     disabled button fires no hover events. -->
                <span
                    v-for="job in [row as FailedJob]"
                    :key="job.id"
                    v-tooltip.top="$t(job.can_retry ? 'sk-failed-jobs.retry' : 'sk-failed-jobs.retry_unavailable')"
                    class="inline-flex"
                >
                    <Button
                        icon="pi pi-replay"
                        size="small"
                        severity="warn"
                        :aria-label="$t('sk-failed-jobs.retry')"
                        :aria-describedby="job.can_retry ? undefined : `retry-blocked-${job.id}`"
                        :loading="busy === `retry-${job.id}`"
                        :disabled="!job.can_retry || busy !== null"
                        @click="retry(job)"
                    />
                    <span v-if="!job.can_retry" :id="`retry-blocked-${job.id}`" class="sr-only">
                        {{ $t('sk-failed-jobs.retry_unavailable') }}
                    </span>
                </span>
            </template>
        </SkDatatable>
    </div>

    <SkCard v-else>
        <template #title>{{ $t('sk-failed-jobs.title') }}</template>
        <template #subtitle>{{ $t('sk-failed-jobs.subtitle') }}</template>
        <template #content>
            <Message v-if="summary" severity="warn" :closable="false">
                <p class="font-semibold">{{ $t('sk-failed-jobs.unavailable_title') }}</p>
                <p class="mt-1 break-words">{{ summary.unavailable_reason }}</p>
            </Message>

            <div
                v-else-if="loadError"
                class="flex flex-col items-center gap-3 p-4 text-center text-surface-500 dark:text-surface-400"
            >
                <span role="alert">{{ loadError }}</span>
                <Button
                    :label="$t('sk-button.refresh')"
                    icon="pi pi-refresh"
                    size="small"
                    outlined
                    @click="loadSummary"
                />
            </div>

            <div v-else class="flex justify-center p-4">
                <i class="pi pi-spin pi-spinner text-2xl text-surface-400" aria-hidden="true" />
            </div>
        </template>
    </SkCard>
</template>
