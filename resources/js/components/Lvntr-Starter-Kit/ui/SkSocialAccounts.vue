<script setup lang="ts">
    /**
     * SkSocialAccounts
     *
     * The signed-in user's provider accounts (Google, GitHub, ...): which are
     * linked, and a button to link or unlink each. The server only accepts either
     * after a recent password confirmation, so the password is asked when needed.
     */
    import { trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import { onBeforeUnmount, onMounted, ref } from 'vue';
    import { ApiError, useApi } from '@/composables/useApi';
    import { withBasePath } from '@/composables/useBasePath';
    import { useConfirm } from '@/composables/useConfirm';
    import { formatDate } from '../utils/datetime';
    import { protectedRequestMessage } from './passwordConfirm';
    import SkCard from './SkCard.vue';
    import SkPasswordConfirm from './SkPasswordConfirm.vue';

    defineOptions({ name: 'SkSocialAccounts' });

    interface SocialAccount {
        provider: string;
        label: string;
        icon: string;
        linked: boolean;
        email: string | null;
        linked_at: string | null;
        last_used_at: string | null;
    }

    // Errors are shown in the card, next to the row they belong to.
    const api = useApi({ toast: false });
    const { confirmAction } = useConfirm();

    const accounts = ref<SocialAccount[]>([]);
    const loading = ref(true);
    const failed = ref(false);
    const busyProvider = ref<string | null>(null);
    const passwordConfirm = ref<InstanceType<typeof SkPasswordConfirm>>();
    /** The browser is on its way to the provider. */
    const leaving = ref(false);
    const successMessage = ref('');
    const errorMessage = ref('');

    async function load(): Promise<void> {
        failed.value = false;
        try {
            accounts.value = await api.get<SocialAccount[]>('/social-accounts');
        } catch {
            failed.value = true;
        } finally {
            loading.value = false;
        }
    }

    function retry(): Promise<void> {
        loading.value = true;
        return load();
    }

    /** "Back" from the provider can restore this page as it was left, buttons locked. */
    function onPageShow({ persisted }: { persisted: boolean }): void {
        if (persisted) leaving.value = false;
    }

    onMounted(() => {
        window.addEventListener('pageshow', onPageShow);
        load();
    });

    onBeforeUnmount(() => window.removeEventListener('pageshow', onPageShow));

    // ── Link / unlink ────────────────────────────────────────────────────────────

    function onAction(account: SocialAccount): void {
        if (!account.linked) {
            start(account.provider, () => link(account));
            return;
        }

        confirmAction({
            header: trans('sk-profile.linked_accounts_unlink_title', { provider: account.label }),
            message: trans('sk-profile.linked_accounts_unlink_message', { provider: account.label }),
            icon: 'pi pi-link',
            acceptLabel: trans('sk-profile.linked_accounts_unlink'),
            acceptClass: 'p-button-danger',
            onAccept: () => start(account.provider, () => unlink(account)),
        });
    }

    async function link(account: SocialAccount): Promise<void> {
        const { url } = await api.post<{ url: string }>(`/auth/${account.provider}/link`);
        leaving.value = true;
        window.location.assign(withBasePath(url));
    }

    async function unlink(account: SocialAccount): Promise<void> {
        try {
            await api.delete(`/auth/${account.provider}/link`);
        } catch (error) {
            // Unlinked in another tab, or the provider was switched off: show the
            // current state instead of claiming success.
            if (error instanceof ApiError && error.status === 404) await load();
            throw error;
        }

        successMessage.value = trans('sk-profile.linked_accounts_unlinked', { provider: account.label });
        await load();
    }

    /** Runs the request, asking for the password first when the last confirmation is too old. */
    async function start(provider: string, execute: () => Promise<void>): Promise<void> {
        if (busyProvider.value !== null || leaving.value) return;

        busyProvider.value = provider;
        successMessage.value = '';
        errorMessage.value = '';

        try {
            await passwordConfirm.value?.run(() => {
                // Released while the password was asked.
                busyProvider.value = provider;
                return execute();
            });
        } catch (error) {
            errorMessage.value = protectedRequestMessage(error);
        } finally {
            busyProvider.value = null;
        }
    }
</script>

<template>
    <div>
        <SkCard>
            <template #title>{{ trans('sk-profile.linked_accounts_title') }}</template>
            <template #subtitle>{{ trans('sk-profile.linked_accounts_subtitle') }}</template>
            <template #content>
                <div v-if="loading" class="flex justify-center p-10">
                    <i class="pi pi-spin pi-spinner text-2xl text-surface-400" aria-hidden="true" />
                </div>

                <div v-else-if="failed" class="flex flex-col items-center gap-3 p-10 text-surface-500">
                    <span role="alert">{{ trans('sk-profile.linked_accounts_load_error') }}</span>
                    <Button :label="trans('sk-button.retry')" icon="pi pi-refresh" size="small" outlined @click="retry" />
                </div>

                <p v-else-if="!accounts.length" class="text-sm text-surface-500 dark:text-surface-400">
                    {{ trans('sk-profile.linked_accounts_empty') }}
                </p>

                <ul v-else role="list" class="space-y-3">
                    <li
                        v-for="account in accounts"
                        :key="account.provider"
                        class="flex items-center gap-3 rounded-lg border border-surface-200 px-4 py-3 dark:border-surface-700"
                    >
                        <i
                            :class="account.icon"
                            class="text-xl text-surface-600 dark:text-surface-300"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-semibold text-surface-900 dark:text-surface-100">
                                {{ account.label }}
                            </p>
                            <p class="mt-0.5 text-xs break-words text-surface-500 dark:text-surface-400">
                                <template v-if="account.linked">
                                    <template v-if="account.email">{{ account.email }} · </template>
                                    <template v-if="account.linked_at">
                                        {{
                                            trans('sk-profile.linked_accounts_linked_at', {
                                                date: formatDate(account.linked_at),
                                            })
                                        }}
                                        ·
                                    </template>
                                    {{
                                        account.last_used_at
                                            ? trans('sk-profile.linked_accounts_last_used_at', {
                                                date: formatDate(account.last_used_at),
                                            })
                                            : trans('sk-profile.linked_accounts_never_used')
                                    }}
                                </template>
                                <template v-else>{{ trans('sk-profile.linked_accounts_not_linked') }}</template>
                            </p>
                        </div>
                        <!-- One button for both states, so it keeps the focus after an unlink. -->
                        <Button
                            :label="
                                trans(
                                    account.linked
                                        ? 'sk-profile.linked_accounts_unlink'
                                        : 'sk-profile.linked_accounts_link',
                                )
                            "
                            :aria-label="
                                trans(
                                    account.linked
                                        ? 'sk-profile.linked_accounts_unlink_named'
                                        : 'sk-profile.linked_accounts_link_named',
                                    { provider: account.label },
                                )
                            "
                            :severity="account.linked ? 'danger' : 'secondary'"
                            :text="account.linked"
                            :outlined="!account.linked"
                            size="small"
                            :loading="busyProvider === account.provider"
                            :disabled="busyProvider !== null || leaving"
                            @click="onAction(account)"
                        />
                    </li>
                </ul>

                <div aria-live="polite" class="text-sm">
                    <p v-if="successMessage" class="mt-4 text-green-700 dark:text-green-400">{{ successMessage }}</p>
                    <p v-if="errorMessage" class="mt-4 text-red-600 dark:text-red-400">{{ errorMessage }}</p>
                </div>
            </template>
        </SkCard>

        <SkPasswordConfirm ref="passwordConfirm" @ask="busyProvider = null" />
    </div>
</template>
