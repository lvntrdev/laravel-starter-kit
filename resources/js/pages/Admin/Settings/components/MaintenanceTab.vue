<script setup lang="ts">
    /**
     * Settings > Maintenance Mode (system_admin only): close the site, share the
     * link that lets a browser through, and open the site again. The answer that
     * closes the site also carries the cookie that keeps this browser in.
     */
    import { router } from '@inertiajs/vue3';
    import { ApiError, useApi } from '@/composables/useApi';
    import { useConfirm } from '@/composables/useConfirm';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import SkPasswordConfirm from '@lvntr/components/ui/SkPasswordConfirm.vue';
    import { trans } from 'laravel-vue-i18n';
    import { Button, InputText, Message, Tag } from 'primevue';
    import { useToast } from 'primevue/usetoast';
    import { onBeforeUnmount, onMounted, ref, useId } from 'vue';

    interface MaintenanceState {
        active: boolean;
        /** Null when the site was closed on the server without a secret. */
        bypass_url: string | null;
        /** The file driver closes only the server that answered. */
        single_server: boolean;
    }

    /** Vendor route (src/routes/maintenance.php); a vendor page cannot rely on the app's generated routes. */
    const MAINTENANCE_URL = '/settings/maintenance';

    // No toast of its own: a 423 only means that the password is asked.
    const api = useApi({ toast: false });
    const toast = useToast();
    const { confirmAction } = useConfirm();
    const linkId = `maintenance_link_${useId()}`;

    const state = ref<MaintenanceState | null>(null);
    const loadError = ref('');
    const saving = ref(false);
    const passwordConfirm = ref<InstanceType<typeof SkPasswordConfirm>>();

    let disposed = false;

    async function load(): Promise<void> {
        loadError.value = '';
        try {
            state.value = await api.get<MaintenanceState>(MAINTENANCE_URL);
        } catch (error) {
            // Shown only while there is nothing else to show.
            loadError.value = error instanceof ApiError ? error.message : trans('sk-maintenance.errors.load_failed');
        }
    }

    onMounted(() => void load());

    onBeforeUnmount(() => (disposed = true));

    function notify(severity: 'success' | 'warn' | 'error', detail: string): void {
        toast.add({
            severity,
            summary: trans('sk-maintenance.title'),
            detail,
            group: 'bc',
            life: severity === 'success' ? 3000 : 5000,
        });
    }

    async function change(request: () => Promise<MaintenanceState>, done: string): Promise<void> {
        saving.value = true;
        try {
            state.value = await request();
            notify('success', trans(done));
        } finally {
            saving.value = false;
        }
        // The fixed warning in the layout comes and goes with it.
        if (!disposed) router.reload({ only: ['systemBanner'] });
    }

    function fail(error: unknown): void {
        notify('error', error instanceof ApiError ? error.message : trans('sk-message.network_error'));
        // Someone else may have changed it meanwhile.
        if (!disposed) void load();
    }

    function enable(): void {
        confirmAction({
            header: trans('sk-maintenance.confirm.enable.title'),
            message: trans('sk-maintenance.confirm.enable.message'),
            icon: 'pi pi-exclamation-triangle',
            acceptLabel: trans('sk-maintenance.enable'),
            acceptClass: 'p-button-danger',
            onAccept: async () => {
                try {
                    await passwordConfirm.value?.run(() =>
                        change(() => api.post<MaintenanceState>(MAINTENANCE_URL), 'sk-maintenance.messages.enabled'),
                    );
                } catch (error) {
                    fail(error);
                }
            },
        });
    }

    function disable(): void {
        confirmAction({
            header: trans('sk-maintenance.confirm.disable.title'),
            message: trans('sk-maintenance.confirm.disable.message'),
            icon: 'pi pi-check-circle',
            acceptLabel: trans('sk-maintenance.disable'),
            onAccept: () =>
                change(
                    () => api.delete<MaintenanceState>(MAINTENANCE_URL),
                    'sk-maintenance.messages.disabled',
                ).catch(fail),
        });
    }

    async function copyLink(): Promise<void> {
        try {
            await navigator.clipboard.writeText(state.value?.bypass_url ?? '');
            notify('success', trans('sk-maintenance.link.copied'));
        } catch {
            // No clipboard without HTTPS: the link stays selectable in its field.
            notify('warn', trans('sk-maintenance.link.copy_failed'));
        }
    }
</script>

<template>
    <div>
        <SkCard flush>
            <template #title>{{ $t('sk-maintenance.title') }}</template>
            <template #subtitle>{{ $t('sk-maintenance.subtitle') }}</template>
            <template #actions>
                <Button
                    v-if="state?.active"
                    :label="$t('sk-maintenance.disable')"
                    icon="pi pi-play"
                    size="small"
                    :loading="saving"
                    @click="disable"
                />
                <Button
                    v-else-if="state"
                    :label="$t('sk-maintenance.enable')"
                    icon="pi pi-wrench"
                    size="small"
                    severity="danger"
                    :loading="saving"
                    @click="enable"
                />
            </template>
            <template #content>
                <div v-if="!state && !loadError" class="flex justify-center p-10">
                    <i class="pi pi-spin pi-spinner text-2xl text-surface-400" aria-hidden="true" />
                </div>

                <div
                    v-else-if="!state"
                    class="flex flex-col items-center gap-3 p-10 text-center text-surface-500 dark:text-surface-400"
                >
                    <span role="alert">{{ loadError }}</span>
                    <Button :label="$t('sk-button.refresh')" icon="pi pi-refresh" size="small" outlined @click="load" />
                </div>

                <div v-else class="space-y-5 px-6 py-5">
                    <div aria-live="polite">
                        <Tag
                            class="p-tag-soft"
                            :value="$t(`sk-maintenance.status.${state.active ? 'on' : 'off'}`)"
                            :severity="state.active ? 'amber' : 'emerald'"
                            :icon="state.active ? 'pi pi-wrench' : 'pi pi-check'"
                        />
                    </div>

                    <section v-if="state.active && state.bypass_url" class="space-y-2">
                        <label :for="linkId" class="text-sm font-semibold text-surface-900 dark:text-surface-0">
                            {{ $t('sk-maintenance.link.label') }}
                        </label>
                        <div class="flex gap-2">
                            <InputText
                                :id="linkId"
                                :model-value="state.bypass_url"
                                readonly
                                class="min-w-0 flex-1 font-mono text-sm"
                                :aria-describedby="`${linkId}_hint`"
                                @focus="($event.target as HTMLInputElement).select()"
                            />
                            <Button
                                icon="pi pi-copy"
                                severity="secondary"
                                outlined
                                :aria-label="$t('sk-maintenance.link.copy')"
                                @click="copyLink"
                            />
                        </div>
                        <p
                            :id="`${linkId}_hint`"
                            class="max-w-prose text-[13px] text-surface-600 dark:text-surface-300"
                        >
                            {{ $t('sk-maintenance.link.hint') }} {{ $t('sk-maintenance.link.ends') }}
                        </p>
                    </section>
                    <p v-else-if="state.active" class="max-w-prose text-sm text-surface-600 dark:text-surface-300">
                        {{ $t('sk-maintenance.link.missing') }}
                    </p>

                    <section class="space-y-2">
                        <h3 class="text-sm font-semibold text-surface-900 dark:text-surface-0">
                            {{ $t('sk-maintenance.effects.title') }}
                        </h3>
                        <ul
                            class="max-w-prose list-disc space-y-1 ps-5 text-sm text-surface-600 dark:text-surface-300"
                        >
                            <li>{{ $t('sk-maintenance.effects.visitors') }}</li>
                            <li>{{ $t('sk-maintenance.effects.queue') }}</li>
                            <li>{{ $t('sk-maintenance.effects.schedule') }}</li>
                        </ul>
                    </section>

                    <Message severity="info" :closable="false">
                        <p>{{ $t('sk-maintenance.recovery') }}</p>
                        <p v-if="state.single_server" class="mt-1 break-words">
                            {{ $t('sk-maintenance.single_server') }}
                        </p>
                    </Message>
                </div>
            </template>
        </SkCard>

        <SkPasswordConfirm ref="passwordConfirm" />
    </div>
</template>
