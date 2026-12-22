<script setup lang="ts">
    import { TB } from '@lvntr/components/TabBuilder/core';
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import { usePage } from '@inertiajs/vue3';
    import SkNotificationPreferences from '@lvntr/components/ui/SkNotificationPreferences.vue';
    import PasswordTab from './components/PasswordTab.vue';
    import ProfileInfoTab from './components/ProfileInfoTab.vue';
    import SessionsTab from './components/SessionsTab.vue';
    import TwoFactorTab from './components/TwoFactorTab.vue';

    interface Props {
        twoFactorEnabled: boolean;
        twoFactorConfirmed: boolean;
        twoFactorConfirmedAt?: string | null;
    }

    const props = defineProps<Props>();

    const page = usePage<{ features: { two_factor: boolean }; hasNotificationPreferences?: boolean }>();

    const tabConfig = TB.tabs()
        .vertical()
        .addTabs(
            TB.item()
                .key('general')
                .label('sk-profile.tabs.general')
                .description('sk-profile.tab_descriptions.general')
                .icon('pi pi-user')
                .iconColor('blue'),
            TB.item()
                .key('password')
                .label('sk-profile.tabs.password')
                .description('sk-profile.tab_descriptions.password')
                .icon('pi pi-lock')
                .iconColor('amber'),
            TB.item()
                .key('security')
                .label('sk-profile.tabs.security')
                .description('sk-profile.tab_descriptions.security')
                .icon('pi pi-shield')
                .iconColor('emerald')
                .visible(page.props.features.two_factor),
            TB.item()
                .key('sessions')
                .label('sk-profile.tabs.sessions')
                .description('sk-profile.tab_descriptions.sessions')
                .icon('pi pi-desktop')
                .iconColor('purple'),
            // Hidden until the app registers a type with the NotificationTypes facade.
            TB.item()
                .key('notifications')
                .label('sk-profile.tabs.notifications')
                .description('sk-profile.tab_descriptions.notifications')
                .icon('pi pi-bell')
                .iconColor('cyan')
                .visible(page.props.hasNotificationPreferences === true),
        )
        .build();
</script>

<template>
  <AdminLayout
    :title="$t('sk-profile.title')"
    :subtitle="$t('sk-profile.subtitle')"
  >
    <SkTabs :config="tabConfig">
      <template #general>
        <ProfileInfoTab />
      </template>

      <template #password>
        <PasswordTab />
      </template>

      <template #security>
        <TwoFactorTab
          :two-factor-enabled="props.twoFactorEnabled"
          :two-factor-confirmed="props.twoFactorConfirmed"
          :two-factor-confirmed-at="props.twoFactorConfirmedAt"
        />
      </template>

      <template #sessions>
        <SessionsTab />
      </template>

      <template #notifications>
        <SkNotificationPreferences />
      </template>
    </SkTabs>
  </AdminLayout>
</template>
