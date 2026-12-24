<script setup lang="ts">
    /**
     * Settings > Backups (system_admin only): start a backup, follow it, and
     * download or delete the archives. An archive holds the database and the .env
     * file, so the server wants a recent password for the last two.
     */
    import { ApiError, useApi } from '@/composables/useApi';
    import { withBasePath } from '@/composables/useBasePath';
    import { useConfirm } from '@/composables/useConfirm';
    import type { TagColor } from '@lvntr/components/DatatableBuilder/core/types';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import SkPasswordConfirm from '@lvntr/components/ui/SkPasswordConfirm.vue';
    import { formatDateTime } from '@lvntr/components/utils/datetime';
    import { trans } from 'laravel-vue-i18n';
    import { Button, Column, DataTable, Message, Tag } from 'primevue';
    import { useToast } from 'primevue/usetoast';
    import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

    type RunStatus = 'queued' | 'running' | 'succeeded' | 'failed';

    interface BackupRun {
        status: RunStatus;
        requested_at: string;
        finished_at: string | null;
        /** Also set on a succeeded run when one of the disks did not get its copy. */
        error: string | null;
    }

    interface BackupArchive {
        id: string;
        disk: string;
        name: string;
        size: number;
        created_at: string;
        is_newest: boolean;
        /** False while the file may still be written to. */
        can_download: boolean;
    }

    interface BackupIndex {
        installed: boolean;
        can_start: boolean;
        start_blocked_reason: string | null;
        run: BackupRun | null;
        archives: BackupArchive[];
        disk_errors: Array<{ disk: string; message: string }>;
    }

    /** Vendor route (src/routes/backups.php); a vendor page cannot rely on the app's generated routes. */
    const BACKUPS_URL = '/settings/backups';
    const POLL_MS = 5000;
    /** The `backup` recipe of sk:install, by hand. */
    const INSTALL_COMMANDS = 'composer require spatie/laravel-backup\nphp artisan vendor:publish --tag=backup-config';

    const STATUS_COLORS: Record<RunStatus, TagColor> = {
        queued: 'amber',
        running: 'blue',
        succeeded: 'emerald',
        failed: 'red',
    };
    const STATUS_ICONS: Record<RunStatus, string> = {
        queued: 'pi pi-clock',
        running: 'pi pi-spin pi-spinner',
        succeeded: 'pi pi-check',
        failed: 'pi pi-times',
    };

    // No toast of its own: a failed poll would show one every five seconds, and a
    // 423 only means that the password is asked.
    const api = useApi({ toast: false });
    const toast = useToast();
    const { confirmAction } = useConfirm();

    const index = ref<BackupIndex | null>(null);
    const loadError = ref('');
    const starting = ref(false);
    const deletingId = ref<string | null>(null);
    const passwordConfirm = ref<InstanceType<typeof SkPasswordConfirm>>();

    const run = computed(() => index.value?.run ?? null);
    const active = computed(() => run.value?.status === 'queued' || run.value?.status === 'running');

    let timer: ReturnType<typeof setTimeout> | null = null;
    let requestSeq = 0;
    let disposed = false;

    function clearTimer(): void {
        if (timer !== null) clearTimeout(timer);
        timer = null;
    }

    /** The next poll is armed after the previous answer, so a slow server gets no pile of requests. */
    async function load(): Promise<void> {
        clearTimer();
        const seq = ++requestSeq;
        loadError.value = '';

        try {
            const data = await api.get<BackupIndex>(BACKUPS_URL);
            if (disposed || seq !== requestSeq) return;
            index.value = data;
        } catch (error) {
            if (disposed || seq !== requestSeq) return;
            // Shown only while there is nothing else to show.
            loadError.value = messageFor(error);
        }

        if (active.value) timer = setTimeout(() => void load(), POLL_MS);
    }

    onMounted(() => void load());

    onBeforeUnmount(() => {
        disposed = true;
        clearTimer();
    });

    function messageFor(error: unknown): string {
        return error instanceof ApiError ? error.message : trans('sk-message.network_error');
    }

    function notify(severity: 'success' | 'info' | 'warn' | 'error', detail: string): void {
        toast.add({
            severity,
            summary: trans('sk-backups.title'),
            detail,
            group: 'bc',
            life: severity === 'error' ? 5000 : 3000,
        });
    }

    async function start(): Promise<void> {
        starting.value = true;
        try {
            const data = await api.post<{ run: BackupRun }>(BACKUPS_URL);
            // Keeps the polling going if the reload below fails.
            if (index.value) index.value.run = data.run;
            notify('info', trans('sk-backups.messages.started'));
        } catch (error) {
            notify('error', messageFor(error));
        } finally {
            starting.value = false;
        }
        if (!disposed) await load();
    }

    function download(archive: BackupArchive): void {
        // The server refuses it too, but a download is a navigation: the answer would replace the page.
        if (!archive.can_download) {
            notify('warn', trans('sk-backups.errors.download_while_written'));
            // It may be complete by the next click.
            void load();
            return;
        }

        confirmAction({
            header: trans('sk-backups.download'),
            message: trans('sk-backups.confirm.download'),
            icon: 'pi pi-download',
            acceptLabel: trans('sk-backups.download'),
            onAccept: async () => {
                try {
                    // A plain navigation, so the browser saves the file as it arrives.
                    await passwordConfirm.value?.run(() =>
                        window.location.assign(withBasePath(`${BACKUPS_URL}/${archive.id}/download`)),
                    );
                } catch (error) {
                    notify('error', messageFor(error));
                }
            },
        });
    }

    function remove(archive: BackupArchive): void {
        // The server refuses it too, but only after the password was asked.
        if (active.value) {
            notify('warn', trans('sk-backups.errors.delete_while_active'));
            return;
        }

        const warnings = [trans('sk-backups.confirm.delete', { name: archive.name, disk: archive.disk })];
        if (archive.is_newest) warnings.push(trans('sk-backups.confirm.delete_newest'));

        confirmAction({
            header: trans('sk-backups.delete'),
            message: warnings.join(' '),
            icon: 'pi pi-trash',
            acceptLabel: trans('sk-backups.delete'),
            acceptClass: 'p-button-danger',
            onAccept: async () => {
                try {
                    const deleted = await passwordConfirm.value?.run(() => {
                        deletingId.value = archive.id;
                        return api.delete(`${BACKUPS_URL}/${archive.id}`);
                    });
                    if (!deleted) return;
                    notify('success', trans('sk-message.deleted', { entity: trans('sk-backups.entity') }));
                } catch (error) {
                    notify('error', messageFor(error));
                } finally {
                    deletingId.value = null;
                }
                // After an error as well: the archive may already be gone.
                if (!disposed) await load();
            },
        });
    }

    function formatSize(bytes: number): string {
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        const unit = bytes > 0 ? Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1) : 0;

        return `${(bytes / 1024 ** unit).toFixed(unit === 0 ? 0 : 1)} ${units[unit]}`;
    }
</script>

<template>
    <div>
        <SkCard flush>
            <template #title>{{ $t('sk-backups.title') }}</template>
            <template #subtitle>{{ $t('sk-backups.subtitle') }}</template>
            <template #actions>
                <Button
                    v-if="index?.installed"
                    :label="$t('sk-backups.start')"
                    icon="pi pi-plus"
                    size="small"
                    :loading="starting"
                    :disabled="starting || !index.can_start || active"
                    @click="start"
                />
            </template>
            <template #content>
                <div v-if="!index && !loadError" class="flex justify-center p-10">
                    <i class="pi pi-spin pi-spinner text-2xl text-surface-400" aria-hidden="true" />
                </div>

                <div
                    v-else-if="!index"
                    class="flex flex-col items-center gap-3 p-10 text-center text-surface-500 dark:text-surface-400"
                >
                    <span role="alert">{{ loadError }}</span>
                    <Button :label="$t('sk-button.refresh')" icon="pi pi-refresh" size="small" outlined @click="load" />
                </div>

                <div v-else-if="!index.installed" class="space-y-3 px-6 py-5">
                    <h3 class="text-sm font-semibold text-surface-900 dark:text-surface-0">
                        {{ $t('sk-backups.not_installed.title') }}
                    </h3>
                    <p class="max-w-prose text-sm text-surface-600 dark:text-surface-300">
                        {{ $t('sk-backups.not_installed.description') }}
                    </p>
                    <pre
                        class="rounded bg-surface-50 p-3 font-mono text-xs break-words whitespace-pre-wrap text-surface-700 select-all dark:bg-surface-800 dark:text-surface-300"
                    >{{ INSTALL_COMMANDS }}</pre>
                </div>

                <!-- The table needs about 42rem; this panel can be narrower than that on a
                     laptop too, so it is measured itself instead of the screen. -->
                <div v-else class="@container">
                    <div
                        v-if="index.start_blocked_reason || index.disk_errors.length"
                        class="space-y-3 px-6 pt-5"
                    >
                        <Message
                            v-if="index.start_blocked_reason"
                            :severity="active ? 'info' : 'warn'"
                            :closable="false"
                        >
                            {{ index.start_blocked_reason }}
                        </Message>
                        <Message v-if="index.disk_errors.length" severity="error" :closable="false">
                            <p class="font-semibold">{{ $t('sk-backups.disk_errors_title') }}</p>
                            <ul class="mt-1 space-y-1">
                                <li v-for="{ disk, message } in index.disk_errors" :key="disk" class="break-words">
                                    {{ disk }}: {{ message }}
                                </li>
                            </ul>
                        </Message>
                    </div>

                    <section v-if="run" class="space-y-2 px-6 py-5">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <h3 class="text-sm font-semibold text-surface-900 dark:text-surface-0">
                                {{ $t('sk-backups.last_run') }}
                            </h3>
                            <span aria-live="polite">
                                <Tag
                                    class="p-tag-soft"
                                    :value="$t(`sk-backups.status.${run.status}`)"
                                    :severity="STATUS_COLORS[run.status]"
                                    :icon="STATUS_ICONS[run.status]"
                                />
                            </span>
                        </div>
                        <dl class="flex flex-wrap gap-x-6 gap-y-1 text-[13px]">
                            <div class="flex gap-1.5">
                                <dt class="text-surface-500 dark:text-surface-400">
                                    {{ $t('sk-backups.fields.requested_at') }}
                                </dt>
                                <dd class="text-surface-800 dark:text-surface-200">
                                    {{ formatDateTime(run.requested_at) }}
                                </dd>
                            </div>
                            <div v-if="run.finished_at" class="flex gap-1.5">
                                <dt class="text-surface-500 dark:text-surface-400">
                                    {{ $t('sk-backups.fields.finished_at') }}
                                </dt>
                                <dd class="text-surface-800 dark:text-surface-200">
                                    {{ formatDateTime(run.finished_at) }}
                                </dd>
                            </div>
                        </dl>
                        <p
                            v-if="run.error"
                            class="text-[13px] break-words"
                            :class="
                                run.status === 'failed'
                                    ? 'text-red-700 dark:text-red-400'
                                    : 'text-amber-700 dark:text-amber-400'
                            "
                        >
                            {{ run.error }}
                        </p>
                    </section>

                    <!-- PrimeVue's own table: SkDatatable needs a paginated endpoint, and the
                         archives come with the rest of the screen. -->
                    <DataTable
                        v-if="index.archives.length"
                        :value="index.archives"
                        data-key="id"
                        :paginator="index.archives.length > 10"
                        :rows="10"
                        class="border-t border-surface-200 dark:border-surface-700"
                    >
                        <Column :header="$t('sk-backups.fields.created_at')">
                            <template #body="{ data }">
                                <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <span class="@2xl:whitespace-nowrap">{{ formatDateTime(data.created_at) }}</span>
                                    <Tag
                                        v-if="data.is_newest"
                                        class="p-tag-soft"
                                        severity="secondary"
                                        :value="$t('sk-backups.newest')"
                                    />
                                </span>
                                <span class="mt-1 block text-xs text-surface-500 @2xl:hidden dark:text-surface-400">
                                    <span class="block font-mono break-all">{{ data.name }}</span>
                                    {{ data.disk }} · {{ formatSize(data.size) }}
                                </span>
                            </template>
                        </Column>
                        <Column
                            :header="$t('sk-backups.fields.name')"
                            header-class="@max-2xl:hidden"
                            body-class="@max-2xl:hidden"
                        >
                            <template #body="{ data }">
                                <span class="font-mono text-xs break-all">{{ data.name }}</span>
                            </template>
                        </Column>
                        <Column
                            :header="$t('sk-backups.fields.disk')"
                            field="disk"
                            header-class="@max-2xl:hidden"
                            body-class="@max-2xl:hidden"
                        />
                        <Column
                            :header="$t('sk-backups.fields.size')"
                            header-class="@max-2xl:hidden"
                            body-class="@max-2xl:hidden whitespace-nowrap tabular-nums"
                        >
                            <template #body="{ data }">{{ formatSize(data.size) }}</template>
                        </Column>
                        <Column body-class="whitespace-nowrap text-right!">
                            <template #body="{ data }">
                                <Button
                                    icon="pi pi-download"
                                    size="small"
                                    severity="secondary"
                                    text
                                    :aria-label="`${$t('sk-backups.download')}: ${data.name}`"
                                    @click="download(data)"
                                />
                                <Button
                                    icon="pi pi-trash"
                                    size="small"
                                    severity="danger"
                                    text
                                    :loading="deletingId === data.id"
                                    :aria-label="`${$t('sk-backups.delete')}: ${data.name}`"
                                    @click="remove(data)"
                                />
                            </template>
                        </Column>
                    </DataTable>

                    <!-- Not said while a disk cannot be read: it may well hold one. -->
                    <p
                        v-else-if="!index.disk_errors.length"
                        class="p-10 text-center text-surface-500 dark:text-surface-400"
                        :class="run ? 'border-t border-surface-200 dark:border-surface-700' : ''"
                    >
                        {{ $t('sk-backups.empty') }}
                    </p>
                    <div v-else class="h-5" />
                </div>
            </template>
        </SkCard>

        <SkPasswordConfirm ref="passwordConfirm" @ask="deletingId = null" />
    </div>
</template>
