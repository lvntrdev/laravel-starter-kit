<script setup lang="ts">
    import systemHealth from '@/routes/system-health';
    import { useApi } from '@/composables/useApi';
    import { trans } from 'laravel-vue-i18n';
    import { Button } from 'primevue';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import { useToast } from 'primevue/usetoast';
    import { computed, onMounted, ref, watch } from 'vue';

    interface DoctorCheck {
        name: string;
        status: 'ok' | 'warn' | 'fail';
        critical?: boolean;
        message: string;
        hint: string;
    }

    interface DoctorSummary {
        ok: number;
        warn: number;
        fail: number;
        total: number;
    }

    interface DoctorReport {
        version: number;
        generated_at: string;
        summary: DoctorSummary;
        checks: DoctorCheck[];
    }

    interface Props {
        report?: DoctorReport | null;
    }

    const props = withDefaults(defineProps<Props>(), {
        report: null,
    });

    const api = useApi({ toast: false });
    const toast = useToast();
    const running = ref(false);
    const localReport = ref<DoctorReport | null>(props.report);

    watch(
        () => props.report,
        (val) => {
            if (val) localReport.value = val;
        },
    );

    const statusConfig = {
        ok: {
            badge: 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400',
            icon: 'pi pi-check-circle text-emerald-500',
            row: '',
            banner: '',
        },
        warn: {
            badge: 'bg-amber-100 text-amber-900 dark:bg-amber-500/10 dark:text-amber-200',
            icon: 'pi pi-exclamation-triangle text-amber-700 dark:text-amber-300',
            row: 'bg-amber-50/50 dark:bg-amber-500/5',
            banner: 'border-amber-200 bg-amber-50 dark:border-amber-400/30 dark:bg-amber-400/10',
        },
        fail: {
            badge: 'bg-red-100 text-red-900 dark:bg-red-500/10 dark:text-red-200',
            icon: 'pi pi-times-circle text-red-700 dark:text-red-300',
            row: 'bg-red-50/50 dark:bg-red-500/5',
            banner: 'border-red-200 bg-red-50 dark:border-red-400/30 dark:bg-red-400/10',
        },
    } as const;

    const checks = computed(() => (localReport.value?.checks ?? []).map((check) => {
        const urgent = check.status === 'fail' || check.critical === true;

        return {
            ...check,
            urgent,
            style: statusConfig[urgent ? 'fail' : check.status],
            label: trans('sk-system-health.status_' + (check.critical ? 'critical' : check.status)),
        };
    }));

    const problemChecks = computed(() => checks.value
        .filter((check) => check.status !== 'ok')
        .sort((a, b) => Number(b.urgent) - Number(a.urgent)),
    );

    onMounted(() => {
        if (!localReport.value) {
            runChecks();
        }
    });

    async function runChecks(): Promise<void> {
        if (running.value) return;

        running.value = true;

        try {
            const data = await api.post<{ report: DoctorReport; type: string; message: string }>(
                systemHealth.run.url(),
            );

            localReport.value = data.report;

            toast.add({
                severity: data.type === 'error' ? 'error' : data.type === 'warning' ? 'warn' : 'success',
                summary: data.message,
                group: 'bc',
                life: 5000,
            });
        } catch {
            toast.add({
                severity: 'error',
                summary: trans('sk-system-health.load_error'),
                group: 'bc',
                life: 5000,
            });
        } finally {
            running.value = false;
        }
    }
</script>

<template>
    <SkCard flush>
        <template #title>{{ $t('sk-system-health.title') }}</template>
        <template #subtitle>
            {{ $t('sk-system-health.subtitle') }}
        </template>
        <template #actions>
            <Button
                :label="running ? $t('sk-system-health.running') : $t('sk-system-health.run_button')"
                icon="pi pi-refresh"
                :loading="running"
                :disabled="running"
                size="small"
                outlined
                @click="runChecks"
            />
        </template>
        <template #content>
            <div
                v-if="running && !localReport"
                class="flex flex-col items-center gap-3 px-6 py-16 text-surface-400 dark:text-surface-500"
            >
                <i class="pi pi-spin pi-spinner text-4xl" />
                <p class="text-base">
                    {{ $t('sk-system-health.running') }}
                </p>
            </div>

            <div v-else class="flex flex-col">
                <section v-if="problemChecks.length" class="flex flex-col gap-3 px-3 py-4 sm:px-6 sm:py-5">
                    <div
                        v-for="check in problemChecks"
                        :key="'banner-' + check.name"
                        class="flex items-start gap-3 rounded-md border px-4 py-3"
                        :class="check.style.banner"
                    >
                        <i :class="check.style.icon" class="mt-1 shrink-0 text-base" aria-hidden="true" />
                        <div class="min-w-0 flex-1 text-base leading-relaxed [overflow-wrap:anywhere]">
                            <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                                <h3
                                    class="font-semibold"
                                    :class="check.urgent ? 'text-red-900 dark:text-red-200' : 'text-surface-950 dark:text-surface-0'"
                                >
                                    {{ check.name }}
                                </h3>
                                <span class="rounded px-2 py-0.5 text-xs font-semibold" :class="check.style.badge">
                                    {{ check.label }}
                                </span>
                            </div>
                            <p class="mt-1 text-surface-800 dark:text-surface-100">{{ check.message }}</p>
                            <p v-if="check.hint" class="mt-1 text-surface-700 dark:text-surface-200">
                                <strong class="font-semibold">{{ $t('sk-system-health.banner_hint_prefix') }}:</strong>
                                {{ check.hint }}
                            </p>
                        </div>
                    </div>
                </section>

                <section
                    :class="problemChecks.length ? 'border-t border-surface-200 dark:border-surface-700' : ''"
                >
                    <div
                        v-if="!checks.length"
                        class="flex flex-col items-center gap-3 px-6 py-16 text-surface-400 dark:text-surface-500"
                    >
                        <i class="pi pi-info-circle text-4xl" />
                        <p class="text-base">
                            {{ $t('sk-system-health.no_results') }}
                        </p>
                    </div>

                    <div v-else class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="border-b border-surface-200 bg-surface-50 dark:border-surface-700 dark:bg-surface-800/50">
                                <tr class="text-left text-xs font-semibold uppercase tracking-wider text-surface-500 dark:text-surface-400">
                                    <th class="px-6 py-3">
                                        {{ $t('sk-system-health.col_check') }}
                                    </th>
                                    <th class="w-32 px-6 py-3">
                                        {{ $t('sk-system-health.col_status') }}
                                    </th>
                                    <th class="px-6 py-3">
                                        {{ $t('sk-system-health.col_message') }}
                                    </th>
                                    <th class="px-6 py-3">
                                        {{ $t('sk-system-health.col_hint') }}
                                    </th>
                                </tr>
                            </thead>

                            <tbody class="divide-y divide-surface-200 dark:divide-surface-700">
                                <tr
                                    v-for="check in checks"
                                    :key="check.name"
                                    class="transition-colors hover:bg-surface-50 dark:hover:bg-surface-800/50"
                                    :class="check.style.row"
                                >
                                    <td class="px-6 py-3.5 whitespace-nowrap">
                                        <div class="flex items-center gap-2.5">
                                            <i :class="check.style.icon" class="text-[15px]" />
                                            <span class="text-base font-semibold text-surface-900 dark:text-surface-0">
                                                {{ check.name }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-6 py-3.5">
                                        <span
                                            class="inline-flex h-6 items-center gap-1.5 rounded-full px-2.5 text-xs font-semibold"
                                            :class="check.style.badge"
                                        >
                                            <span class="h-1.5 w-1.5 rounded-full bg-current" />
                                            {{ check.label }}
                                        </span>
                                    </td>
                                    <td class="px-6 py-3.5 text-[13px] leading-relaxed text-surface-600 dark:text-surface-300">
                                        {{ check.message }}
                                    </td>
                                    <td class="px-6 py-3.5 text-[13px] leading-relaxed text-surface-700 dark:text-surface-200">
                                        <span v-if="check.hint">{{ check.hint }}</span>
                                        <span v-else class="text-surface-300 dark:text-surface-600">&mdash;</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </template>
    </SkCard>
</template>
