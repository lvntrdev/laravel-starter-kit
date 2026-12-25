<script setup lang="ts">
    import { computed, ref, watch } from 'vue';
    import { Button } from 'primevue';
    import ToggleSwitch from 'primevue/toggleswitch';
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import adminSettings from '@/routes/settings';
    import { useCan } from '@/composables/useCan';
    import { useConfirm } from '@/composables/useConfirm';
    import { trans } from 'laravel-vue-i18n';
    import SocialLoginForm, { type SocialLoginSettings } from './SocialLoginForm.vue';

    interface Props {
        authSettings: {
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
        turnstileSettings: {
            enabled: boolean;
            provider: 'turnstile' | 'recaptcha';
            site_key: string | null;
            secret_key: null;
            secret_key_is_set: boolean;
        };
        socialLoginSettings: SocialLoginSettings;
    }

    const props = defineProps<Props>();

    /* ── Horizontal sub-tab strip (Design Reference: brand-underlined tabs) ── */
    type SecuritySection = 'auth' | 'password' | 'turnstile' | 'social_login';

    const subTabs: Array<{ key: SecuritySection; label: string; icon: string }> = [
        { key: 'auth', label: 'sk-setting.security.subtabs.auth', icon: 'pi pi-shield' },
        { key: 'password', label: 'sk-setting.security.subtabs.password', icon: 'pi pi-lock' },
        { key: 'turnstile', label: 'sk-setting.security.subtabs.turnstile', icon: 'pi pi-cloud' },
        { key: 'social_login', label: 'sk-setting.security.subtabs.social_login', icon: 'pi pi-users' },
    ];

    const activeSec = ref<SecuritySection>('auth');

    /* ── Authentication + Password Policy (single `update.auth` endpoint) ──
     *
     * Both sub-tabs feed ONE SkForm posting every auth.* field to the same
     * endpoint. The two field groups are FB sections gated by `.visible()`;
     * because `authFormConfig` is a computed that reads `activeSec`, switching
     * sub-tabs re-evaluates section visibility without resetting the form's
     * internal state (the field set and initialData are unchanged, so SkForm
     * never re-derives defaults). The single footer submits everything at once.
     */
    const { confirmAction } = useConfirm();
    // Switching two-factor off erases it for every user; the server takes that
    // only from a system_admin.
    const { hasRole } = useCan();
    const twoFactorLocked = computed(() => props.authSettings.two_factor && !hasRole('system_admin'));
    const authFormRef = ref<InstanceType<typeof SkForm>>();

    const authFormConfig = computed(() =>
        FB.form()
            .layout('vertical')
            .cols(2)
            .isCard(false)
            .hideActions()
            .initialData(props.authSettings)
            .submit({
                url: adminSettings.update.auth.url(),
                method: 'put',
                preserveScroll: true,
            })
            .addFields(
                // ── Kimlik Doğrulama ──────────────────────────────────────────
                FB.section()
                    .isCard(false)
                    .cols(1)
                    .visible(() => activeSec.value === 'auth')
                    .addFields(
                        FB.toggleSwitch()
                            .key('registration')
                            .label('sk-setting.auth.registration_label')
                            .icon('pi pi-user-plus')
                            .description('sk-setting.auth.registration_hint'),
                        FB.toggleSwitch()
                            .key('password_reset')
                            .label('sk-setting.auth.password_reset_label')
                            .icon('pi pi-refresh')
                            .description('sk-setting.auth.password_reset_hint'),
                        FB.toggleSwitch()
                            .key('email_verification')
                            .label('sk-setting.auth.email_verification_label')
                            .icon('pi pi-envelope')
                            .description('sk-setting.auth.email_verification_hint'),
                        FB.toggleSwitch()
                            .key('two_factor')
                            .label('sk-setting.auth.two_factor_label')
                            .icon('pi pi-key')
                            .description(
                                twoFactorLocked.value ? 'sk-setting.auth.two_factor_locked_hint' : 'sk-setting.auth.two_factor_hint',
                            )
                            .disabled(() => twoFactorLocked.value),
                        // Without the contract on the user model the switch would do nothing.
                        ...(props.authSettings.passkeys_supported
                            ? [
                                  FB.toggleSwitch()
                                      .key('passkeys')
                                      .label('sk-setting.auth.passkeys_label')
                                      .icon('pi pi-lock-open')
                                      .description('sk-setting.auth.passkeys_hint'),
                              ]
                            : []),
                        FB.toggleSwitch()
                            .key('login_throttle')
                            .label('sk-setting.auth.login_throttle_label')
                            .icon('pi pi-shield')
                            .description('sk-setting.auth.login_throttle_hint'),
                    ),
                // ── Parola Politikası ─────────────────────────────────────────
                FB.section()
                    .isCard(false)
                    .cols(2)
                    .visible(() => activeSec.value === 'password')
                    .addFields(
                        FB.inputNumber()
                            .key('password_min_length')
                            .label('sk-setting.auth.password_min_length_label')
                            .icon('pi pi-hashtag')
                            .min(6)
                            .max(128)
                            .step(1)
                            .hint(trans('sk-setting.auth.password_min_length_hint')),
                        FB.inputNumber()
                            .key('password_expiry_days')
                            .label('sk-setting.auth.password_expiry_days_label')
                            .icon('pi pi-calendar-clock')
                            .min(0)
                            .max(3650)
                            .step(1)
                            .hint(trans('sk-setting.auth.password_expiry_days_hint')),
                        FB.toggleSwitch()
                            .key('password_require_mixed_case')
                            .label('sk-setting.auth.password_require_mixed_case_label')
                            .icon('Aa')
                            .description('sk-setting.auth.password_require_mixed_case_hint')
                            .colSpan(2),
                        FB.toggleSwitch()
                            .key('password_require_numbers')
                            .label('sk-setting.auth.password_require_numbers_label')
                            .icon('123')
                            .description('sk-setting.auth.password_require_numbers_hint')
                            .colSpan(2),
                        FB.toggleSwitch()
                            .key('password_require_symbols')
                            .label('sk-setting.auth.password_require_symbols_label')
                            .icon('!@#')
                            .description('sk-setting.auth.password_require_symbols_hint')
                            .colSpan(2),
                    ),
            )
            .build(),
    );

    /**
     * Watch two_factor toggle — if user turns it OFF while it was ON,
     * show a warning that all users' 2FA will be revoked.
     */
    watch(
        () => authFormRef.value?.currentValues?.two_factor,
        (newVal, oldVal) => {
            if (oldVal === true && newVal === false) {
                confirmAction({
                    message: trans('sk-setting.auth.two_factor_disable_warning'),
                    header: trans('sk-setting.auth.two_factor_disable_title'),
                    icon: 'pi pi-exclamation-triangle',
                    acceptLabel: trans('sk-button.confirm'),
                    acceptClass: 'p-button-danger',
                    onAccept: () => {
                        // User confirmed — value stays false, they can submit normally
                    },
                    onReject: () => {
                        authFormRef.value?.setValue('two_factor', true);
                    },
                });
            }
        },
    );

    /* ── Bot protection section (Cloudflare Turnstile / Google reCAPTCHA v2) ── */
    type CaptchaProvider = 'turnstile' | 'recaptcha';

    const turnstileFormRef = ref<InstanceType<typeof SkForm>>();
    const savedProvider = computed<CaptchaProvider>(() => props.turnstileSettings.provider ?? 'turnstile');
    const selectedProvider = computed<CaptchaProvider>(
        () => (turnstileFormRef.value?.currentValues?.provider as CaptchaProvider | undefined) ?? savedProvider.value,
    );
    // Switching provider invalidates both stored keys: the server requires a new
    // secret and a site key different from the stored one.
    const providerChanged = computed(() => selectedProvider.value !== savedProvider.value);
    const secretKeyPlaceholder = computed(() =>
        props.turnstileSettings.secret_key_is_set && !providerChanged.value ? '••••••••' : '',
    );

    // Side effect (field value), not derivation: clear the stored site key while a
    // different provider is selected, restore it when the saved one is picked again.
    watch(selectedProvider, (next, prev) => {
        if (prev === undefined || next === prev) {
            return;
        }
        turnstileFormRef.value?.setValue(
            'site_key',
            next === savedProvider.value ? (props.turnstileSettings.site_key ?? '') : '',
        );
        // A secret typed for one provider must never be saved under another.
        turnstileFormRef.value?.setValue('secret_key', '');
    });

    // The CSP only admits Google's origins while reCAPTCHA is the active provider,
    // and Inertia responses never replace the document's policy. Turning
    // reCAPTCHA on therefore needs a full document load, or the widget stays
    // blocked (login after an Inertia logout included) until a hard refresh.
    watch(
        () => props.turnstileSettings.enabled && props.turnstileSettings.provider === 'recaptcha',
        (active, wasActive) => {
            if (active && !wasActive) {
                window.location.reload();
            }
        },
    );

    // Header toggle ↔ form's hidden `enabled` field (keeps isDirty + submission intact).
    const turnstileEnabled = computed<boolean>({
        get: () =>
            turnstileFormRef.value
                ? turnstileFormRef.value.currentValues?.enabled === true
                : props.turnstileSettings.enabled,
        set: (v: boolean) => turnstileFormRef.value?.setValue('enabled', v),
    });

    const turnstileFormConfig = computed(() =>
        FB.form()
            .layout('vertical')
            .cols(2)
            .isCard(false)
            .hideActions()
            .initialData({
                enabled: props.turnstileSettings.enabled,
                provider: savedProvider.value,
                site_key: props.turnstileSettings.site_key ?? '',
                // Never prefill stored secret — backend preserves it when
                // this field is submitted empty.
                secret_key: '',
            })
            .submit({
                url: adminSettings.update.turnstile.url(),
                method: 'put',
                preserveScroll: true,
            })
            .addFields(
                // `enabled` participates in the submission but renders no UI here —
                // the framed header toggle (template) owns its presentation and
                // drives this value via `turnstileEnabled`.
                FB.toggleSwitch().key('enabled').hidden(),
                FB.select()
                    .key('provider')
                    .label('sk-setting.turnstile.provider_label')
                    .options([
                        { label: trans('sk-setting.turnstile.provider_turnstile'), value: 'turnstile' },
                        { label: trans('sk-setting.turnstile.provider_recaptcha'), value: 'recaptcha' },
                    ])
                    .hint(providerChanged.value ? trans('sk-setting.turnstile.provider_changed_hint') : undefined)
                    .colSpan(2),
                FB.inputText().key('site_key').label('sk-setting.turnstile.site_key_label'),
                FB.password()
                    .key('secret_key')
                    .label('sk-setting.turnstile.secret_key_label')
                    .toggleMask()
                    .placeholder(secretKeyPlaceholder.value),
            )
            .build(),
    );

    /* ── Card-integrated footer ──
     * One footer drives whichever form the active sub-tab shows: auth + password
     * share `authFormRef` (single `update.auth` endpoint); Turnstile and social
     * login are their own forms/endpoints. The footer reads the active form's
     * reactive `isDirty` / `processing` mirrors and calls the exposed `submit()`.
     */
    const socialLoginFormRef = ref<InstanceType<typeof SocialLoginForm>>();

    const activeForm = computed(() => {
        if (activeSec.value === 'turnstile') return turnstileFormRef.value;
        if (activeSec.value === 'social_login') return socialLoginFormRef.value;

        return authFormRef.value;
    });
</script>

<template>
    <!-- Card's own title system carries the heading; tab strip + forms live in the body -->
    <SkCard :title="$t('sk-setting.security.title')" :subtitle="$t('sk-setting.security.subtitle')">
        <!-- Horizontal sub-tab strip at the top of the body (flush, own baseline);
             it scrolls sideways where the tabs do not fit. -->
        <nav class="-mx-6 -mt-6 mb-6 flex overflow-x-auto border-b border-surface-200 dark:border-surface-700" role="tablist">
            <button
                v-for="(tab, i) in subTabs"
                :key="tab.key"
                type="button"
                role="tab"
                :aria-selected="activeSec === tab.key"
                class="inline-flex h-14 shrink-0 items-center gap-2 border-b-[3px] text-sm font-semibold whitespace-nowrap transition-colors focus-visible:-outline-offset-2"
                :class="[
                    i === 0 ? 'pl-6 pr-5' : 'px-5',
                    activeSec === tab.key
                        ? 'border-primary-500 text-primary-600 dark:text-primary-400'
                        : 'border-transparent text-surface-500 hover:text-surface-700 dark:text-surface-400 dark:hover:text-surface-200',
                ]"
                @click="activeSec = tab.key"
            >
                <i
                    :class="[tab.icon, activeSec === tab.key ? 'text-primary-500 dark:text-primary-400' : 'text-surface-400']"
                    class="text-base"
                />
                {{ $t(tab.label) }}
            </button>
        </nav>

        <!-- Body: auth + password share one form (single endpoint); the others have their own -->
        <SkForm v-show="activeSec === 'auth' || activeSec === 'password'" ref="authFormRef" :config="authFormConfig" />

        <!-- Bot protection: the toggle row keeps its own secrow frame (same as
             the Authentication tab rows); the provider/key form flows below it
             unframed, so no box sits inside the card's box. The form appears
             only when bot protection is enabled. -->
        <div v-show="activeSec === 'turnstile'">
            <label class="sk-fb__secrow" for="turnstile-enabled">
                <span class="sk-fb__secrow-icon"><i class="pi pi-cloud" /></span>
                <span class="sk-fb__secrow-body">
                    <span class="sk-fb__secrow-title">{{ $t('sk-setting.turnstile.title') }}</span>
                    <span class="sk-fb__secrow-desc">{{ $t('sk-setting.turnstile.enabled_hint') }}</span>
                </span>
                <span class="sk-fb__secrow-control">
                    <ToggleSwitch input-id="turnstile-enabled" v-model="turnstileEnabled" />
                </span>
            </label>
            <div v-show="turnstileEnabled" class="mt-6">
                <SkForm ref="turnstileFormRef" :config="turnstileFormConfig" />
            </div>
        </div>

        <div v-show="activeSec === 'social_login'">
            <SocialLoginForm ref="socialLoginFormRef" :settings="props.socialLoginSettings" />
        </div>

        <!-- Edge-to-edge card footer drives the active form -->
        <template #footer>
            <!-- Match the other settings tabs: amber unsaved hint + warning icon.
                 The v-else span keeps `mr-auto` so the button stays right-aligned. -->
            <small
                v-if="activeForm?.isDirty"
                class="mr-auto flex items-center gap-1.5 text-amber-700 dark:text-amber-400"
            >
                <i class="pi pi-exclamation-circle text-xs" />
                {{ $t('sk-common.unsaved') }}
            </small>
            <span v-else class="mr-auto" />
            <Button
                :label="$t('sk-button.update')"
                icon="pi pi-save"
                severity="primary"
                :loading="activeForm?.processing"
                :disabled="!activeForm?.isDirty"
                @click="activeForm?.submit()"
            />
        </template>
    </SkCard>
</template>
