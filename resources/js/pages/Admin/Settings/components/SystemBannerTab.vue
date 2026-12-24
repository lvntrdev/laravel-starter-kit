<script setup lang="ts">
    import { withBasePath } from '@/composables/useBasePath';
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import { trans } from 'laravel-vue-i18n';
    import { computed } from 'vue';

    export interface SystemBannerSettings {
        enabled: boolean;
        message: string | null;
        severity: string;
        dismissible: boolean;
        /** ISO-8601, UTC. */
        starts_at: string | null;
        ends_at: string | null;
    }

    interface Props {
        /** Absent when the app keeps its own, older copy of the settings query. */
        settings?: SystemBannerSettings;
    }

    const props = defineProps<Props>();

    /** Vendor route (src/routes/system-banner.php); a vendor page cannot rely on the app's generated routes. */
    const SYSTEM_BANNER_URL = '/settings/system-banner';

    // A half-typed date-time is dropped when the field loses focus. An announcement
    // without its start would go out at once, so these two are picked, not typed.
    const PICKER_PROPS = { showClear: true, manualInput: false };

    const severityOptions = computed(() =>
        ['info', 'warn', 'danger'].map((value) => ({
            label: trans(`sk-setting.system_banner.severity_${value}`),
            value,
        })),
    );

    const formConfig = computed(() =>
        FB.form()
            .layout('vertical')
            .cols(2)
            .cardTitle('sk-setting.system_banner.title')
            .cardSubtitle('sk-setting.system_banner.subtitle')
            .initialData({
                enabled: props.settings?.enabled ?? false,
                message: props.settings?.message ?? '',
                severity: props.settings?.severity ?? 'info',
                dismissible: props.settings?.dismissible ?? true,
                starts_at: props.settings?.starts_at ?? null,
                ends_at: props.settings?.ends_at ?? null,
            })
            .submit({
                url: withBasePath(SYSTEM_BANNER_URL),
                method: 'put',
                preserveScroll: true,
            })
            .addFields(
                FB.toggleSwitch()
                    .key('enabled')
                    .label('sk-setting.system_banner.enabled')
                    .description(trans('sk-setting.system_banner.enabled_hint'))
                    .icon('pi pi-megaphone')
                    .colSpan(2),
                FB.textarea()
                    .key('message')
                    .label('sk-setting.system_banner.message')
                    .hint('sk-setting.system_banner.message_hint')
                    .rows(3)
                    .props({ maxlength: 500 })
                    .colSpan(2),
                FB.selectButton()
                    .key('severity')
                    .label('sk-setting.system_banner.severity')
                    .options(severityOptions.value)
                    .props({ allowEmpty: false })
                    .colSpan(2),
                FB.datePicker()
                    .key('starts_at')
                    .label('sk-setting.system_banner.starts_at')
                    .hint('sk-setting.system_banner.starts_at_hint')
                    .optional()
                    .showTime()
                    .props(PICKER_PROPS),
                FB.datePicker()
                    .key('ends_at')
                    .label('sk-setting.system_banner.ends_at')
                    .hint('sk-setting.system_banner.ends_at_hint')
                    .optional()
                    .showTime()
                    .props(PICKER_PROPS),
                FB.toggleSwitch()
                    .key('dismissible')
                    .label('sk-setting.system_banner.dismissible')
                    .description(trans('sk-setting.system_banner.dismissible_hint'))
                    .icon('pi pi-times-circle')
                    .colSpan(2),
            )
            .build(),
    );
</script>

<template>
    <SkForm :config="formConfig" />
</template>
