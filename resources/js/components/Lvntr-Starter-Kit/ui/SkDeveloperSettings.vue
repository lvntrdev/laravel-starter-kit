<script setup lang="ts">
    import { router } from '@inertiajs/vue3';
    import { trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import { useToast } from 'primevue/usetoast';
    import { useApi } from '@/composables/useApi';
    import { useCan } from '@/composables/useCan';
    import { useConfirm } from '@/composables/useConfirm';
    import { useDialog } from '@/composables/useDialog';
    import apiRoutes from '@/routes/api-routes';
    import logs from '@/routes/logs';
    import roles from '@/routes/roles';
    import { resetTablePreferences } from '../DatatableBuilder/resetTablePreferences';

    type Links = Record<'docs' | 'components' | 'horizon' | 'telescope' | 'pulse', string | null>;
    const api = useApi({ rejectRedirects: true });
    const { can } = useCan();
    const { confirmAction } = useConfirm();
    const dialog = useDialog();
    const toast = useToast();
    const links = ref<Links>();
    onMounted(async () => {
        // A failed lookup shouldn't hide the local tools. useApi reports the error.
        links.value = await api.get<Links>('/sk-developer/links').catch(() => undefined);
    });

    const apiLinks = computed(() => [
        { label: 'API Dock', icon: 'pi pi-external-link', tone: 'blue', href: links.value?.docs },
        { label: trans('sk-menu.api_routes'), icon: 'pi pi-sitemap', tone: 'violet', href: can('api-routes.read') && apiRoutes.index.url() },
    ].filter(link => link.href));

    const tools = computed(() => [
        { label: trans('sk-developer.logs'), icon: 'pi pi-file', tone: 'teal', href: logs.index.url() },
        { label: trans('sk-menu.components'), icon: 'pi pi-objects-column', tone: 'violet', href: links.value?.components },
        { label: 'Horizon', icon: 'pi pi-server', tone: 'teal', href: links.value?.horizon },
        { label: 'Telescope', icon: 'pi pi-search', tone: 'violet', href: links.value?.telescope },
        { label: 'Pulse', icon: 'pi pi-chart-bar', tone: 'red', href: links.value?.pulse },
    ].filter(link => link.href));

    const documentation = [
        { label: 'Laravel', icon: 'pi pi-book', tone: 'red', href: 'https://laravel.com/docs' },
        { label: 'Starter Kit', icon: 'pi pi-box', tone: 'blue', href: 'https://laravel-starter-kit.net/docs/install' },
    ];

    const actions = [
        { key: 'sync', title: 'sk-role.sync_permissions', icon: 'pi pi-shield', button: 'sync', buttonIcon: 'pi pi-sync', tone: 'blue' },
        { key: 'cache', title: 'sk-developer.cache', icon: 'pi pi-trash', button: 'clear', buttonIcon: 'pi pi-trash', tone: 'teal' },
        { key: 'tables', title: 'sk-developer.tables', icon: 'pi pi-table', button: 'reset', buttonIcon: 'pi pi-refresh', tone: 'orange' },
    ] as const;

    function tone(color: string) {
        return {
            '--dev-light': `var(--p-${color}-700)`,
            '--dev-dark': `var(--p-${color}-300)`,
        };
    }

    type Action = (typeof actions)[number];
    const busy = ref<Action['key']>();

    function confirm(action: Action) {
        confirmAction({
            header: trans(action.title),
            message: trans(`sk-developer.${action.key}_confirm`),
            icon: 'pi pi-exclamation-triangle',
            acceptLabel: trans(`sk-developer.${action.button}`),
            onAccept: () => run(action.key),
        });
    }

    async function run(key: Action['key']) {
        if (busy.value) return;
        busy.value = key;
        if (key === 'sync') {
            router.post(roles.syncPermissions.url(), {}, {
                onSuccess: () => dialog.close(),
                onFinish: () => { busy.value = undefined; },
            });
            return;
        }
        try {
            if (key === 'tables') {
                resetTablePreferences();
                window.location.reload();
                return;
            }
            await api.post('/sk-developer/clear-cache');
            toast.add({ group: 'bc', severity: 'success', summary: trans('sk-developer.cache_done'), life: 3000 });
        } catch {
            // useApi already reports server errors.
            if (key === 'tables') {
                toast.add({ group: 'bc', severity: 'error', summary: trans('sk-message.operation_failed'), life: 5000 });
            }
        } finally {
            busy.value = undefined;
        }
    }
</script>

<template>
    <div class="developer-settings flex flex-col gap-2">
        <section v-if="apiLinks.length" class="developer-card" :style="tone('blue')">
            <i class="developer-icon pi pi-compass" aria-hidden="true" />
            <div>
                <h3>{{ $t('sk-developer.api') }}</h3>
                <p>{{ $t('sk-developer.api_hint') }}</p>
            </div>
            <div class="developer-actions flex flex-wrap gap-1.5 sm:flex-col">
                <Button
                    v-for="link in apiLinks" :key="link.label" as="a" :href="link.href" target="_blank"
                    rel="noopener noreferrer" outlined :style="tone(link.tone)" size="small" :icon="link.icon" :label="link.label"
                />
            </div>
        </section>

        <section class="developer-card" :style="tone('teal')">
            <i class="developer-icon pi pi-code" aria-hidden="true" />
            <div class="sm:col-span-2">
                <h3>{{ $t('sk-developer.tools') }}</h3>
                <p>{{ $t('sk-developer.tools_hint') }}</p>
                <div class="mt-2 flex flex-wrap justify-end gap-1.5">
                    <Button
                        v-for="link in tools" :key="link.label" as="a" :href="link.href" target="_blank"
                        rel="noopener noreferrer" outlined :style="tone(link.tone)" size="small" :icon="link.icon" :label="link.label"
                    />
                </div>
            </div>
        </section>

        <section v-for="action in actions" :key="action.key" class="developer-card" :style="tone(action.tone)">
            <i class="developer-icon" :class="action.icon" aria-hidden="true" />
            <div>
                <h3>{{ $t(action.title) }}</h3>
                <p>{{ $t(`sk-developer.${action.key}_hint`) }}</p>
            </div>
            <Button
                class="developer-actions" type="button" outlined size="small"
                :icon="action.buttonIcon" :label="$t(`sk-developer.${action.button}`)"
                :loading="busy === action.key" :disabled="!!busy" @click="confirm(action)"
            />
        </section>

        <section class="developer-card developer-docs" :style="tone('blue')">
            <i class="developer-icon pi pi-book" aria-hidden="true" />
            <h3>{{ $t('sk-developer.documentation') }}</h3>
            <div class="developer-actions flex flex-wrap gap-1.5">
                <Button
                    v-for="link in documentation" :key="link.label" as="a" :href="link.href" target="_blank"
                    rel="noopener noreferrer" outlined :style="tone(link.tone)" size="small" :icon="link.icon" :label="link.label"
                />
            </div>
        </section>
    </div>
</template>

<style scoped>
    .developer-card {
        display: grid;
        grid-template-columns: auto minmax(0, 1fr) auto;
        align-items: start;
        gap: 0.625rem;
        padding: 0.875rem;
        border: 1px solid var(--p-content-border-color);
        border-radius: var(--p-content-border-radius);
    }
    .developer-icon {
        display: grid;
        place-items: center;
        width: 1.75rem;
        height: 1.75rem;
        font-size: 0.875rem;
        color: var(--dev-ink);
        background: color-mix(in srgb, currentColor 9%, transparent);
        border-radius: var(--p-content-border-radius);
    }
    h3 {
        font-size: 0.9375rem;
        font-weight: 600;
        color: var(--p-text-color);
    }
    p {
        margin-top: 0.1875rem;
        font-size: 0.8125rem;
        line-height: 1.5;
        color: var(--p-text-muted-color);
        overflow-wrap: anywhere;
    }
    .developer-docs { align-items: center; }
    .developer-card,
    .developer-card :deep(.p-button) {
        --dev-ink: color-mix(in srgb, var(--dev-light) 76%, black);
    }
    :global(.dark .developer-settings .developer-card),
    :global(.dark .developer-settings .p-button) {
        --dev-ink: color-mix(in srgb, var(--dev-dark) 82%, white);
    }
    .developer-card :deep(.p-button) {
        color: var(--dev-ink);
        background: color-mix(in srgb, currentColor 7%, transparent);
        border-color: color-mix(in srgb, currentColor 30%, transparent);
        font-size: 0.875rem;
        padding: 0.5rem 0.75rem;
        white-space: nowrap;
    }
    .developer-card :deep(.p-button:not(:disabled):hover) {
        background: color-mix(in srgb, currentColor 14%, transparent);
        border-color: color-mix(in srgb, currentColor 55%, transparent);
    }
    @media (max-width: 639px) {
        :global(.sk-dlg__shell:has(.developer-settings) .sk-dlg__subtitle) { white-space: normal; }
        .developer-card { grid-template-columns: auto minmax(0, 1fr); }
        .developer-actions { grid-column: 2; justify-self: start; }
    }
</style>
