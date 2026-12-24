<script setup lang="ts">
    /**
     * SkNotificationBell
     *
     * Topbar bell with the unread-notification count. Pass the host's button
     * class through `class` (e.g. `admin-header__btn`). The list panel is an
     * async chunk, mounted on the first open only.
     */
    import { trans } from 'laravel-vue-i18n';
    import Badge from 'primevue/badge';
    import { computed, defineAsyncComponent, nextTick, ref, watch } from 'vue';
    import { useNotifications } from '@/composables/useNotifications';

    defineOptions({ name: 'SkNotificationBell', inheritAttrs: false });

    const SkNotificationPanel = defineAsyncComponent(() => import('./SkNotificationPanel.vue'));

    const { unreadCount } = useNotifications({ autoRefresh: true });

    const buttonRef = ref<HTMLElement | null>(null);
    const panelRef = ref<{ toggle: (anchor: HTMLElement) => void } | null>(null);
    const panelMounted = ref(false);
    const open = ref(false);
    let pendingOpen = false;

    const badge = computed(() => (unreadCount.value > 99 ? '99+' : String(unreadCount.value)));

    const label = computed(() =>
        unreadCount.value > 0
            ? `${trans('sk-notification.title')} (${trans('sk-notification.unread_count', { count: badge.value })})`
            : trans('sk-notification.title'),
    );

    function toggle(): void {
        if (!buttonRef.value) return;

        if (panelRef.value) {
            panelRef.value.toggle(buttonRef.value);
            return;
        }

        pendingOpen = true;
        panelMounted.value = true;
    }

    // The async panel's ref is only set once its chunk has loaded; open it then.
    // Popover teleports its content one tick after mounting. Opened before that,
    // it skips the enter transition: no position, no `show`, no list.
    watch(panelRef, async (panel) => {
        if (!panel || !pendingOpen) return;
        pendingOpen = false;
        await nextTick();
        if (buttonRef.value) panel.toggle(buttonRef.value);
    });
</script>

<template>
    <button
        ref="buttonRef"
        type="button"
        v-bind="$attrs"
        class="relative"
        :class="{ 'admin-header__btn--active': open }"
        :title="trans('sk-notification.title')"
        :aria-label="label"
        aria-haspopup="dialog"
        :aria-expanded="open"
        @click="toggle"
    >
        <i class="pi pi-bell" />
        <Badge
            v-if="unreadCount > 0"
            :value="badge"
            severity="danger"
            size="small"
            class="pointer-events-none absolute -right-0.5 -top-0.5 shadow-[0_0_0_2px_var(--admin-header-bg)]"
            aria-hidden="true"
        />
    </button>
    <SkNotificationPanel
        v-if="panelMounted"
        ref="panelRef"
        @show="open = true"
        @hide="open = false"
    />
</template>
