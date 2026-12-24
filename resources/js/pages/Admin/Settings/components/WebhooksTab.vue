<script setup lang="ts">
    /**
     * Settings > Webhooks (system_admin only): the endpoints, and below them what
     * was sent to them. A signing secret is only ever a prop of the open dialog;
     * this tab does not keep it.
     */
    import { useApi } from '@/composables/useApi';
    import { useConfirm } from '@/composables/useConfirm';
    import { useDialog } from '@/composables/useDialog';
    import { useRefreshBus } from '@/composables/useRefreshBus';
    import { DB } from '@lvntr/components/DatatableBuilder/core';
    import type { DataTableResponse, FilterOption } from '@lvntr/components/DatatableBuilder/core/types';
    import SkDatatable from '@lvntr/components/DatatableBuilder/SkDatatable.vue';
    import { formatDateTime } from '@lvntr/components/utils/datetime';
    import { trans } from 'laravel-vue-i18n';
    import { useToast } from 'primevue/usetoast';
    import { computed, onMounted, ref } from 'vue';
    import OneTimeSecretModal from './OneTimeSecretModal.vue';
    import WebhookDeliveryDetail from './WebhookDeliveryDetail.vue';
    import WebhookEndpointForm from './WebhookEndpointForm.vue';
    import {
        STATUS_COLORS,
        STATUS_ICONS,
        STATUS_LABELS,
        WEBHOOKS_URL,
        type WebhookDelivery,
        type WebhookDeliveryWithBodies,
        type WebhookEndpoint,
        type WebhookEvent,
        type WebhookFormData,
    } from './webhooks';

    const ENDPOINTS_KEY = 'webhook-endpoints-table';
    const DELIVERIES_KEY = 'webhook-deliveries-table';

    const api = useApi();
    const toast = useToast();
    const dialog = useDialog();
    const bus = useRefreshBus();
    const { confirmDelete, confirmAction } = useConfirm();

    const events = ref<WebhookEvent[]>([]);
    const queueIsSync = ref(false);
    const endpointOptions = ref<FilterOption[]>([]);
    const testingId = ref<number | null>(null);
    const deliveriesTable = ref<InstanceType<typeof SkDatatable>>();
    const deliveriesSection = ref<HTMLElement>();

    /** The subscribable events plus the test event, which only `Send test` creates. */
    const deliveryEvents = computed<WebhookEvent[]>(() => [
        ...events.value,
        { key: 'webhook.test', label: trans('sk-webhooks.events.webhook_test') },
    ]);

    function eventLabel(key: string): string {
        return deliveryEvents.value.find((event) => event.key === key)?.label ?? key;
    }

    async function loadFormData(): Promise<void> {
        try {
            const data = await api.get<WebhookFormData>(`${WEBHOOKS_URL}/form`);
            events.value = data.events;
            queueIsSync.value = data.queue_is_sync;
        } catch {
            // useApi already showed the error; the tables work without it.
        }
    }

    /** For the delivery filter; 100 is the server's page limit. */
    async function loadEndpointOptions(): Promise<void> {
        try {
            const { data } = await api.get<DataTableResponse<WebhookEndpoint>>(`${WEBHOOKS_URL}/dt?per_page=100`);
            // Strings, because a filter restored after a reload is compared as one.
            endpointOptions.value = data.map(({ id, name }) => ({ label: name, value: String(id) }));
        } catch {
            // useApi already showed the error; the filter stays empty.
        }
    }

    onMounted(() => {
        void loadFormData();
        void loadEndpointOptions();
    });

    function endpointsChanged(): void {
        bus.refresh(ENDPOINTS_KEY, DELIVERIES_KEY);
        void loadEndpointOptions();
    }

    function notify(severity: 'success' | 'info', detail: string): void {
        toast.add({ severity, summary: trans('sk-webhooks.title'), detail, group: 'bc', life: 3000 });
    }

    function showSecret(secret: string): void {
        dialog.open(
            OneTimeSecretModal,
            { secret, type: 'webhook', onSuccess: () => dialog.close() },
            trans('sk-webhooks.secret_modal.title'),
            { width: '560px', icon: 'pi pi-key' },
        );
    }

    function openForm(endpoint: WebhookEndpoint | null): void {
        void dialog.openAsync<WebhookFormData>(
            WebhookEndpointForm,
            endpoint ? `${WEBHOOKS_URL}/form/${endpoint.id}` : `${WEBHOOKS_URL}/form`,
            trans(endpoint ? 'sk-webhooks.edit_endpoint' : 'sk-webhooks.add_endpoint'),
            {
                width: '640px',
                icon: endpoint ? 'pi pi-pencil' : 'pi pi-plus',
                mapResponse: (data) => ({ endpoint: data.endpoint, events: data.events }),
            },
            {
                onSaved: (secret: string | null) => {
                    endpointsChanged();
                    if (secret !== null) {
                        showSecret(secret);
                        return;
                    }
                    dialog.close();
                    notify('success', trans('sk-message.updated', { entity: trans('sk-webhooks.entity') }));
                },
                onCancel: () => dialog.close(),
            },
        );
    }

    function renewSecret(endpoint: WebhookEndpoint): void {
        confirmAction({
            message: trans('sk-webhooks.renew_confirm', { name: endpoint.name }),
            header: trans('sk-webhooks.renew_secret'),
            icon: 'pi pi-key',
            acceptLabel: trans('sk-webhooks.renew_secret'),
            acceptClass: 'p-button-danger',
            onAccept: async () => {
                try {
                    const { secret } = await api.post<{ secret: string }>(`${WEBHOOKS_URL}/${endpoint.id}/secret`);
                    showSecret(secret);
                } catch {
                    // useApi already showed the error.
                }
            },
        });
    }

    function remove(endpoint: WebhookEndpoint): void {
        confirmDelete(
            async () => {
                try {
                    await api.delete(`${WEBHOOKS_URL}/${endpoint.id}`);
                    const filters = deliveriesTable.value?.filters;
                    if (filters?.endpoint_id === String(endpoint.id)) filters.endpoint_id = null;
                    endpointsChanged();
                    notify('success', trans('sk-message.deleted', { entity: trans('sk-webhooks.entity') }));
                } catch {
                    // useApi already showed the error.
                }
            },
            trans('sk-webhooks.delete_confirm', { name: endpoint.name }),
        );
    }

    async function sendTest(endpoint: WebhookEndpoint): Promise<void> {
        testingId.value = endpoint.id;
        try {
            await api.post(`${WEBHOOKS_URL}/${endpoint.id}/test`);
            notify('info', trans('sk-webhooks.messages.test_queued'));
            bus.refresh(DELIVERIES_KEY);
        } catch {
            // useApi already showed the error.
        } finally {
            testingId.value = null;
        }
    }

    function showDeliveries(endpoint: WebhookEndpoint): void {
        if (deliveriesTable.value) deliveriesTable.value.filters.endpoint_id = String(endpoint.id);
        deliveriesSection.value?.scrollIntoView({ block: 'start' });
    }

    function openDelivery(delivery: WebhookDelivery): void {
        void dialog.openAsync<WebhookDeliveryWithBodies>(
            WebhookDeliveryDetail,
            `${WEBHOOKS_URL}/deliveries/${delivery.id}`,
            trans('sk-webhooks.deliveries.detail_title'),
            { width: '720px', icon: 'pi pi-send', mapResponse: (data) => ({ delivery: data }) },
            { eventLabel: eventLabel(delivery.event), onRetried: () => bus.refresh(DELIVERIES_KEY) },
        );
    }

    const endpointsConfig = computed(() => {
        const table = DB.table<WebhookEndpoint>()
            .route(`${WEBHOOKS_URL}/dt`)
            .title('sk-webhooks.title')
            .subtitle('sk-webhooks.subtitle')
            .idColumn(false)
            .create({ label: 'sk-webhooks.add_endpoint', onClick: () => openForm(null) })
            .addColumns(
                DB.column<WebhookEndpoint>().label('sk-webhooks.fields.name').key('name'),
                DB.column<WebhookEndpoint>()
                    .label('sk-webhooks.fields.url')
                    .key('url')
                    .render(
                        ({ url }, escape) =>
                            `<span class="block max-w-48 truncate font-mono" title="${escape(url)}">${escape(url)}</span>`,
                    ),
                DB.column<WebhookEndpoint>()
                    .label('sk-webhooks.fields.events')
                    .key('events')
                    .sortable(false)
                    .render((row, escape) =>
                        escape(trans('sk-webhooks.event_count', { count: String(row.events.length) })),
                    ),
                DB.column<WebhookEndpoint>()
                    .label('sk-webhooks.fields.is_active')
                    .key('is_active')
                    .tag('value')
                    .tagLabels({ true: 'sk-webhooks.fields.is_active', false: 'sk-webhooks.inactive' })
                    .colors({ true: 'emerald', false: 'slate' })
                    .tagSoft(),
            )
            .addActions(
                DB.action<WebhookEndpoint>()
                    .icon('pi pi-send')
                    .severity('info')
                    .tooltip('sk-webhooks.send_test')
                    // The server refuses a test for a disabled endpoint.
                    .disabled((row) => !row.is_active || testingId.value === row.id)
                    .handle(sendTest),
                DB.action<WebhookEndpoint>()
                    .icon('pi pi-list')
                    .severity('secondary')
                    .tooltip('sk-webhooks.show_deliveries')
                    .handle(showDeliveries),
                DB.action<WebhookEndpoint>()
                    .icon('pi pi-pencil')
                    .severity('warn')
                    .tooltip('sk-button.edit')
                    .handle(openForm),
            )
            .addMenuActions(
                DB.menuAction<WebhookEndpoint>()
                    .label(trans('sk-webhooks.renew_secret'))
                    .icon('pi pi-key')
                    .handle(renewSecret),
                DB.menuAction<WebhookEndpoint>()
                    .label(trans('sk-button.delete'))
                    .icon('pi pi-trash')
                    .handle(remove),
            );

        if (queueIsSync.value) {
            table.message({
                text: 'sk-webhooks.queue_sync_warning',
                severity: 'warn',
                icon: 'pi pi-exclamation-triangle',
            });
        }

        return table.build();
    });

    const deliveriesConfig = computed(() =>
        DB.table<WebhookDelivery>()
            .route(`${WEBHOOKS_URL}/deliveries/dt`)
            .title('sk-webhooks.deliveries.title')
            .syncUrl(false)
            .searchable(false)
            .idColumn(false)
            .addColumns(
                DB.column<WebhookDelivery>()
                    .label('sk-webhooks.deliveries.created_at')
                    .key('created_at')
                    .render((row, escape) => escape(formatDateTime(row.created_at))),
                DB.column<WebhookDelivery>()
                    .label('sk-webhooks.deliveries.endpoint')
                    .key('endpoint_name')
                    .sortable(false),
                DB.column<WebhookDelivery>()
                    .label('sk-webhooks.deliveries.event')
                    .key('event')
                    .render((row, escape) => escape(eventLabel(row.event))),
                DB.column<WebhookDelivery>()
                    .label('sk-webhooks.deliveries.status')
                    .key('status')
                    .tag('value')
                    .tagLabels(STATUS_LABELS)
                    .colors(STATUS_COLORS)
                    .icons(STATUS_ICONS)
                    .tagSoft(),
                DB.column<WebhookDelivery>()
                    .label('sk-webhooks.deliveries.response_status')
                    .key('response_status'),
                DB.column<WebhookDelivery>()
                    .label('sk-webhooks.deliveries.attempts')
                    .key('attempts')
                    .hidden(),
                DB.column<WebhookDelivery>()
                    .label('sk-webhooks.deliveries.next_attempt_at')
                    .key('next_attempt_at')
                    .sortable(false)
                    .hidden()
                    .render((row, escape) => escape(formatDateTime(row.next_attempt_at) || '-')),
            )
            .addFilters(
                DB.filter()
                    .key('endpoint_id')
                    .label('sk-webhooks.deliveries.endpoint')
                    .options(endpointOptions.value)
                    .inline(),
                DB.filter()
                    .key('event')
                    .label('sk-webhooks.deliveries.event')
                    .options(deliveryEvents.value.map(({ key, label }) => ({ label, value: key })))
                    .inline(),
                DB.filter()
                    .key('status')
                    .label('sk-webhooks.deliveries.status')
                    .options(Object.entries(STATUS_LABELS).map(([value, label]) => ({ label: trans(label), value })))
                    .inline(),
            )
            .addActions(
                DB.action<WebhookDelivery>()
                    .icon('pi pi-eye')
                    .severity('info')
                    .tooltip('sk-webhooks.deliveries.detail_title')
                    .handle(openDelivery),
            )
            .build(),
    );
</script>

<template>
    <!-- A table caps its height to the space left on the screen, which leaves the lower
         of two tables a few rows; here the page scrolls instead. The subtitle is one
         long line by default: it would run out of a phone's screen and push the
         button below itself on a wider one. (Tailwind reads a bare `_` as a space, hence `\_`.) -->
    <div
        class="space-y-6 [&_.sk-dt-toolbar\_\_head]:min-w-0! sm:[&_.sk-dt-toolbar\_\_head]:flex-1! [&_.sk-dt-toolbar\_\_subtitle]:whitespace-normal! [&_.sk-dt\_\_scroll]:max-h-none!"
    >
        <SkDatatable :config="endpointsConfig" :refresh-key="ENDPOINTS_KEY" />

        <div ref="deliveriesSection">
            <SkDatatable ref="deliveriesTable" :config="deliveriesConfig" :refresh-key="DELIVERIES_KEY">
                <template #toolbar-end>
                    <button
                        type="button"
                        class="sk-dt-colbtn"
                        :aria-label="$t('sk-button.refresh')"
                        @click="bus.refresh(DELIVERIES_KEY)"
                    >
                        <i class="pi pi-refresh" aria-hidden="true" />
                    </button>
                </template>
            </SkDatatable>
        </div>
    </div>
</template>
