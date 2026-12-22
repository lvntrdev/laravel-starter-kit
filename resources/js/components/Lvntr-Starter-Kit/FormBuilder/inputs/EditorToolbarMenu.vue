<script setup lang="ts">
    import { ref } from 'vue';
    import Button from 'primevue/button';
    import Menu from 'primevue/menu';
    import type { MenuItem } from 'primevue/menuitem';
    import Tooltip from 'primevue/tooltip';

    const vTooltip = Tooltip;

    /** One editor toolbar dropdown. `item.active` marks the choice in effect at the caret. */
    interface Props {
        label: string;
        items: MenuItem[];
        icon?: string;
        /** Visible trigger text; without it the trigger shows the icon only. */
        text?: string;
        active?: boolean;
        disabled?: boolean;
    }

    defineProps<Props>();

    const menu = ref<InstanceType<typeof Menu> | null>(null);
    const open = ref(false);
</script>

<template>
    <span class="inline-flex">
        <Button
            v-tooltip.top="{ value: label, disabled: open }"
            type="button"
            size="small"
            text
            class="h-8 min-w-8 gap-1.5 px-2 py-0"
            :class="{ 'w-full justify-between': text }"
            :severity="active ? 'primary' : 'secondary'"
            :aria-label="text && text !== label ? `${label}: ${text}` : label"
            aria-haspopup="menu"
            :aria-expanded="open"
            :disabled="disabled"
            @click="menu?.toggle($event)"
        >
            <!-- `!`: primeicons.css is unlayered and pins 1rem, bigger than the plain buttons' icons. -->
            <i v-if="icon" :class="icon" class="text-sm!" aria-hidden="true" />
            <span v-if="text" class="truncate">{{ text }}</span>
            <i class="pi pi-chevron-down text-[0.625rem]! opacity-60" aria-hidden="true" />
        </Button>
        <Menu
            ref="menu"
            :model="items"
            popup
            :aria-label="label"
            :pt="{
                item: ({ context }) =>
                    context.item.active === undefined
                        ? {}
                        : { role: 'menuitemcheckbox', 'aria-checked': context.item.active },
            }"
            @show="open = true"
            @hide="open = false"
        >
            <template #item="{ item, props: itemProps }">
                <a v-bind="itemProps.action" class="flex items-center gap-2.5 text-sm">
                    <i v-if="item.icon" :class="item.icon" aria-hidden="true" />
                    <span class="flex-1">{{ item.label }}</span>
                    <i v-if="item.active" class="pi pi-check text-xs! text-primary-500" aria-hidden="true" />
                </a>
            </template>
        </Menu>
    </span>
</template>
