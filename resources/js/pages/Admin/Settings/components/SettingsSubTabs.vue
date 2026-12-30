<script setup lang="ts" generic="Key extends string">
    import { nextTick, ref, useId, watch } from 'vue';
    import SkCard from '@lvntr/components/ui/SkCard.vue';

    defineProps<{
        tabs: { key: Key; label: string; icon?: string }[];
        title: string;
        subtitle: string;
        padded?: boolean;
    }>();
    const active = defineModel<Key>({ required: true });
    const id = useId();
    const nav = ref<HTMLElement>();

    function moveFocus(event: KeyboardEvent, index: number): void {
        const buttons = nav.value?.querySelectorAll('button');
        if (!buttons?.length) return;
        const count = buttons.length;
        const positions: Record<string, number> = {
            ArrowLeft: (index + count - 1) % count,
            ArrowRight: (index + 1) % count,
            Home: 0,
            End: count - 1,
        };
        if (!Object.hasOwn(positions, event.key)) return;
        event.preventDefault();
        buttons[positions[event.key]].focus();
    }

    // Reveal a deep-linked tab without scrolling the surrounding settings page.
    watch(active, async () => {
        await nextTick();
        const row = nav.value;
        const selected = row?.querySelector<HTMLElement>('[aria-selected="true"]');
        if (!row || !selected || row.scrollWidth <= row.clientWidth) return;
        const bounds = row.getBoundingClientRect();
        const target = selected.getBoundingClientRect();
        if (target.left < bounds.left) row.scrollLeft += target.left - bounds.left;
        else if (target.right > bounds.right) row.scrollLeft += target.right - bounds.right;
    }, { immediate: true });
</script>

<template>
    <SkCard flush :title="title" :subtitle="subtitle">
        <template v-if="$slots['title-end']" #title-end>
            <slot name="title-end" />
        </template>
        <nav
            v-if="tabs.length > 1"
            ref="nav"
            class="flex overflow-x-auto border-b border-surface-200 dark:border-surface-700"
            role="tablist"
            aria-orientation="horizontal"
            :aria-label="title"
        >
            <button
                v-for="(tab, i) in tabs"
                :id="id + '-tab-' + tab.key"
                :key="tab.key"
                type="button"
                role="tab"
                :aria-selected="active === tab.key"
                :aria-controls="id + '-panel'"
                :tabindex="active === tab.key ? 0 : -1"
                class="inline-flex h-14 shrink-0 items-center gap-2 border-b-[3px] text-sm font-semibold whitespace-nowrap transition-colors focus-visible:-outline-offset-2"
                :class="[
                    i === 0 ? 'pl-6 pr-5' : 'px-5',
                    active === tab.key
                        ? 'border-primary-500 text-surface-900 dark:text-surface-100'
                        : 'border-transparent text-surface-500 hover:text-surface-700 dark:text-surface-400 dark:hover:text-surface-200',
                ]"
                @keydown="moveFocus($event, i)"
                @click="active = tab.key"
            >
                <i
                    v-if="tab.icon"
                    :class="[tab.icon, active === tab.key ? 'text-primary-500 dark:text-primary-400' : 'text-surface-400']"
                    class="text-base"
                    aria-hidden="true"
                />
                {{ $t(tab.label) }}
            </button>
        </nav>
        <div
            :id="id + '-panel'"
            class="settings-panel"
            :class="{ 'sk-card__body': padded }"
            :role="tabs.length > 1 ? 'tabpanel' : undefined"
            :aria-labelledby="tabs.length > 1 ? id + '-tab-' + active : undefined"
            :tabindex="tabs.length > 1 ? 0 : undefined"
        >
            <slot />
        </div>
        <template v-if="$slots.footer" #footer>
            <slot name="footer" />
        </template>
    </SkCard>
</template>

<style scoped>
    /* Forms and datatables already supply their own body and footer spacing.
       Merge only the leading surface, leaving secondary cards and dialogs alone. */
    .settings-panel > :deep(.sk-card:first-child),
    .settings-panel > :deep(div:not(.sk-card):first-child > .sk-card:first-child) {
        border: 0;
        border-radius: 0;
        box-shadow: none;
    }
</style>
