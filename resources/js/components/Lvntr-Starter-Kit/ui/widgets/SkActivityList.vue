<script setup lang="ts">
    import { trans } from 'laravel-vue-i18n';
    import { badgeClass, type SkActivityItem } from './widgets';

    defineOptions({ name: 'SkActivityList' });

    defineProps<{ items: SkActivityItem[] }>();

    defineSlots<{
        /** Replaces the sentence of an entry, e.g. for another word order or a link. */
        text?: (props: { item: SkActivityItem }) => unknown;
    }>();
</script>

<template>
    <p
        v-if="!items.length"
        class="py-10 text-center text-sm text-surface-500 dark:text-surface-400"
    >
        {{ trans('sk-common.no_records') }}
    </p>

    <ul
        v-else
        class="space-y-4"
    >
        <li
            v-for="(item, i) in items"
            :key="item.id ?? i"
            class="flex gap-3"
        >
            <div
                class="flex size-8 shrink-0 items-center justify-center rounded-full"
                :class="badgeClass[item.color ?? 'primary']"
            >
                <i
                    :class="item.icon"
                    class="text-sm"
                    aria-hidden="true"
                />
            </div>
            <div class="min-w-0 flex-1">
                <p class="text-sm text-surface-800 dark:text-surface-200">
                    <slot
                        name="text"
                        :item="item"
                    >
                        <template v-if="item.actor"><span class="font-medium">{{ item.actor }}</span></template>
                        {{ item.text }}
                        <template v-if="item.target"><span class="font-medium">{{ item.target }}</span></template>
                    </slot>
                </p>
                <p
                    v-if="item.time"
                    class="mt-0.5 text-xs text-surface-500 dark:text-surface-400"
                >
                    {{ item.time }}
                </p>
            </div>
        </li>
    </ul>
</template>
