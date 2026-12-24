<script setup lang="ts">
    /**
     * One webhook delivery: its outcome, what was sent and how the receiver
     * answered. The answer is foreign text and is only ever shown as text.
     */
    import { useApi } from '@/composables/useApi';
    import { formatDateTime } from '@lvntr/components/utils/datetime';
    import { trans } from 'laravel-vue-i18n';
    import { Button, Tag } from 'primevue';
    import { useToast } from 'primevue/usetoast';
    import { computed, ref } from 'vue';
    import {
        STATUS_COLORS,
        STATUS_ICONS,
        STATUS_LABELS,
        WEBHOOKS_URL,
        type WebhookDeliveryWithBodies,
    } from './webhooks';

    interface Props {
        delivery: WebhookDeliveryWithBodies;
        eventLabel: string;
        onRetried?: () => void;
    }

    const props = withDefaults(defineProps<Props>(), { onRetried: undefined });

    const api = useApi();
    const toast = useToast();

    const current = ref(props.delivery);
    const retrying = ref(false);

    const facts = computed(() => {
        const { attempts, last_attempt_at, next_attempt_at, response_status, duration_ms, created_at } = current.value;

        return [
            { label: 'sk-webhooks.deliveries.endpoint', value: current.value.endpoint_name },
            { label: 'sk-webhooks.deliveries.event', value: props.eventLabel },
            { label: 'sk-webhooks.deliveries.attempts', value: String(attempts) },
            { label: 'sk-webhooks.deliveries.response_status', value: response_status },
            {
                label: 'sk-webhooks.deliveries.duration',
                value: duration_ms === null ? null : trans('sk-webhooks.deliveries.duration_ms', { ms: String(duration_ms) }),
            },
            { label: 'sk-webhooks.deliveries.created_at', value: formatDateTime(created_at) },
            { label: 'sk-webhooks.deliveries.last_attempt_at', value: formatDateTime(last_attempt_at) },
            { label: 'sk-webhooks.deliveries.next_attempt_at', value: formatDateTime(next_attempt_at) },
        ];
    });

    const prettyPayload = computed(() => {
        try {
            return JSON.stringify(JSON.parse(current.value.payload), null, 2);
        } catch {
            return current.value.payload;
        }
    });

    async function retry(): Promise<void> {
        retrying.value = true;
        try {
            current.value = await api.post<WebhookDeliveryWithBodies>(
                `${WEBHOOKS_URL}/deliveries/${current.value.id}/retry`,
            );
            toast.add({
                severity: 'info',
                summary: trans('sk-webhooks.title'),
                detail: trans('sk-webhooks.messages.retry_queued'),
                group: 'bc',
                life: 3000,
            });
            props.onRetried?.();
        } catch {
            // useApi already showed the error.
        } finally {
            retrying.value = false;
        }
    }
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <Tag
                class="p-tag-soft"
                :value="$t(STATUS_LABELS[current.status])"
                :severity="STATUS_COLORS[current.status]"
                :icon="STATUS_ICONS[current.status]"
            />
            <Button
                :label="$t('sk-webhooks.retry')"
                icon="pi pi-replay"
                size="small"
                :loading="retrying"
                :disabled="!current.can_retry"
                @click="retry"
            />
        </div>

        <div v-if="current.error">
            <h3 class="mb-1 text-sm font-semibold text-surface-700 dark:text-surface-300">
                {{ $t('sk-webhooks.deliveries.error') }}
            </h3>
            <p class="text-sm break-words text-red-700 dark:text-red-400">{{ current.error }}</p>
        </div>

        <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div v-for="fact in facts" :key="fact.label" class="min-w-0">
                <dt class="text-xs font-medium text-surface-500 dark:text-surface-400">{{ $t(fact.label) }}</dt>
                <dd class="mt-1 text-sm break-words text-surface-800 dark:text-surface-200">{{ fact.value || '-' }}</dd>
            </div>
            <div class="col-span-full min-w-0">
                <dt class="text-xs font-medium text-surface-500 dark:text-surface-400">
                    {{ $t('sk-webhooks.deliveries.id') }}
                </dt>
                <dd class="mt-1 font-mono text-sm break-words text-surface-800 dark:text-surface-200">
                    {{ current.uuid }}
                </dd>
            </div>
        </dl>

        <div>
            <h3 class="mb-2 text-sm font-semibold text-surface-700 dark:text-surface-300">
                {{ $t('sk-webhooks.deliveries.payload') }}
            </h3>
            <pre
                class="max-h-72 overflow-auto rounded bg-surface-50 p-3 text-xs text-surface-700 dark:bg-surface-800 dark:text-surface-300"
                tabindex="0"
                role="region"
                :aria-label="$t('sk-webhooks.deliveries.payload')"
            >{{ prettyPayload }}</pre>
        </div>

        <div v-if="current.response_excerpt">
            <h3 class="mb-2 text-sm font-semibold text-surface-700 dark:text-surface-300">
                {{ $t('sk-webhooks.deliveries.response_excerpt') }}
            </h3>
            <pre
                class="max-h-48 overflow-auto rounded bg-surface-50 p-3 text-xs break-words whitespace-pre-wrap text-surface-700 dark:bg-surface-800 dark:text-surface-300"
                tabindex="0"
                role="region"
                :aria-label="$t('sk-webhooks.deliveries.response_excerpt')"
            >{{ current.response_excerpt }}</pre>
        </div>
    </div>
</template>
