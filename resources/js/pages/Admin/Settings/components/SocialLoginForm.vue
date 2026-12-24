<script setup lang="ts">
    /**
     * Social login keys, one block per provider. Lives in a sub-tab of
     * SecurityTab, whose card footer drives it through the exposed members.
     */
    import { usePage } from '@inertiajs/vue3';
    import { Button, InputText } from 'primevue';
    import { useToast } from 'primevue/usetoast';
    import { computed, nextTick, ref, watch } from 'vue';
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import { withBasePath } from '@/composables/useBasePath';
    import { trans } from 'laravel-vue-i18n';

    interface SocialLoginProvider {
        key: string;
        label: string;
        enabled: boolean;
        client_id: string | null;
        client_secret_is_set: boolean;
        callback_url: string;
    }

    export interface SocialLoginSettings {
        /** Whether laravel/socialite is installed. */
        supported: boolean;
        providers: SocialLoginProvider[];
        microsoft_tenant: string | null;
    }

    interface Props {
        settings: SocialLoginSettings;
    }

    const props = defineProps<Props>();

    /** Vendor route (src/routes/social-login.php); a vendor page cannot rely on the app's generated routes. */
    const SOCIAL_LOGIN_URL = '/settings/social-login';

    const page = usePage();
    const toast = useToast();
    const formRef = ref<InstanceType<typeof SkForm>>();

    /** A switched-off provider hides its fields, unless the server refused one of them. */
    function isOpen(key: string, values: Record<string, unknown>): boolean {
        return (
            values[`${key}_enabled`] === true ||
            Object.keys(page.props.errors ?? {}).some((field) => field.startsWith(`${key}_`))
        );
    }

    function providerFields(provider: SocialLoginProvider) {
        const { key, label } = provider;
        const visible = (values: Record<string, unknown>) => isOpen(key, values);

        return [
            FB.toggleSwitch()
                .key(`${key}_enabled`)
                .trans(false)
                .label(label)
                .icon(`pi pi-${key}`)
                .description(trans('sk-setting.social_login.enabled_hint', { provider: label }))
                .colSpan(2),
            FB.slot().key(`${key}_callback`).visible(visible).colSpan(2),
            FB.inputText()
                .key(`${key}_client_id`)
                .trans(false)
                .label(`${label} ${trans('sk-api-clients.fields.client_id')}`)
                .visible(visible),
            FB.password()
                .key(`${key}_client_secret`)
                .trans(false)
                .label(`${label} ${trans('sk-api-clients.fields.client_secret')}`)
                .toggleMask()
                .placeholder(provider.client_secret_is_set ? '••••••••' : '')
                .visible(visible),
            ...(key === 'microsoft'
                ? [
                      FB.inputText()
                          .key('microsoft_tenant')
                          .label('sk-setting.social_login.microsoft_tenant_label')
                          .placeholder('common')
                          .hint('sk-setting.social_login.microsoft_tenant_hint')
                          .visible(visible)
                          .colSpan(2),
                  ]
                : []),
        ];
    }

    const formConfig = computed(() =>
        FB.form()
            .layout('vertical')
            .cols(2)
            .isCard(false)
            .hideActions()
            .initialData({
                microsoft_tenant: props.settings.microsoft_tenant ?? '',
                ...Object.fromEntries(
                    props.settings.providers.flatMap((provider) => [
                        [`${provider.key}_enabled`, provider.enabled],
                        [`${provider.key}_client_id`, provider.client_id ?? ''],
                        // Never prefilled: the backend keeps the stored secret
                        // when this field is submitted empty.
                        [`${provider.key}_client_secret`, ''],
                    ]),
                ),
            })
            .submit({
                url: withBasePath(SOCIAL_LOGIN_URL),
                method: 'put',
                preserveScroll: true,
            })
            .addFields(...props.settings.providers.flatMap(providerFields))
            .build(),
    );

    async function copyCallbackUrl(provider: SocialLoginProvider): Promise<void> {
        try {
            await navigator.clipboard.writeText(provider.callback_url);
            toast.add({
                severity: 'success',
                summary: trans('sk-setting.social_login.callback_url_copied'),
                group: 'bc',
                life: 2000,
            });
        } catch {
            // No clipboard without HTTPS: the address stays selectable in its field.
            toast.add({
                severity: 'warn',
                summary: trans('sk-file-manager.share.copy_failed_manual'),
                group: 'bc',
                life: 4000,
            });
        }
    }

    /**
     * A saved secret must not stay in the field: the next save would send it
     * again, over one that somebody else stored meanwhile. Rebuilding the form
     * from the fresh settings empties it, unless something was typed during the
     * request: that was not saved and must stay, so only the saved secrets go.
     */
    const formVersion = ref(0);
    const values = (): Record<string, unknown> => ({ ...formRef.value?.currentValues });
    let sent: Record<string, unknown> = {};
    watch(
        () => formRef.value?.processing,
        (processing) => {
            if (processing) sent = values();
        },
        { flush: 'sync' },
    );

    async function onSaved(): Promise<void> {
        // The new settings reach this component one tick after the event.
        await nextTick();
        const now = values();
        if (JSON.stringify(now) === JSON.stringify(sent)) {
            formVersion.value++;
            return;
        }
        for (const { key } of props.settings.providers) {
            const secret = `${key}_client_secret`;
            if (now[secret] === sent[secret]) formRef.value?.setValue(secret, '');
        }
    }

    defineExpose({
        isDirty: computed(() => formRef.value?.isDirty ?? false),
        processing: computed(() => formRef.value?.processing ?? false),
        submit: () => formRef.value?.submit(),
    });
</script>

<template>
    <div v-if="!settings.supported" class="text-sm text-surface-600 dark:text-surface-300">
        <p>{{ $t('sk-setting.social_login.unsupported') }}</p>
        <code
            class="mt-3 block w-fit max-w-full overflow-x-auto rounded-lg border border-surface-200 bg-surface-50 px-3 py-2 font-mono dark:border-surface-700 dark:bg-surface-800"
        >composer require laravel/socialite</code>
    </div>

    <SkForm v-else :key="formVersion" ref="formRef" :config="formConfig" @success="onSaved">
        <template v-for="provider in settings.providers" :key="provider.key" #[`${provider.key}_callback`]>
            <div class="sk-fb__field-vertical">
                <label :for="`${provider.key}_callback_url`" class="sk-fb__label">
                    {{ $t('sk-setting.social_login.callback_url_label', { provider: provider.label }) }}
                </label>
                <div class="flex gap-2">
                    <InputText
                        :id="`${provider.key}_callback_url`"
                        :model-value="provider.callback_url"
                        readonly
                        class="min-w-0 flex-1"
                        :aria-describedby="`${provider.key}_callback_url_hint`"
                        @focus="($event.target as HTMLInputElement).select()"
                    />
                    <Button
                        type="button"
                        icon="pi pi-copy"
                        severity="secondary"
                        outlined
                        :aria-label="$t('sk-setting.social_login.callback_url_copy', { provider: provider.label })"
                        @click="copyCallbackUrl(provider)"
                    />
                </div>
                <small :id="`${provider.key}_callback_url_hint`" class="sk-fb__hint">
                    {{ $t('sk-setting.social_login.callback_url_hint', { provider: provider.label }) }}
                </small>
            </div>
        </template>
    </SkForm>
</template>
