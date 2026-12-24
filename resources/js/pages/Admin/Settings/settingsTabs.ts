// resources/js/pages/Admin/Settings/settingsTabs.ts
import { TB } from '@lvntr/components/TabBuilder/core';

/**
 * The Settings page tab list, shared by the page (`Index.vue`) and the admin
 * command palette (Cmd/Ctrl+K), which deep-links into each tab the user may see.
 *
 * Static on purpose: no page props, no `.vue` imports — the admin layout pulls
 * this module into every admin page's bundle. Gate a tab with `.permission()` /
 * `.role()` here and both the page and the palette honour it.
 */
export const settingsTabConfig = TB.tabs()
    .vertical()
    .addTabs(
        TB.item()
            .key('general')
            .label('sk-setting.tabs.general')
            .description('sk-setting.tab_descriptions.general')
            .icon('pi pi-cog')
            .iconColor('blue'),
        TB.item()
            .key('appearance')
            .label('sk-setting.tabs.appearance')
            .description('sk-setting.tab_descriptions.appearance')
            .icon('pi pi-palette')
            .iconColor('purple')
            .permission('settings.update'),
        TB.item()
            .key('system_banner')
            .label('sk-setting.tabs.system_banner')
            .description('sk-setting.tab_descriptions.system_banner')
            .icon('pi pi-megaphone')
            .iconColor('rose')
            .permission('settings.update'),
        TB.item()
            .key('auth')
            .label('sk-setting.tabs.auth')
            .description('sk-setting.tab_descriptions.auth')
            .icon('pi pi-id-card')
            .iconColor('amber'),
        TB.item()
            .key('mail')
            .label('sk-setting.tabs.mail')
            .description('sk-setting.tab_descriptions.mail')
            .icon('pi pi-envelope')
            .iconColor('emerald'),
        TB.item()
            .key('storage')
            .label('sk-setting.tabs.storage')
            .description('sk-setting.tab_descriptions.storage')
            .icon('pi pi-database')
            .iconColor('purple'),
        TB.item()
            .key('file_manager')
            .label('sk-setting.tabs.file_manager')
            .description('sk-setting.tab_descriptions.file_manager')
            .icon('pi pi-folder')
            .iconColor('teal'),
        TB.item()
            .key('content_languages')
            .label('sk-setting.tabs.content_languages')
            .description('sk-setting.tab_descriptions.content_languages')
            .icon('pi pi-language')
            .iconColor('green'),
        TB.item()
            .key('definitions')
            .label('sk-setting.tabs.definitions')
            .description('sk-setting.tab_descriptions.definitions')
            .icon('pi pi-list')
            .iconColor('indigo'),
        TB.item()
            .key('api_clients')
            .label('sk-setting.tabs.api_clients')
            .description('sk-setting.tab_descriptions.api_clients')
            .icon('pi pi-id-card')
            .iconColor('cyan')
            .role('system_admin'),
        TB.item()
            .key('api_tokens')
            .label('sk-setting.tabs.api_tokens')
            .description('sk-setting.tab_descriptions.api_tokens')
            .icon('pi pi-key')
            .iconColor('orange')
            .role('system_admin'),
        TB.item()
            .key('webhooks')
            .label('sk-webhooks.title')
            .description('sk-webhooks.tab_description')
            .icon('pi pi-send')
            .iconColor('blue')
            .role('system_admin'),
        TB.item()
            .key('maintenance')
            .label('sk-maintenance.title')
            .description('sk-maintenance.tab_description')
            .icon('pi pi-wrench')
            .iconColor('amber')
            .role('system_admin'),
        TB.item()
            .key('backups')
            .label('sk-backups.title')
            .description('sk-backups.tab_description')
            .icon('pi pi-box')
            .iconColor('teal')
            .role('system_admin'),
        TB.item()
            .key('failed_jobs')
            .label('sk-failed-jobs.title')
            .description('sk-failed-jobs.tab_description')
            .icon('pi pi-exclamation-circle')
            .iconColor('amber')
            .role('system_admin'),
        TB.item()
            .key('system_health')
            .label('sk-setting.tabs.system_health')
            .description('sk-setting.tab_descriptions.system_health')
            .icon('pi pi-heart-fill')
            .iconColor('rose')
            .role('system_admin'),
    )
    .build();
