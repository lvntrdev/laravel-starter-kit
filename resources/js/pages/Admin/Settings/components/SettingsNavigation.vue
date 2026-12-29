<script setup lang="ts">
    import { computed } from 'vue';
    import { useCan } from '@/composables/useCan';
    import { useActiveTab } from '@lvntr/components/TabBuilder/core/useActiveTab';
    import SkTabs from '@lvntr/components/TabBuilder/SkTabs.vue';
    import type { TabBuilderConfig, TabItemConfig } from '@lvntr/components/TabBuilder/core';
    import { settingsGroups, settingsTabConfig } from '../settingsTabs';
    import SettingsSubTabs from './SettingsSubTabs.vue';

    const { can, canAny, hasRole } = useCan();

    function allowed(tab: TabItemConfig): boolean {
        const { permission, role, visible, disabled } = tab;
        if (permission && !(Array.isArray(permission) ? canAny(permission) : can(permission))) return false;
        if (role && !(Array.isArray(role) ? role.some(hasRole) : hasRole(role))) return false;
        if (typeof disabled === 'function' ? disabled() : disabled) return false;
        return (typeof visible === 'function' ? visible() : visible) ?? true;
    }

    // The first accessible destination opens the group. Other destinations
    // select the same sidebar item without rewriting the incoming URL.
    const groups = computed(() => settingsGroups.flatMap(({ item, tabs, title, subtitle }) => {
        const visible = tabs.filter(allowed);
        if (!visible.length) return [];
        return [{
            item: { ...item, key: visible[0].key, urlAliases: visible.slice(1).map((tab) => tab.key) },
            tabs: visible,
            title,
            subtitle,
        }];
    }));
    const sidebar = computed<TabBuilderConfig>(() => ({
        ...settingsTabConfig,
        tabs: groups.value.map((group) => group.item),
    }));
    const destinations = computed(() => groups.value.flatMap((group) => group.tabs));
    const options = { queryParam: settingsTabConfig.queryParam, syncUrl: true, history: 'replace' } as const;
    const { activeKey: activeTab } = useActiveTab(destinations, { ...options, urlMode: 'server' });

    // Security keeps its forms mounted. Update its URL without a server visit
    // so switching sections neither trips leave guards nor resets dirty fields.
    const { select: selectSection } = useActiveTab(destinations, { ...options, urlMode: 'client' });
</script>

<template>
    <SkTabs :config="sidebar">
        <template v-for="group in groups" :key="group.item.key" #[group.item.key]>
            <slot v-if="group.item.key === 'auth'" name="auth" :section="activeTab" :select="selectSection" />
            <slot v-else-if="group.tabs.length === 1" :name="group.item.key" />
            <SettingsSubTabs
                v-else
                v-model="activeTab"
                :tabs="group.tabs"
                :title="$t(group.title)"
                :subtitle="$t(group.subtitle)"
            >
                <slot :name="activeTab" />
            </SettingsSubTabs>
        </template>
    </SkTabs>
</template>
