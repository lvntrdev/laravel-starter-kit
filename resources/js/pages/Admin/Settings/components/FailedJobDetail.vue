<script setup lang="ts">
    /**
     * One failed job with its whole exception. The exception is foreign text and is
     * only ever shown as text.
     */
    import { formatDateTime } from '@lvntr/components/utils/datetime';
    import { computed } from 'vue';
    import type { FailedJobWithException } from './failedJobs';

    const props = defineProps<{ job: FailedJobWithException }>();

    const facts = computed(() => [
        { label: 'sk-failed-jobs.fields.failed_at', value: formatDateTime(props.job.failed_at) },
        { label: 'sk-failed-jobs.fields.queue', value: props.job.queue },
        { label: 'sk-failed-jobs.fields.connection', value: props.job.connection },
    ]);
</script>

<template>
    <div class="space-y-5">
        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="col-span-full min-w-0">
                <dt class="text-xs font-medium text-surface-500 dark:text-surface-400">
                    {{ $t('sk-failed-jobs.fields.name') }}
                </dt>
                <dd class="mt-1 font-mono text-sm break-words text-surface-800 dark:text-surface-200">{{ job.name }}</dd>
            </div>
            <div v-for="fact in facts" :key="fact.label" class="min-w-0">
                <dt class="text-xs font-medium text-surface-500 dark:text-surface-400">{{ $t(fact.label) }}</dt>
                <dd class="mt-1 text-sm break-words text-surface-800 dark:text-surface-200">{{ fact.value || '-' }}</dd>
            </div>
        </dl>

        <p v-if="!job.can_retry" class="text-sm text-amber-700 dark:text-amber-400">
            {{ $t('sk-failed-jobs.retry_unavailable') }}
        </p>

        <div>
            <h3 class="mb-2 text-sm font-semibold text-surface-700 dark:text-surface-300">
                {{ $t('sk-failed-jobs.fields.exception') }}
            </h3>
            <pre
                class="max-h-96 overflow-auto rounded bg-surface-50 p-3 text-xs break-words whitespace-pre-wrap text-surface-700 dark:bg-surface-800 dark:text-surface-300"
                tabindex="0"
                role="region"
                :aria-label="$t('sk-failed-jobs.fields.exception')"
            >{{ job.exception }}</pre>
        </div>
    </div>
</template>
