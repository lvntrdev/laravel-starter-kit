<script setup lang="ts">
    import { useElementSize } from '@vueuse/core';
    import { trans } from 'laravel-vue-i18n';
    import { computed, ref } from 'vue';
    import {
        formatNumber,
        isNumber,
        linePaths,
        markClass,
        niceTicks,
        seriesColor,
        xAt,
        type SkLineSeries,
    } from './widgets';

    defineOptions({ name: 'SkLineChart' });

    interface Props {
        /** Names the chart for screen readers. Pass a translated string. */
        label: string;
        /** Horizontal axis, one entry per value. */
        labels: string[];
        series: SkLineSeries[];
        /** Formats the axis and the values, e.g. as money. Default: the active language's number format. */
        format?: (value: number) => string;
    }

    const props = withDefaults(defineProps<Props>(), {
        format: (value: number) => formatNumber(value),
    });

    // Exactly one value per label, so a short or long series cannot shift against the axis.
    const lines = computed(() =>
        props.series.map((item, index) => ({
            label: item.label,
            muted: !!item.muted,
            values: props.labels.map((_, i) => item.values[i] ?? null),
            color: item.color ?? (item.muted ? ('gray' as const) : seriesColor(index)),
        })),
    );

    const allValues = computed(() => lines.value.flatMap((line) => line.values));
    const hasData = computed(() => allValues.value.some(isNumber));
    const ticks = computed(() => niceTicks(allValues.value));
    const min = computed(() => ticks.value[0]);
    const max = computed(() => ticks.value[ticks.value.length - 1]);

    function yAt(value: number): number {
        return 100 - ((value - min.value) / (max.value - min.value)) * 100;
    }

    const drawn = computed(() => {
        // Overlapping areas hide each other, so only a single main line is filled.
        const fill = lines.value.filter((line) => !line.muted).length === 1;
        return lines.value.map((line) => ({
            ...line,
            ...linePaths(line.values, min.value, max.value),
            filled: fill && !line.muted,
        }));
    });

    // ── Horizontal labels ─────────────────────────────────────
    const plot = ref<HTMLElement | null>(null);
    const { width } = useElementSize(plot);

    const labelStep = computed(() => {
        const count = props.labels.length;
        const longest = Math.max(0, ...props.labels.map((text) => text.length));
        const fits = width.value ? Math.max(1, Math.floor(width.value / (longest * 7 + 12))) : 12;
        return Math.max(1, Math.ceil(count / fits));
    });

    // ── Readout (pointer and arrow keys) ──────────────────────
    const active = ref<number | null>(null);
    const activeIndex = computed(() =>
        active.value !== null && active.value < props.labels.length ? active.value : null,
    );

    function onPointer(event: MouseEvent): void {
        const box = plot.value?.getBoundingClientRect();
        if (!box?.width) return;
        const last = props.labels.length - 1;
        const index = Math.round(((event.clientX - box.left) / box.width) * last);
        active.value = Math.min(last, Math.max(0, index));
    }

    function onKey(event: KeyboardEvent): void {
        const last = props.labels.length - 1;
        const current = activeIndex.value ?? last;
        const target = {
            ArrowLeft: Math.max(0, current - 1),
            ArrowRight: Math.min(last, current + 1),
            Home: 0,
            End: last,
        }[event.key];

        if (target !== undefined) {
            event.preventDefault();
            active.value = target;
        } else if (event.key === 'Escape') {
            active.value = null;
        }
    }

    function valueText(value: number | null): string {
        return isNumber(value) ? props.format(value) : '–';
    }
</script>

<template>
    <p
        v-if="!hasData"
        class="py-10 text-center text-sm text-surface-500 dark:text-surface-400"
    >
        {{ trans('sk-common.no_records') }}
    </p>

    <div v-else>
        <ul
            v-if="lines.length > 1"
            class="mb-4 flex flex-wrap gap-x-4 gap-y-1 text-xs text-surface-600 dark:text-surface-300"
        >
            <li
                v-for="(line, i) in lines"
                :key="i"
                class="flex items-center gap-1.5"
            >
                <span
                    class="w-4 border-t-2 border-current"
                    :class="[markClass[line.color], line.muted && 'border-dashed']"
                />
                {{ line.label }}
            </li>
        </ul>

        <div class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 pr-3 pt-2 text-xs text-surface-500 dark:text-surface-400">
            <div
                class="flex h-56 flex-col-reverse justify-between text-right tabular-nums"
                aria-hidden="true"
            >
                <span
                    v-for="tick in ticks"
                    :key="tick"
                    class="flex h-0 items-center justify-end"
                >{{ format(tick) }}</span>
            </div>

            <div
                ref="plot"
                class="relative h-56 touch-pan-y rounded-sm focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary-500"
                role="group"
                tabindex="0"
                :aria-label="label"
                @pointermove="onPointer"
                @pointerdown="onPointer"
                @pointerleave="active = null"
                @focus="active ??= labels.length - 1"
                @blur="active = null"
                @keydown="onKey"
            >
                <svg
                    viewBox="0 0 100 100"
                    preserveAspectRatio="none"
                    class="absolute inset-0 size-full overflow-visible"
                    aria-hidden="true"
                >
                    <line
                        v-for="tick in ticks"
                        :key="tick"
                        x1="0"
                        x2="100"
                        :y1="yAt(tick)"
                        :y2="yAt(tick)"
                        class="text-surface-200 dark:text-surface-800"
                        stroke="currentColor"
                        stroke-width="1"
                        vector-effect="non-scaling-stroke"
                    />
                    <g
                        v-for="(line, i) in drawn"
                        :key="i"
                        :class="markClass[line.color]"
                    >
                        <path
                            v-if="line.filled"
                            :d="line.area"
                            fill="currentColor"
                            fill-opacity="0.1"
                        />
                        <path
                            :d="line.line"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            :stroke-dasharray="line.muted ? '4 4' : undefined"
                            vector-effect="non-scaling-stroke"
                        />
                    </g>
                </svg>

                <template v-if="activeIndex !== null">
                    <div
                        class="pointer-events-none absolute inset-y-0 w-px bg-surface-400 dark:bg-surface-500"
                        :style="{ left: `${xAt(activeIndex, labels.length)}%` }"
                    />
                    <template
                        v-for="(line, i) in lines"
                        :key="i"
                    >
                        <span
                            v-if="isNumber(line.values[activeIndex])"
                            class="pointer-events-none absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-current ring-2 ring-surface-0 dark:ring-surface-900"
                            :class="markClass[line.color]"
                            :style="{
                                left: `${xAt(activeIndex, labels.length)}%`,
                                top: `${yAt(line.values[activeIndex] as number)}%`,
                            }"
                        />
                    </template>
                    <div
                        class="pointer-events-none absolute top-0 z-10 w-max max-w-48 rounded-md border border-surface-200 bg-surface-0 px-3 py-2 shadow-md dark:border-surface-700 dark:bg-surface-800"
                        :class="xAt(activeIndex, labels.length) > 50 ? '-translate-x-[calc(100%+12px)]' : 'translate-x-3'"
                        :style="{ left: `${xAt(activeIndex, labels.length)}%` }"
                        data-sk-chart-tooltip
                    >
                        <p class="mb-1">{{ labels[activeIndex] }}</p>
                        <p
                            v-for="(line, i) in lines"
                            :key="i"
                            class="flex items-center gap-2"
                        >
                            <span
                                class="w-3 shrink-0 border-t-2 border-current"
                                :class="[markClass[line.color], line.muted && 'border-dashed']"
                            />
                            <span class="font-semibold tabular-nums text-surface-900 dark:text-surface-0">
                                {{ valueText(line.values[activeIndex]) }}
                            </span>
                            <span class="truncate">{{ line.label }}</span>
                        </p>
                    </div>
                </template>
            </div>

            <div
                class="relative col-start-2 mt-2 h-4"
                aria-hidden="true"
            >
                <template
                    v-for="(text, i) in labels"
                    :key="i"
                >
                    <span
                        v-if="i % labelStep === 0"
                        class="absolute -translate-x-1/2 whitespace-nowrap"
                        :style="{ left: `${xAt(i, labels.length)}%` }"
                    >{{ text }}</span>
                </template>
            </div>
        </div>

        <!-- The same numbers for screen readers -->
        <div class="sr-only">
            <table>
                <caption>{{ label }}</caption>
                <thead>
                    <tr>
                        <td />
                        <th
                            v-for="(line, i) in lines"
                            :key="i"
                            scope="col"
                        >
                            {{ line.label }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(text, row) in labels"
                        :key="row"
                    >
                        <th scope="row">{{ text }}</th>
                        <td
                            v-for="(line, i) in lines"
                            :key="i"
                        >
                            {{ valueText(line.values[row]) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
