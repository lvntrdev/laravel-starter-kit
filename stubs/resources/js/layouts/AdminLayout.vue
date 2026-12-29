<!-- resources/js/layouts/AdminLayout.vue -->
<script setup lang="ts">
    import { useAccentColor } from '@/composables/useAccentColor';
    import { useAdminMenu } from '@/composables/useAdminMenu';
    import { useAppearanceDefaults } from '@/composables/useAppearanceDefaults';
    import { withBasePath } from '@/composables/useBasePath';
    import { useCan } from '@/composables/useCan';
    import { useCommandPalette } from '@/composables/useCommandPalette';
    import type { CommandItem } from '@/composables/useCommandPalette';
    import { useDarkMode } from '@/composables/useDarkMode';
    import { useTheme } from '@/composables/useTheme';
    import { useFlash } from '@/composables/useFlash';
    import { SK_PAGE_HEADER_KEY } from '@lvntr/components/ui/pageHeader';
    import AppShell from '@/layouts/AppShell.vue';
    import AdminFooter from '@/layouts/components/AdminFooter.vue';
    import AdminHeader from '@/layouts/components/AdminHeader.vue';
    import AdminPageHeader from '@/layouts/components/AdminPageHeader.vue';
    import AdminSidebar from '@/layouts/components/AdminSidebar.vue';
    import { Head, router, usePage } from '@inertiajs/vue3';
    import AppDialog from '@lvntr/components/ui/AppDialog.vue';
    import ConfirmDialogComponent from '@lvntr/components/ui/ConfirmDialogComponent.vue';
    import ImageLightbox from '@lvntr/components/ui/ImageLightbox.vue';
    import SkImpersonationBanner from '@lvntr/components/ui/SkImpersonationBanner.vue';
    import SkSystemBanner from '@lvntr/components/ui/SkSystemBanner.vue';
    import { settingsCommandConfig as vendorSettingsTabConfig } from '@lvntr/pages/Admin/Settings/settingsTabs';
    import settings from '@/routes/settings';
    import type { MenuItem } from '@/types';
    import { trans } from 'laravel-vue-i18n';
    import { useToast } from 'primevue/usetoast';

    // After `sk:eject Setting` the page reads its own copy of the tab list; the
    // palette must follow it (empty glob = not ejected, use the vendor list).
    const appSettingsTabs = import.meta.glob<{
        settingsTabConfig: typeof vendorSettingsTabConfig;
        settingsCommandConfig?: typeof vendorSettingsTabConfig;
    }>('../pages/Admin/Settings/settingsTabs.ts', { eager: true });
    const appTabs = Object.values(appSettingsTabs)[0];
    const settingsTabConfig = appTabs?.settingsCommandConfig ?? appTabs?.settingsTabConfig ?? vendorSettingsTabConfig;

    // Loaded on the first Cmd/Ctrl+K (or search-button) open, never before.
    const LazyCommandPalette = defineAsyncComponent(() => import('@lvntr/components/ui/SkCommandPalette.vue'));

    interface Props {
        title?: string;
        subtitle?: string;
        backUrl?: string | boolean;
    }

    const props = withDefaults(defineProps<Props>(), {
        title: '',
        subtitle: '',
        backUrl: false,
    });

    const { isDark, toggleDark } = useDarkMode();
    const { accent, setAccent, sidebarStyle, setSidebarStyle } = useAccentColor();
    const { applyFavicon } = useAppearanceDefaults();
    const { theme } = useTheme();
    const slots = useSlots();

    // Page header placement is a THEME decision, never a page decision:
    //   main  → the header renders in place, as a strip above the content.
    //   aura  → the first content card (the datatable card, the form card, an active
    //           tab's card) draws it in its own head, so the page never shows a
    //           second title block. `SkCard` claims it; see `ui/pageHeader.ts`.
    // Pages stay theme-agnostic — they always pass `title`/`subtitle`/`back-url` and
    // fill `#page-actions`, whichever theme is active.
    const hostPageHeaderInCard = computed(() => theme.value === 'aura');
    const pageHeaderCandidates = ref<symbol[]>([]);

    // ONE definition of the header, rendered either here or by the hosting card.
    // A hosting card that already carries its own title asks for `hideTitle`, so the
    // header contributes only the back button and the page actions to that card head.
    function renderPageHeader(options: { hideTitle?: boolean } = {}) {
        const bare = options.hideTitle === true;

        return h(
            AdminPageHeader,
            {
                title: bare ? '' : props.title,
                subtitle: bare ? '' : props.subtitle,
                backUrl: props.backUrl,
            },
            // Passed only when the page fills it: an always-present slot function
            // makes AdminPageHeader render its (empty) wrapper, which then eats a
            // flex gap in whatever head or toolbar hosts the header.
            slots['page-actions'] ? { actions: () => slots['page-actions']!() } : undefined,
        );
    }

    provide(SK_PAGE_HEADER_KEY, {
        candidates: pageHeaderCandidates,
        enabled: hostPageHeaderInCard,
        render: renderPageHeader,
    });

    // In a hosting theme the layout draws nothing until it knows no card wants the
    // header: cards register during the content's own first render, so rendering
    // eagerly would double the header for a frame. A page with no card at all gets
    // it back in place right after mount.
    const pageHeaderMounted = ref(false);
    onMounted(() => {
        pageHeaderMounted.value = true;
    });
    const renderPageHeaderInPlace = computed(() => {
        if (!hostPageHeaderInCard.value) return true;
        return pageHeaderMounted.value && pageHeaderCandidates.value.length === 0;
    });

    // While impersonating, SkImpersonationBanner is fixed above the shell; the
    // shell is offset below it (see the style block).
    const page = usePage();
    const impersonating = computed(
        () => (page.props.impersonation as { active?: boolean } | undefined)?.active === true,
    );

    const { flash } = useFlash();
    const toast = useToast();

    // Apply the admin-set favicon on boot (SSR-safe; no-op when none configured).
    onMounted(() => {
        applyFavicon();
    });

    const removeFinishListener = router.on('finish', () => {
        if (flash.value.success) {
            toast.add({
                severity: 'success',
                summary: trans('sk-layout.success'),
                detail: flash.value.success,
                group: 'bc',
                life: 4000,
            });
        }
        if (flash.value.error) {
            toast.add({
                severity: 'error',
                summary: trans('sk-layout.error'),
                detail: flash.value.error,
                group: 'bc',
                life: 6000,
            });
        }
        if (flash.value.warning) {
            toast.add({
                severity: 'warn',
                summary: trans('sk-layout.warning'),
                detail: flash.value.warning,
                group: 'bc',
                life: 5000,
            });
        }
        if (flash.value.info) {
            toast.add({
                severity: 'info',
                summary: trans('sk-layout.info'),
                detail: flash.value.info,
                group: 'bc',
                life: 4000,
            });
        }
    });

    onUnmounted(() => {
        removeFinishListener();
    });

    // ── Command palette (Cmd/Ctrl+K) ──
    // The shortcut is installed only while an admin layout is mounted. Entries are
    // filtered HERE with the same rules the sidebar and the settings tabs use, so
    // the palette never lists a page the user cannot open.
    const { isOpen: paletteOpen } = useCommandPalette({ shortcut: true });
    const paletteMounted = ref(false);
    watch(
        paletteOpen,
        (open) => {
            if (open) paletteMounted.value = true;
        },
        { immediate: true },
    );

    const { items: menuItems } = useAdminMenu();
    const { can, canAny, hasRole } = useCan();

    function passesGate(permission?: string | string[], role?: string | string[]): boolean {
        if (permission && !(Array.isArray(permission) ? canAny(permission) : can(permission))) return false;
        if (role && !(Array.isArray(role) ? role : [role]).some((r) => hasRole(r))) return false;
        return true;
    }

    function flag(value: boolean | (() => boolean) | undefined, fallback: boolean): boolean {
        if (value === undefined) return fallback;
        return typeof value === 'function' ? value() : value;
    }

    // `useAdminMenu` already drops hidden items and empty groups; leaves are gated
    // again so a nested (third-level) entry cannot slip past it.
    function menuCommands(items: MenuItem[], parents: string[] = []): CommandItem[] {
        return items.flatMap((item): CommandItem[] => {
            if (item.section) return [];
            const label = trans(item.title);
            if (item.children?.length) return menuCommands(item.children, [...parents, label]);
            if (!item.href || !passesGate(item.permission, item.role)) return [];

            const href = item.href;
            return [
                {
                    id: `menu:${[...parents, item.title].join('/')}`,
                    label,
                    group: trans('sk-command-palette.groups.menu'),
                    icon: item.icon,
                    keywords: parents,
                    ...(item.external ? { action: () => window.open(href, '_blank', 'noopener') } : { href }),
                },
            ];
        });
    }

    const settingsCommands = computed<CommandItem[]>(() => {
        if (!can('settings.read')) return [];
        const base = settings.index.url();

        return settingsTabConfig.tabs
            .filter((tab) => passesGate(tab.permission, tab.role) && flag(tab.visible, true) && !flag(tab.disabled, false))
            .map((tab) => ({
                id: `settings:${tab.key}`,
                label: trans(tab.label),
                group: trans('sk-command-palette.groups.settings'),
                icon: tab.icon,
                keywords: [trans('sk-menu.settings')],
                href: `${base}?${settingsTabConfig.queryParam}=${encodeURIComponent(tab.key)}`,
            }));
    });

    const paletteItems = computed<CommandItem[]>(() => [
        ...menuCommands(menuItems.value),
        ...settingsCommands.value,
        {
            id: 'command:toggle-dark',
            label: trans('sk-command-palette.commands.toggle_dark'),
            group: trans('sk-command-palette.groups.commands'),
            icon: isDark.value ? 'pi pi-sun' : 'pi pi-moon',
            action: toggleDark,
        },
        {
            id: 'command:profile',
            label: trans('sk-command-palette.commands.profile'),
            group: trans('sk-command-palette.groups.commands'),
            icon: 'pi pi-user',
            href: withBasePath('/profile'),
        },
    ]);
</script>

<template>
  <Head :title="title" />
  <SkImpersonationBanner />
  <AppShell :class="{ 'admin-layout--impersonating': impersonating }">
    <!-- Sidebar -->
    <template #sidebar="{ collapsed, mobileOpen, isMobile, closeMobile }">
      <AdminSidebar
        :collapsed="collapsed"
        :mobile-open="mobileOpen"
        :is-mobile="isMobile"
        @close-mobile="closeMobile"
      />
    </template>

    <!-- Header -->
    <template #header="{ collapsed, isMobile, toggle }">
      <AdminHeader
        :collapsed="collapsed"
        :is-mobile="isMobile"
        :is-dark="isDark"
        :accent="accent"
        :sidebar-style="sidebarStyle"
        @toggle-sidebar="toggle"
        @toggle-dark="toggleDark"
        @set-accent="setAccent"
        @set-sidebar-style="setSidebarStyle"
      />
      <SkSystemBanner />
    </template>

    <!-- Content -->
    <component
      :is="renderPageHeader"
      v-if="renderPageHeaderInPlace"
    />

    <slot />

    <!-- Footer -->
    <template #footer>
      <AdminFooter />
    </template>

    <!-- Global Overlays -->
    <template #overlays>
      <ConfirmDialogComponent />
      <ToastComponent />
      <AppDialog />
      <ImageLightbox />
      <LazyCommandPalette
        v-if="paletteMounted"
        :items="paletteItems"
      />
    </template>
  </AppShell>
</template>

<style scoped>
    /* Applied to AppShell's root (.admin-layout) only while impersonating.
       Both themes size the shell `h-screen`; max-height and margin-top are set by
       neither, so the shell shrinks under the fixed banner in every theme. `contain:
       layout` makes the shell the containing block for its fixed children (main
       sidebar, mobile drawer, overlay), so they start below the banner too, while a
       relative/static sidebar (aura desktop) is untouched. The fallback matches the
       banner's single-line min height until it publishes its measured height. */
    .admin-layout--impersonating {
        margin-top: var(--sk-impersonation-h, 2.5rem);
        max-height: calc(100vh - var(--sk-impersonation-h, 2.5rem));
        contain: layout;
    }
</style>
