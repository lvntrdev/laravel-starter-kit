<script setup lang="ts">
    import { computed } from 'vue';
    import SkCard from '../SkCard.vue';
    import SkSparkline from './SkSparkline.vue';
    import { badgeClass, formatNumber, type SkTrend, type SkWidgetColor } from './widgets';

    defineOptions({ name: 'SkStatCard' });

    interface Props {
        /** Pass a translated string. */
        label: string;
        /** A number is formatted for the active language; a string is shown as given. */
        value: string | number;
        /** Change against the previous period, e.g. `+12.4%`. */
        delta?: string;
        /** Direction of the change: sets the arrow and the color of `delta`. */
        trend?: SkTrend;
        /** Show a fall as good and a rise as bad, e.g. for errors or refunds. */
        lowerIsBetter?: boolean;
        /** PrimeIcons class, e.g. `pi pi-wallet`. */
        icon?: string;
        color?: SkWidgetColor;
        /** Recent values, drawn as a small line under the number. */
        spark?: number[];
    }

    const props = withDefaults(defineProps<Props>(), {
        delta: undefined,
        trend: 'flat',
        lowerIsBetter: false,
        icon: undefined,
        color: 'primary',
        spark: undefined,
    });

    const displayValue = computed(() => (typeof props.value === 'number' ? formatNumber(props.value) : props.value));

    const deltaClass = computed(() => {
        if (props.trend === 'flat') return badgeClass.gray;
        return (props.trend === 'up') !== props.lowerIsBetter ? badgeClass.emerald : badgeClass.rose;
    });
</script>

<template>
    <SkCard :host-page-header="false">
        <div
            v-if="icon || delta"
            class="mb-4 flex items-start justify-between gap-3"
        >
            <div
                v-if="icon"
                class="flex size-10 shrink-0 items-center justify-center rounded-lg"
                :class="badgeClass[color]"
            >
                <i
                    :class="icon"
                    class="text-lg"
                    aria-hidden="true"
                />
            </div>
            <span
                v-if="delta"
                class="ml-auto inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium"
                :class="deltaClass"
            >
                <i
                    v-if="trend !== 'flat'"
                    :class="trend === 'up' ? 'pi pi-arrow-up' : 'pi pi-arrow-down'"
                    class="text-[10px]"
                    aria-hidden="true"
                />
                {{ delta }}
            </span>
        </div>

        <p class="text-sm text-surface-500 dark:text-surface-400">{{ label }}</p>
        <p class="mt-1 text-2xl font-bold text-surface-900 dark:text-surface-0">{{ displayValue }}</p>

        <SkSparkline
            v-if="spark?.length"
            class="mt-3"
            :values="spark"
            :color="color"
        />
    </SkCard>
</template>
