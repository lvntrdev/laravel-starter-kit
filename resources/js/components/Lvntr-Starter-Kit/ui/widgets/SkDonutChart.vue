<script setup lang="ts">
    import { trans } from 'laravel-vue-i18n';
    import { computed } from 'vue';
    import { formatNumber, isNumber, markClass, seriesColor, type SkDonutSegment } from './widgets';

    defineOptions({ name: 'SkDonutChart' });

    interface Props {
        /** Parts of a whole. Six at most read well; group the rest into "Other". */
        segments: SkDonutSegment[];
        /** Small text above the total, e.g. a translated "Total". */
        totalLabel?: string;
        /** Formats the values and the total. Default: the active language's number format. */
        format?: (value: number) => string;
    }

    const props = withDefaults(defineProps<Props>(), {
        totalLabel: undefined,
        format: (value: number) => formatNumber(value),
    });

    const RADIUS = 54;
    const LENGTH = 2 * Math.PI * RADIUS;
    const GAP = 2;

    // A part of a whole cannot be negative.
    const values = computed(() => props.segments.map(({ value }) => (isNumber(value) ? Math.max(0, value) : 0)));
    const total = computed(() => values.value.reduce((sum, value) => sum + value, 0));

    const parts = computed(() => {
        const gap = values.value.filter((value) => value > 0).length > 1 ? GAP : 0;
        let start = 0;

        return props.segments.map((segment, index) => {
            const share = total.value ? values.value[index] / total.value : 0;
            const length = share * LENGTH;
            const part = {
                label: segment.label,
                value: props.format(values.value[index]),
                percent: formatNumber(share, { style: 'percent', maximumFractionDigits: 0 }),
                color: segment.color ?? seriesColor(index),
                visible: share > 0,
                dash: `${Math.max(length - gap, 1)} ${LENGTH}`,
                offset: -start,
            };
            start += length;
            return part;
        });
    });
</script>

<template>
    <p
        v-if="!total"
        class="py-10 text-center text-sm text-surface-500 dark:text-surface-400"
    >
        {{ trans('sk-common.no_records') }}
    </p>

    <div v-else>
        <div class="relative mx-auto size-40">
            <svg
                viewBox="0 0 160 160"
                class="size-full -rotate-90"
                aria-hidden="true"
            >
                <template
                    v-for="(part, i) in parts"
                    :key="i"
                >
                    <circle
                        v-if="part.visible"
                        cx="80"
                        cy="80"
                        :r="RADIUS"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="20"
                        :class="markClass[part.color]"
                        :stroke-dasharray="part.dash"
                        :stroke-dashoffset="part.offset"
                    />
                </template>
            </svg>
            <div class="absolute inset-0 flex flex-col items-center justify-center">
                <span
                    v-if="totalLabel"
                    class="text-xs text-surface-500 dark:text-surface-400"
                >{{ totalLabel }}</span>
                <span class="text-xl font-bold text-surface-900 dark:text-surface-0">{{ format(total) }}</span>
            </div>
        </div>

        <ul class="mt-4 space-y-2 text-sm">
            <li
                v-for="(part, i) in parts"
                :key="i"
                class="flex items-center gap-2"
            >
                <span
                    class="size-2.5 shrink-0 rounded-full bg-current"
                    :class="markClass[part.color]"
                />
                <span class="min-w-0 flex-1 truncate text-surface-700 dark:text-surface-300">{{ part.label }}</span>
                <span class="tabular-nums text-surface-500 dark:text-surface-400">{{ part.value }}</span>
                <span class="w-10 text-right font-medium tabular-nums text-surface-900 dark:text-surface-0">
                    {{ part.percent }}
                </span>
            </li>
        </ul>
    </div>
</template>
