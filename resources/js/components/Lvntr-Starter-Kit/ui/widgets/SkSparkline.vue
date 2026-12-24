<script setup lang="ts">
    import { computed } from 'vue';
    import { isNumber, linePaths, markClass, type SkWidgetColor } from './widgets';

    defineOptions({ name: 'SkSparkline' });

    interface Props {
        values: number[];
        color?: SkWidgetColor;
        /** Text for screen readers. Without it the line is treated as decoration. */
        label?: string;
    }

    const props = withDefaults(defineProps<Props>(), {
        color: 'primary',
        label: undefined,
    });

    const paths = computed(() => {
        const numbers = props.values.filter(isNumber);
        if (!numbers.length) return null;

        const min = Math.min(...numbers);
        const max = Math.max(...numbers);
        // A flat series runs through the middle instead of along the bottom edge.
        return min === max ? linePaths(props.values, min - 1, max + 1) : linePaths(props.values, min, max);
    });
</script>

<template>
    <svg
        viewBox="0 0 100 100"
        preserveAspectRatio="none"
        class="block h-10 w-full overflow-visible"
        :class="markClass[color]"
        :role="label ? 'img' : undefined"
        :aria-label="label"
        :aria-hidden="label ? undefined : 'true'"
    >
        <template v-if="paths">
            <path
                :d="paths.area"
                fill="currentColor"
                fill-opacity="0.1"
            />
            <path
                :d="paths.line"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                vector-effect="non-scaling-stroke"
            />
        </template>
    </svg>
</template>
