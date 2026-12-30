<script setup lang="ts">
    import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
    import { Button, SelectButton, Tag } from 'primevue';
    import { router, useForm } from '@inertiajs/vue3';
    import { trans } from 'laravel-vue-i18n';
    import { useToast } from 'primevue/usetoast';
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import SkPasswordConfirm from '@lvntr/components/ui/SkPasswordConfirm.vue';
    import { protectedRequestMessage } from '@lvntr/components/ui/passwordConfirm';
    import adminSettings from '@/routes/settings';
    import { useCan } from '@/composables/useCan';
    import StorageMigrationCard from './StorageMigrationCard.vue';

    interface Props {
        settings: {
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
    }

    const props = defineProps<Props>();

    type SkFormInstance = InstanceType<typeof SkForm>;
    type ProviderDisk = 'do' | 'hetzner' | 'r2' | 's3';
    type StorageMode = 'local' | 'cloud';

    // Kit disk → settings field prefix: the disk names and the stored keys
    // diverge for two providers (`do` → spaces_*, `s3` → aws_*).
    const providers: Array<{ disk: ProviderDisk; prefix: string; label: string; title: string; subtitle: string }> = [
        { disk: 'do', prefix: 'spaces', label: 'sk-setting.storage.spaces', title: 'sk-setting.storage.spaces_title', subtitle: 'sk-setting.storage.spaces_subtitle' },
        { disk: 'hetzner', prefix: 'hetzner', label: 'sk-setting.storage.hetzner', title: 'sk-setting.storage.hetzner_title', subtitle: 'sk-setting.storage.hetzner_subtitle' },
        { disk: 'r2', prefix: 'r2', label: 'sk-setting.storage.r2', title: 'sk-setting.storage.r2_title', subtitle: 'sk-setting.storage.r2_subtitle' },
        { disk: 's3', prefix: 'aws', label: 'sk-setting.storage.s3', title: 'sk-setting.storage.s3_title', subtitle: 'sk-setting.storage.s3_subtitle' },
    ];

    /* ── Active disk (where new uploads go) ── */
    const activeDisk = computed(() => props.settings.media_disk ?? 'local');

    // UI state only: flipping the mode or the provider tab changes nothing
    // server-side. Saving a tab stores credentials; the active disk moves only
    // through activate().
    const mode = ref<StorageMode>(activeDisk.value === 'local' ? 'local' : 'cloud');
    const activeProvider = ref<ProviderDisk>(
        providers.find((provider) => provider.disk === activeDisk.value)?.disk ?? providers[0].disk,
    );

    const modeOptions = computed(() => [
        { label: trans('sk-setting.storage.mode_local'), value: 'local', icon: 'pi pi-server' },
        { label: trans('sk-setting.storage.mode_cloud'), value: 'cloud', icon: 'pi pi-cloud' },
    ]);

    // Mirrors StorageDisks::requiredFields(), keyed by settings prefix. The secret
    // never reaches the client; the server only says whether one is set.
    const requiredFields: Record<string, string[]> = {
        spaces: ['bucket', 'key', 'region', 'endpoint'],
        hetzner: ['bucket', 'key', 'region', 'endpoint'],
        r2: ['bucket', 'key', 'endpoint'],
        aws: ['bucket', 'key', 'region'],
    };

    // Mirrors StorageDisks::isConfigured() for S3-style disks against the SAVED
    // values (the props) — unsaved input does not make a provider usable.
    function isConfigured(prefix: string): boolean {
        const values = props.settings as unknown as Record<string, unknown>;
        const filled = (key: string) => String(values[`${prefix}_${key}`] ?? '').trim() !== '';

        return values[`${prefix}_secret_is_set`] === true && requiredFields[prefix].every(filled);
    }

    // The migration endpoints sit behind settings.update (they expose the
    // storage layout), so read-only admins never see the card.
    const { can, hasRole } = useCan();

    // A started migration flips `media_disk` to the target server-side;
    // re-read the settings so the tab does not hold the old disk.
    function onMigrationStarted(): void {
        router.reload({ only: ['settings'] });
    }

    // Saving credentials can turn a disk "configured" and activation moves the
    // current disk; the card only polls during a run, so re-read its status.
    const migrationCardRef = ref<InstanceType<typeof StorageMigrationCard>>();

    function onSettingsSaved(): void {
        void migrationCardRef.value?.load();
    }

    /* ── Activation: PUT only `media_disk` to the same endpoint ── */
    const activation = useForm<{ media_disk: string }>({ media_disk: '' });

    function activate(disk: string): void {
        activation.media_disk = disk;
        activation.put(adminSettings.update.storage.url(), {
            preserveScroll: true,
            onSuccess: onSettingsSaved,
        });
    }

    function activationError(disk: string): string | undefined {
        return activation.media_disk === disk ? activation.errors.media_disk : undefined;
    }

    /* ── Provider credential forms — one SkForm per provider ──
     * Each form holds only its provider's fields, so a tab's save submits only
     * those keys and the server leaves every other stored key as it is.
     */
    const formRefs = ref<Partial<Record<ProviderDisk, SkFormInstance>>>({});

    function setFormRef(disk: ProviderDisk, el: unknown): void {
        formRefs.value[disk] = (el ?? undefined) as SkFormInstance | undefined;
    }

    const activeForm = computed(() => formRefs.value[activeProvider.value]);

    // The server takes provider fields only from a system_admin with a recently
    // confirmed password; the active disk stays open to settings.update.
    const canEditProviders = computed(() => hasRole('system_admin'));
    const passwordConfirm = ref<InstanceType<typeof SkPasswordConfirm>>();
    const toast = useToast();

    async function saveProvider(): Promise<void> {
        const form = activeForm.value;

        try {
            await passwordConfirm.value?.run(() => form?.submit());
        } catch (error) {
            toast.add({
                severity: 'error',
                summary: trans('sk-setting.storage.title'),
                detail: protectedRequestMessage(error),
                group: 'bc',
                life: 5000,
            });
        }
    }

    /* ── Leave guard: one for the whole tab ──
     * Every provider form stays mounted, so each SkForm's own guard would also
     * fire on a sibling's save or an activation — both PUT the storage endpoint
     * and keep the page (router.put preserves state) — and declining it would
     * cancel that save. The forms opt out (`confirmLeave(false)`); this guard
     * prompts once for any dirty provider form, except on those own saves.
     */
    const anyProviderDirty = () => providers.some(({ disk }) => formRefs.value[disk]?.isDirty === true);

    function isStorageSave(visit: { url: URL; method: string }): boolean {
        const storagePath = new URL(adminSettings.update.storage.url(), window.location.origin).pathname;

        return visit.method !== 'get' && visit.url.pathname === storagePath;
    }

    function handleBeforeUnload(event: BeforeUnloadEvent): void {
        if (!anyProviderDirty()) return;
        event.preventDefault();
        // Legacy browsers require returnValue to be set to trigger the prompt.
        event.returnValue = '';
    }

    let removeLeaveGuard: (() => void) | undefined;

    onMounted(() => {
        window.addEventListener('beforeunload', handleBeforeUnload);
        removeLeaveGuard = router.on('before', (event) => {
            if (!anyProviderDirty() || isStorageSave(event.detail.visit)) return;
            // eslint-disable-next-line no-alert
            if (!window.confirm(trans('sk-common.confirm_leave'))) {
                return false;
            }
        });
    });

    onBeforeUnmount(() => {
        window.removeEventListener('beforeunload', handleBeforeUnload);
        removeLeaveGuard?.();
    });

    const secretPlaceholder = (isSet: boolean) => (isSet ? '••••••••' : '');

    // Endpoint/URL inputs show a fixed `https://` addon; the scheme is stripped
    // here and re-added server-side (UpdateStorageSettingsRequest).
    const HTTPS = 'https://';
    const withoutScheme = (url: string | null) => (url ?? '').replace(/^https:\/\//i, '');

    const doRegionOptions = [
        { label: 'NYC1 — New York', value: 'nyc1' },
        { label: 'NYC3 — New York', value: 'nyc3' },
        { label: 'AMS3 — Amsterdam', value: 'ams3' },
        { label: 'SFO2 — San Francisco', value: 'sfo2' },
        { label: 'SFO3 — San Francisco', value: 'sfo3' },
        { label: 'SGP1 — Singapore', value: 'sgp1' },
        { label: 'LON1 — London', value: 'lon1' },
        { label: 'FRA1 — Frankfurt', value: 'fra1' },
        { label: 'TOR1 — Toronto', value: 'tor1' },
        { label: 'BLR1 — Bangalore', value: 'blr1' },
        { label: 'SYD1 — Sydney', value: 'syd1' },
    ];

    const hetznerRegionOptions = [
        { label: 'FSN1 — Falkenstein', value: 'fsn1' },
        { label: 'NBG1 — Nuremberg', value: 'nbg1' },
        { label: 'HEL1 — Helsinki', value: 'hel1' },
    ];

    const awsRegions = [
        'us-east-1', 'us-east-2', 'us-west-1', 'us-west-2',
        'ca-central-1', 'sa-east-1',
        'eu-central-1', 'eu-central-2', 'eu-west-1', 'eu-west-2', 'eu-west-3', 'eu-north-1', 'eu-south-1', 'eu-south-2',
        'me-south-1', 'me-central-1', 'il-central-1', 'af-south-1',
        'ap-east-1', 'ap-south-1', 'ap-south-2', 'ap-northeast-1', 'ap-northeast-2', 'ap-northeast-3',
        'ap-southeast-1', 'ap-southeast-2', 'ap-southeast-3', 'ap-southeast-4',
    ];
    // Keep a stored region that is not in the list selectable.
    if (props.settings.aws_region && !awsRegions.includes(props.settings.aws_region)) {
        awsRegions.push(props.settings.aws_region);
    }
    const awsRegionOptions = awsRegions.map((region) => ({ label: region, value: region }));

    // Region → endpoint host; region + bucket → public URL host
    // (virtual-hosted style: `<bucket>.<endpoint host>`). R2 has neither.
    const autofill: Array<{ disk: ProviderDisk; prefix: string; host: (region: string) => string }> = [
        { disk: 'do', prefix: 'spaces', host: (region) => `${region}.digitaloceanspaces.com` },
        { disk: 'hetzner', prefix: 'hetzner', host: (region) => `${region}.your-objectstorage.com` },
        { disk: 's3', prefix: 'aws', host: (region) => `s3.${region}.amazonaws.com` },
    ];

    for (const { disk, prefix, host } of autofill) {
        watch(
            () => {
                const values = formRefs.value[disk]?.currentValues;
                return values ? [String(values[`${prefix}_region`] ?? ''), String(values[`${prefix}_bucket`] ?? '').trim()] : null;
            },
            (current, previous) => {
                // Skip the first read after mount — keep stored values intact.
                if (!current || !previous) return;

                const [region, bucket] = current;
                const [prevRegion, prevBucket] = previous;

                if (!region || (region === prevRegion && bucket === prevBucket)) return;

                const form = formRefs.value[disk];
                if (region !== prevRegion) {
                    form?.setValue(`${prefix}_endpoint`, host(region));
                }
                form?.setValue(`${prefix}_url`, bucket ? `${bucket}.${host(region)}` : '');
            },
        );
    }

    // Shared shell: no card of its own, no built-in footer — the storage card's
    // footer drives the active provider's form (same as SecurityTab). The leave
    // guard is the tab's (above), not each form's.
    function providerForm(initialData: Record<string, unknown>) {
        return FB.form()
            .layout('vertical')
            .cols(2)
            .isCard(false)
            .hideActions()
            .confirmLeave(false)
            .initialData(initialData)
            .submit({
                url: adminSettings.update.storage.url(),
                method: 'put',
                preserveScroll: true,
            });
    }

    // Never prefill stored secrets — the backend keeps them on empty submissions.
    const formConfigs = computed<Record<ProviderDisk, ReturnType<ReturnType<typeof providerForm>['build']>>>(() => ({
        do: providerForm({
            spaces_key: props.settings.spaces_key ?? '',
            spaces_secret: '',
            spaces_region: props.settings.spaces_region ?? '',
            spaces_bucket: props.settings.spaces_bucket ?? '',
            spaces_endpoint: withoutScheme(props.settings.spaces_endpoint),
            spaces_url: withoutScheme(props.settings.spaces_url),
        })
            .addFields(
                FB.inputText().key('spaces_key').optional(),
                FB.password()
                    .key('spaces_secret')
                    .toggleMask()
                    .optional()
                    .placeholder(secretPlaceholder(props.settings.spaces_secret_is_set)),
                FB.select().key('spaces_region').options(doRegionOptions).filter().optional(),
                FB.inputText().key('spaces_bucket').optional(),
                FB.inputText()
                    .key('spaces_endpoint')
                    .groupPrefix(HTTPS)
                    .placeholder('fra1.digitaloceanspaces.com')
                    .optional(),
                FB.inputText()
                    .key('spaces_url')
                    .groupPrefix(HTTPS)
                    .placeholder('bucket.fra1.digitaloceanspaces.com')
                    .optional(),
            )
            .build(),

        // Labels come from the vendor sk-setting bundle: the app-owned
        // validation.php of existing installs has no hetzner_* attributes.
        hetzner: providerForm({
            hetzner_key: props.settings.hetzner_key ?? '',
            hetzner_secret: '',
            hetzner_region: props.settings.hetzner_region ?? '',
            hetzner_bucket: props.settings.hetzner_bucket ?? '',
            hetzner_endpoint: withoutScheme(props.settings.hetzner_endpoint),
            hetzner_url: withoutScheme(props.settings.hetzner_url),
        })
            .addFields(
                FB.inputText().key('hetzner_key').label('sk-setting.storage.access_key').optional(),
                FB.password()
                    .key('hetzner_secret')
                    .label('sk-setting.storage.secret_key')
                    .toggleMask()
                    .optional()
                    .placeholder(secretPlaceholder(props.settings.hetzner_secret_is_set)),
                FB.select()
                    .key('hetzner_region')
                    .label('sk-setting.storage.region')
                    .options(hetznerRegionOptions)
                    .filter()
                    .optional(),
                FB.inputText().key('hetzner_bucket').label('sk-setting.storage.bucket').optional(),
                FB.inputText()
                    .key('hetzner_endpoint')
                    .label('sk-setting.storage.endpoint')
                    .groupPrefix(HTTPS)
                    .placeholder('fsn1.your-objectstorage.com')
                    .optional(),
                FB.inputText()
                    .key('hetzner_url')
                    .label('sk-setting.storage.url')
                    .groupPrefix(HTTPS)
                    .placeholder('bucket.fsn1.your-objectstorage.com')
                    .optional(),
            )
            .build(),

        // No region (the disk pins `auto`) and no autofill: the endpoint
        // carries the account id and the public URL is an r2.dev or custom
        // domain, neither derivable from the bucket name.
        r2: providerForm({
            r2_key: props.settings.r2_key ?? '',
            r2_secret: '',
            r2_bucket: props.settings.r2_bucket ?? '',
            r2_endpoint: withoutScheme(props.settings.r2_endpoint),
            r2_url: withoutScheme(props.settings.r2_url),
        })
            .addFields(
                FB.inputText().key('r2_key').label('sk-setting.storage.access_key').optional(),
                FB.password()
                    .key('r2_secret')
                    .label('sk-setting.storage.secret_key')
                    .toggleMask()
                    .optional()
                    .placeholder(secretPlaceholder(props.settings.r2_secret_is_set)),
                FB.inputText().key('r2_bucket').label('sk-setting.storage.bucket').optional(),
                FB.inputText()
                    .key('r2_endpoint')
                    .label('sk-setting.storage.endpoint')
                    .groupPrefix(HTTPS)
                    .placeholder('<account-id>.r2.cloudflarestorage.com')
                    .optional(),
                FB.inputText()
                    .key('r2_url')
                    .label('sk-setting.storage.url')
                    .groupPrefix(HTTPS)
                    .placeholder('pub-xxxx.r2.dev')
                    .optional(),
            )
            .build(),

        s3: providerForm({
            aws_key: props.settings.aws_key ?? '',
            aws_secret: '',
            aws_region: props.settings.aws_region ?? '',
            aws_bucket: props.settings.aws_bucket ?? '',
            aws_url: withoutScheme(props.settings.aws_url),
            aws_endpoint: withoutScheme(props.settings.aws_endpoint),
        })
            .addFields(
                FB.inputText().key('aws_key').optional(),
                FB.password()
                    .key('aws_secret')
                    .toggleMask()
                    .optional()
                    .placeholder(secretPlaceholder(props.settings.aws_secret_is_set)),
                FB.select().key('aws_region').options(awsRegionOptions).filter().optional(),
                FB.inputText().key('aws_bucket').optional(),
                FB.inputText()
                    .key('aws_endpoint')
                    .groupPrefix(HTTPS)
                    .placeholder('s3.eu-central-1.amazonaws.com')
                    .optional(),
                FB.inputText()
                    .key('aws_url')
                    .groupPrefix(HTTPS)
                    .placeholder('bucket.s3.eu-central-1.amazonaws.com')
                    .optional(),
            )
            .build(),
    }));
</script>

<template>
    <div class="space-y-6">
        <SkCard>
            <!-- Mode switch: UI only — nothing is saved until an action below. -->
            <div class="flex flex-wrap items-center gap-3">
                <span id="storage-mode-label" class="text-sm font-semibold text-surface-700 dark:text-surface-200">
                    {{ $t('sk-setting.storage.mode_label') }}
                </span>
                <div class="sk-fb w-full max-w-md">
                    <SelectButton
                        v-model="mode"
                        class="sk-fb__choices"
                        :options="modeOptions"
                        option-label="label"
                        option-value="value"
                        :allow-empty="false"
                        aria-labelledby="storage-mode-label"
                    >
                        <template #option="{ option }">
                            <i :class="option.icon" aria-hidden="true" />
                            <span class="p-togglebutton-label">{{ option.label }}</span>
                        </template>
                    </SelectButton>
                </div>
            </div>

            <!-- ── Local ── -->
            <div v-show="mode === 'local'" class="mt-6">
                <div class="sk-fb__secrow">
                    <span class="sk-fb__secrow-icon"><i class="pi pi-server" aria-hidden="true" /></span>
                    <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span class="sk-fb__secrow-title">
                            {{ $t('sk-setting.storage.local') }}
                            <Tag
                                v-if="activeDisk === 'local'"
                                :value="$t('sk-setting.storage.active')"
                                severity="success"
                                class="ml-1"
                            />
                        </span>
                        <!-- eslint-disable-next-line vue/no-v-html — static, trusted i18n string -->
                        <span class="sk-fb__secrow-desc" v-html="$t('sk-setting.storage.local_hint')" />
                        <span class="sk-fb__secrow-desc">
                            {{
                                activeDisk === 'local'
                                    ? $t('sk-setting.storage.active_hint')
                                    : $t('sk-setting.storage.local_inactive_hint')
                            }}
                        </span>
                        <small v-if="activationError('local')" class="sk-fb__error">{{ activationError('local') }}</small>
                    </div>
                </div>
            </div>

            <!-- ── Cloud providers: one sub-tab per provider (SecurityTab strip) ── -->
            <div v-show="mode === 'cloud'">
                <nav
                    class="-mx-6 my-6 flex overflow-x-auto border-y border-surface-200 dark:border-surface-700"
                    role="tablist"
                    :aria-label="$t('sk-setting.storage.providers_label')"
                >
                    <button
                        v-for="(provider, i) in providers"
                        :id="`storage-provider-tab-${provider.disk}`"
                        :key="provider.disk"
                        type="button"
                        role="tab"
                        :aria-selected="activeProvider === provider.disk"
                        :aria-controls="`storage-provider-panel-${provider.disk}`"
                        class="-mb-px inline-flex h-14 shrink-0 items-center gap-2 border-b-[3px] text-sm font-semibold whitespace-nowrap transition-colors"
                        :class="[
                            i === 0 ? 'pl-6 pr-5' : 'px-5',
                            activeProvider === provider.disk
                                ? 'border-primary-500 text-primary-600 dark:text-primary-400'
                                : 'border-transparent text-surface-500 hover:text-surface-700 dark:text-surface-400 dark:hover:text-surface-200',
                        ]"
                        @click="activeProvider = provider.disk"
                    >
                        {{ $t(provider.label) }}
                        <Tag
                            v-if="activeDisk === provider.disk"
                            :value="$t('sk-setting.storage.active')"
                            severity="success"
                        />
                    </button>
                </nav>

                <!-- All forms stay mounted (v-show) so unsaved input survives a tab switch. -->
                <div
                    v-for="provider in providers"
                    v-show="activeProvider === provider.disk"
                    :id="`storage-provider-panel-${provider.disk}`"
                    :key="provider.disk"
                    role="tabpanel"
                    :aria-labelledby="`storage-provider-tab-${provider.disk}`"
                >
                    <div class="sk-fb__secrow">
                        <span class="sk-fb__secrow-icon"><i class="pi pi-cloud" aria-hidden="true" /></span>
                        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span class="sk-fb__secrow-title">{{ $t(provider.title) }}</span>
                            <span class="sk-fb__secrow-desc">{{ $t(provider.subtitle) }}</span>
                            <span v-if="activeDisk === provider.disk" class="sk-fb__secrow-desc">
                                {{ $t('sk-setting.storage.active_hint') }}
                            </span>
                            <small
                                v-else-if="!isConfigured(provider.prefix)"
                                :id="`storage-provider-hint-${provider.disk}`"
                                class="sk-fb__hint flex items-center gap-1.5"
                            >
                                <i class="pi pi-info-circle text-xs" aria-hidden="true" />
                                {{ $t('sk-setting.storage.disk_not_configured') }}
                            </small>
                            <small v-if="activationError(provider.disk)" class="sk-fb__error">
                                {{ activationError(provider.disk) }}
                            </small>
                        </div>
                        <!-- The active provider is marked on its tab; only inactive ones get the action. -->
                        <div v-if="activeDisk !== provider.disk" class="sk-fb__secrow-control">
                            <!-- Secondary rank: the footer's Save is this view's primary action. -->
                            <Button
                                :label="$t('sk-setting.storage.use_provider')"
                                icon="pi pi-check"
                                severity="secondary"
                                outlined
                                :loading="activation.processing && activation.media_disk === provider.disk"
                                :disabled="activation.processing || !isConfigured(provider.prefix)"
                                :aria-describedby="isConfigured(provider.prefix) ? undefined : `storage-provider-hint-${provider.disk}`"
                                @click="activate(provider.disk)"
                            />
                        </div>
                    </div>

                    <div class="mt-6" :inert="!canEditProviders" :class="{ 'opacity-60': !canEditProviders }">
                        <SkForm
                            :ref="(el) => setFormRef(provider.disk, el)"
                            :config="formConfigs[provider.disk]"
                            @success="onSettingsSaved"
                        />
                    </div>
                </div>
            </div>

            <!-- Edge-to-edge footer carries each mode's primary action. The slot stays
                 unconditional: SkCard reads `slots.footer` once, so a footer that
                 appears only after a mode switch would never render. -->
            <template #footer>
                <!-- Cloud: drives the active provider's form (SecurityTab pattern). -->
                <small v-if="mode === 'cloud' && !canEditProviders" class="sk-fb__hint flex items-center gap-1.5">
                    <i class="pi pi-lock text-xs" aria-hidden="true" />
                    {{ $t('sk-setting.storage.system_admin_only') }}
                </small>
                <template v-else-if="mode === 'cloud'">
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
                        @click="saveProvider"
                    />
                </template>
                <!-- Local: the only action is switching new uploads to the local disk. -->
                <template v-else>
                    <span class="mr-auto" />
                    <Button
                        :label="$t('sk-setting.storage.use_local')"
                        icon="pi pi-check"
                        severity="primary"
                        :loading="activation.processing && activation.media_disk === 'local'"
                        :disabled="activation.processing || activeDisk === 'local'"
                        @click="activate('local')"
                    />
                </template>
            </template>
        </SkCard>

        <StorageMigrationCard
            v-if="can('settings.update')"
            ref="migrationCardRef"
            :current-disk="props.settings.media_disk"
            @started="onMigrationStarted"
        />

        <SkPasswordConfirm ref="passwordConfirm" />
    </div>
</template>
