<script setup lang="ts">
    import AdminLayout from '@/layouts/AdminLayout.vue';
    import ApiClientsManageTab from './components/ApiClientsManageTab.vue';
    import ApiTokensManageTab from './components/ApiTokensManageTab.vue';
    import AppearanceTab from './components/AppearanceTab.vue';
    import BackupsTab from './components/BackupsTab.vue';
    import ContentLanguagesTab from './components/ContentLanguagesTab.vue';
    import DefinitionsTab from './components/DefinitionsTab.vue';
    import FailedJobsTab from './components/FailedJobsTab.vue';
    import FileManagerTab from './components/FileManagerTab.vue';
    import GeneralTab from './components/GeneralTab.vue';
    import MailTab from './components/MailTab.vue';
    import MaintenanceTab from './components/MaintenanceTab.vue';
    import SecurityTab from './components/SecurityTab.vue';
    import StorageTab from './components/StorageTab.vue';
    import SystemBannerTab from './components/SystemBannerTab.vue';
    import SystemHealthTab from './components/SystemHealthTab.vue';
    import WebhooksTab from './components/WebhooksTab.vue';
    import type { SocialLoginSettings } from './components/SocialLoginForm.vue';
    import type { SystemBannerSettings } from './components/SystemBannerTab.vue';
    import SettingsNavigation from './components/SettingsNavigation.vue';

    interface ScopeOption {
        id: string;
        description: string;
    }

    interface DoctorReport {
        version: number;
        generated_at: string;
        summary: { ok: number; warn: number; fail: number; total: number };
        checks: Array<{ name: string; status: 'ok' | 'warn' | 'fail'; message: string; hint: string }>;
    }

    interface Props {
        settings: {
            general: {
                app_name: string;
                tagline: string | null;
                admin_email: string;
                support_email: string | null;
                timezone: string;
                languages: string[];
                default_language: string;
                currency: string;
                date_format: string;
                logo_url: string | null;
                welcome_message: string | null;
            };
            appearance: {
                theme: string;
                available_themes: string[];
                accent_color: string;
                dark_mode_default: boolean;
                sidebar_style: string;
                logo_light_url: string | null;
                logo_dark_url: string | null;
                favicon_url: string | null;
            };
            auth: {
                registration: boolean;
                email_verification: boolean;
                two_factor: boolean;
                password_reset: boolean;
                login_throttle: boolean;
                password_min_length: number;
                password_expiry_days: number;
                password_require_mixed_case: boolean;
                password_require_numbers: boolean;
                password_require_symbols: boolean;
                passkeys: boolean;
                passkeys_supported: boolean;
            };
            mail: {
                mailer: string;
                host: string | null;
                port: number | null;
                username: string | null;
                password: null;
                password_is_set: boolean;
                encryption: string | null;
                from_address: string;
                from_name: string;
                reply_to: string | null;
                send_limit: number;
            };
            storage: {
                media_disk: string;
                spaces_key: string | null;
                spaces_secret: null;
                spaces_secret_is_set: boolean;
                spaces_region: string | null;
                spaces_bucket: string | null;
                spaces_endpoint: string | null;
                spaces_url: string | null;
                aws_key: string | null;
                aws_secret: null;
                aws_secret_is_set: boolean;
                aws_region: string | null;
                aws_bucket: string | null;
                aws_url: string | null;
                aws_endpoint: string | null;
                hetzner_key: string | null;
                hetzner_secret: null;
                hetzner_secret_is_set: boolean;
                hetzner_region: string | null;
                hetzner_bucket: string | null;
                hetzner_endpoint: string | null;
                hetzner_url: string | null;
                r2_key: string | null;
                r2_secret: null;
                r2_secret_is_set: boolean;
                r2_bucket: string | null;
                r2_endpoint: string | null;
                r2_url: string | null;
            };
            file_manager: {
                max_size_mb: number;
                storage_quota_gb: number;
                accepted_mimes: string[];
                allow_video: boolean;
                allow_audio: boolean;
                enable_trash: boolean;
                trash_retention_days: number;
            };
            turnstile: {
                enabled: boolean;
                provider: 'turnstile' | 'recaptcha';
                site_key: string | null;
                secret_key: null;
                secret_key_is_set: boolean;
            };
            social_login: SocialLoginSettings;
            system_banner?: SystemBannerSettings;
        };
        timezones: string[];
        availableLanguages: Record<string, string>;
        availableScopes: ScopeOption[];
        healthReport: DoctorReport | null;
    }

    const props = defineProps<Props>();
</script>

<template>
    <AdminLayout :title="$t('sk-setting.title')" :subtitle="$t('sk-setting.subtitle')">
        <SettingsNavigation>
            <template #general>
                <GeneralTab
                    :settings="props.settings.general"
                    :timezones="props.timezones"
                    :available-languages="props.availableLanguages"
                />
            </template>

            <template #appearance>
                <AppearanceTab :settings="props.settings.appearance" />
            </template>

            <template #system_banner>
                <SystemBannerTab :settings="props.settings.system_banner" />
            </template>

            <template #auth="{ section, select }">
                <SecurityTab
                    :model-value="section"
                    @update:model-value="select"
                    :auth-settings="props.settings.auth"
                    :turnstile-settings="props.settings.turnstile"
                    :social-login-settings="props.settings.social_login"
                />
            </template>

            <template #mail>
                <MailTab :settings="props.settings.mail" />
            </template>

            <template #storage>
                <StorageTab :settings="props.settings.storage" />
            </template>

            <template #file_manager>
                <FileManagerTab :settings="props.settings.file_manager" />
            </template>

            <template #content_languages>
                <ContentLanguagesTab />
            </template>

            <template #definitions>
                <DefinitionsTab />
            </template>

            <template #api_clients>
                <ApiClientsManageTab />
            </template>

            <template #api_tokens>
                <ApiTokensManageTab :available-scopes="props.availableScopes" />
            </template>

            <template #webhooks>
                <WebhooksTab />
            </template>

            <template #maintenance>
                <MaintenanceTab />
            </template>

            <template #backups>
                <BackupsTab />
            </template>

            <template #failed_jobs>
                <FailedJobsTab />
            </template>

            <template #system_health>
                <SystemHealthTab :report="props.healthReport" />
            </template>
        </SettingsNavigation>
    </AdminLayout>
</template>
