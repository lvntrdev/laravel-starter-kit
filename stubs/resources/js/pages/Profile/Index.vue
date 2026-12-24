<script setup lang="ts">
    import { TB } from '@lvntr/components/TabBuilder/core';
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import { usePage } from '@inertiajs/vue3';
    import { computed } from 'vue';
    import SkNotificationPreferences from '@lvntr/components/ui/SkNotificationPreferences.vue';
    import SkSocialAccounts from '@lvntr/components/ui/SkSocialAccounts.vue';
    import type { SocialLoginProp } from '@lvntr/components/ui/SkSocialLogin.vue';
    import PasskeysSection, { type PasskeyItem } from './components/PasskeysSection.vue';
    import PasswordTab from './components/PasswordTab.vue';
    import ProfileInfoTab from './components/ProfileInfoTab.vue';
    import SessionsTab from './components/SessionsTab.vue';
    import TwoFactorTab from './components/TwoFactorTab.vue';

    interface Props {
        twoFactorEnabled: boolean;
        twoFactorConfirmed: boolean;
        twoFactorConfirmedAt?: string | null;
        /** Null when passkeys are off, absent with an older ProfileController. */
        passkeys?: PasskeyItem[] | null;
    }

    const props = defineProps<Props>();

    const page = usePage<{
        features: { two_factor: boolean; passkeys?: boolean };
        hasNotificationPreferences?: boolean;
        socialLogin?: SocialLoginProp;
    }>();

    const showTwoFactor = computed(() => page.props.features.two_factor);
    const showPasskeys = computed(() => page.props.features.passkeys === true && Array.isArray(props.passkeys));
    // The tab is named after what it holds.
    const onlyPasskeys = showPasskeys.value && !showTwoFactor.value;

    const securityLabel = onlyPasskeys
        ? 'sk-profile.tabs.passkeys'
        : showPasskeys.value
          ? 'sk-profile.tabs.security_passkeys'
          : 'sk-profile.tabs.security';

    const securityDescription = onlyPasskeys
        ? 'sk-profile.tab_descriptions.passkeys'
        : showPasskeys.value
          ? 'sk-profile.tab_descriptions.security_passkeys'
          : 'sk-profile.tab_descriptions.security';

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
                .label(securityLabel)
                .description(securityDescription)
                .icon('pi pi-shield')
                .iconColor('emerald')
                .visible(showTwoFactor.value || showPasskeys.value),
            TB.item()
                .key('linked_accounts')
                .label('sk-profile.tabs.linked_accounts')
                .description('sk-profile.tab_descriptions.linked_accounts')
                .icon('pi pi-link')
                .iconColor('teal')
                .visible(page.props.socialLogin?.can_manage === true),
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
        <div class="space-y-6">
          <TwoFactorTab
            v-if="showTwoFactor"
            :two-factor-enabled="props.twoFactorEnabled"
            :two-factor-confirmed="props.twoFactorConfirmed"
            :two-factor-confirmed-at="props.twoFactorConfirmedAt"
          />
          <PasskeysSection
            v-if="showPasskeys"
            :passkeys="props.passkeys ?? []"
          />
        </div>
      </template>

      <template #linked_accounts>
        <SkSocialAccounts />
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
