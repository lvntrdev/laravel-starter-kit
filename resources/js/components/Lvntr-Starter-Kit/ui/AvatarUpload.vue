<script setup lang="ts">
    import { router } from '@inertiajs/vue3';
    import { useConfirm } from '@/composables/useConfirm';
    import { withBasePath } from '@/composables/useBasePath';
    import { trans } from 'laravel-vue-i18n';
    import { inject, type Ref } from 'vue';
    import SkCard from './SkCard.vue';

    interface Props {
        avatarUrl?: string | null;
        uploadUrl: string;
        deleteUrl: string;
        /**
         * Inline başlık.
         * - verilmezse $t('sk-avatar.title') basılır
         * - '' (boş string) verilirse başlık tamamen gizlenir
         */
        title?: string;
        /**
         * Açıklama satırı.
         * - verilmezse $t('sk-avatar.hint') basılır
         * - '' (boş string) verilirse açıklama tamamen gizlenir
         */
        subtitle?: string;
        /** Foto yokken avatar kutusunda gösterilecek baş harfler (örn: "AU"). */
        initials?: string | null;
        /** Dialog gibi yerlerde Card kabuğunu gizlemek için false. */
        isCard?: boolean;
        /** Use the enclosing AppDialog's title area when available. */
        inDialogHeader?: boolean;
    }

    const props = withDefaults(defineProps<Props>(), {
        avatarUrl: null,
        initials: null,
        isCard: true,
    });

    const titleGroup = inject<Readonly<Ref<HTMLElement | null>> | null>('sk-dialog-title-group', null);
    const { confirmDelete } = useConfirm();
    const currentUrl = ref<string | null>(props.avatarUrl);
    const uploading = ref(false);
    const error = ref('');
    const fileInput = ref<HTMLInputElement | null>(null);

    watch(
        () => props.avatarUrl,
        (val) => {
            currentUrl.value = val ?? null;
        },
    );

    function getCsrfToken(): string | undefined {
        const match = document.cookie.match(/(^|;\s*)XSRF-TOKEN=([^;]*)/);
        return match ? decodeURIComponent(match[2]) : undefined;
    }

    function selectFile() {
        if (!uploading.value) fileInput.value?.click();
    }

    async function onFileSelected(event: Event) {
        const input = event.target as HTMLInputElement;
        if (uploading.value || !input.files?.length) return;

        const file = input.files[0];
        input.value = '';

        error.value = '';
        const previous = currentUrl.value;
        const preview = URL.createObjectURL(file);
        currentUrl.value = preview;
        uploading.value = true;
        try {
            const formData = new FormData();
            formData.append('avatar', file);

            const headers: Record<string, string> = {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };
            const xsrf = getCsrfToken();
            if (xsrf) headers['X-XSRF-TOKEN'] = xsrf;

            const response = await fetch(withBasePath(props.uploadUrl), {
                method: 'POST',
                headers,
                credentials: 'same-origin',
                body: formData,
            });

            if (!response.ok) {
                const failure = await response.json().catch(() => null);
                error.value = failure?.errors?.avatar?.[0] ?? trans('sk-avatar.error');
                currentUrl.value = previous;
                return;
            }

            const json = await response.json();
            if (!json.data?.avatar_url) throw new Error('Missing avatar URL');
            currentUrl.value = json.data.avatar_url;
            router.reload({ only: ['auth'] });
        } catch {
            currentUrl.value = previous;
            error.value = trans('sk-avatar.error');
        } finally {
            URL.revokeObjectURL(preview);
            uploading.value = false;
        }
    }

    function removeAvatar() {
        confirmDelete(async () => {
            if (uploading.value) return;
            error.value = '';
            uploading.value = true;
            try {
                const headers: Record<string, string> = {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                };
                const xsrf = getCsrfToken();
                if (xsrf) headers['X-XSRF-TOKEN'] = xsrf;

                const response = await fetch(withBasePath(props.deleteUrl), {
                    method: 'DELETE',
                    headers,
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    error.value = trans('sk-avatar.error');
                    return;
                }
                currentUrl.value = null;
                router.reload({ only: ['auth'] });
            } catch {
                error.value = trans('sk-avatar.error');
            } finally {
                uploading.value = false;
            }
        }, trans('sk-avatar.remove_confirm'));
    }
</script>

<template>
    <Teleport v-if="inDialogHeader && titleGroup" :to="titleGroup">
        <button
            type="button"
            class="sk-avatar-trigger"
            :aria-label="$t(currentUrl ? 'sk-avatar.replace' : 'sk-avatar.upload')"
            :disabled="uploading"
            @click="selectFile"
        >
            <img v-if="currentUrl" :src="currentUrl" alt="" class="size-full rounded-full object-cover">
            <span v-else-if="initials" aria-hidden="true">{{ initials }}</span>
            <i v-else class="pi pi-user" aria-hidden="true" />
            <span class="sk-avatar-camera" aria-hidden="true">
                <i :class="uploading ? 'pi pi-spin pi-spinner' : 'pi pi-camera'" />
            </span>
        </button>
        <div class="sk-avatar-controls" :aria-busy="uploading">
            <button type="button" :disabled="uploading" @click="selectFile">
                {{ $t(currentUrl ? 'sk-avatar.replace' : 'sk-avatar.upload') }}
            </button>
            <button v-if="currentUrl" type="button" :disabled="uploading" class="sk-avatar-remove" @click="removeAvatar">
                {{ $t('sk-avatar.remove') }}
            </button>
            <small>{{ $t('sk-avatar.short_hint') }}</small>
            <small v-if="error" role="alert">{{ error }}</small>
            <input ref="fileInput" type="file" accept=".jpg,.jpeg,.png,.webp" hidden @change="onFileSelected">
        </div>
    </Teleport>
    <SkCard
        v-else
        :transparent="!isCard"
        :host-page-header="false"
    >
        <template #content>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
                <!-- Avatar -->
                <button
                    type="button"
                    class="group relative flex size-12 shrink-0 cursor-pointer items-center justify-center overflow-hidden rounded bg-primary-50 transition-colors hover:bg-primary-100 dark:bg-primary-900/30 dark:hover:bg-primary-900/50"
                    :aria-label="$t('sk-avatar.change')"
                    @click="selectFile"
                >
                    <img v-if="currentUrl" :src="currentUrl" alt="" class="size-full object-cover">
                    <span
                        v-else-if="initials"
                        class="text-base font-semibold uppercase text-primary-600 dark:text-primary-300"
                    >
                        {{ initials }}
                    </span>
                    <i v-else class="pi pi-user text-lg text-primary-400 dark:text-primary-500" />

                    <div
                        class="absolute inset-0 flex items-center justify-center bg-black/40 opacity-0 transition-opacity group-hover:opacity-100"
                    >
                        <i v-if="uploading" class="pi pi-spin pi-spinner text-base text-white" />
                        <i v-else class="pi pi-camera text-base text-white" />
                    </div>
                </button>

                <!-- Title + hint -->
                <div v-if="title !== '' || subtitle !== ''" class="flex min-w-0 flex-1 flex-col gap-0.5">
                    <div
                        v-if="title !== ''"
                        class="text-sm font-semibold text-surface-900 dark:text-surface-100"
                    >
                        {{ title ?? $t('sk-avatar.title') }}
                    </div>
                    <small v-if="subtitle !== ''" class="text-surface-500 dark:text-surface-400">
                        {{ subtitle ?? $t('sk-avatar.hint') }}
                    </small>
                </div>

                <!-- Actions -->
                <div class="flex shrink-0 items-center gap-2">
                    <Button
                        v-if="currentUrl"
                        type="button"
                        :label="$t('sk-avatar.remove')"
                        icon="pi pi-trash"
                        size="small"
                        severity="danger"
                        text
                        :disabled="uploading"
                        @click="removeAvatar"
                    />
                    <Button
                        type="button"
                        :label="$t('sk-avatar.change')"
                        icon="pi pi-upload"
                        size="small"
                        outlined
                        :loading="uploading"
                        @click="selectFile"
                    />
                </div>

                <input ref="fileInput" type="file" accept=".jpg,.jpeg,.png,.webp" class="hidden" @change="onFileSelected">
            </div>
            <small v-if="error" role="alert" class="text-red-600 dark:text-red-400">{{ error }}</small>
        </template>
    </SkCard>
</template>

<style>
    /* The default heading keeps its id and remains the dialog's accessible name. */
    .sk-dlg__head:has(.sk-avatar-trigger) {
        padding-block: 1.5rem;
    }

    .sk-dlg__title-group:has(.sk-avatar-trigger) {
        display: grid;
        grid-template-columns: auto minmax(0, 1fr);
        gap: 0.25rem 1.125rem;
    }

    .sk-dlg__title-group:has(.sk-avatar-trigger) :is(.sk-dlg__lead, .sk-dlg__subtitle) {
        display: none;
    }

    .sk-dlg__title-group:has(.sk-avatar-trigger) .sk-dlg__title-block {
        align-self: end;
    }

    .sk-avatar-trigger {
        position: relative;
        grid-area: 1 / 1 / 3 / 2;
        display: grid;
        place-items: center;
        width: 4.25rem;
        height: 4.25rem;
        border-radius: 50%;
        background: color-mix(in srgb, var(--p-primary-color) 10%, transparent);
        color: var(--p-primary-color);
        font-size: 1.375rem;
        font-weight: 600;
    }

    .sk-avatar-trigger img {
        position: absolute;
        inset: 0;
    }

    .sk-avatar-camera {
        position: absolute;
        bottom: -1px;
        right: -2px;
        display: grid;
        place-items: center;
        width: 1.75rem;
        height: 1.75rem;
        border: 2px solid var(--p-content-background);
        border-radius: 50%;
        background: var(--p-primary-color);
        color: var(--p-primary-contrast-color);
    }

    .sk-avatar-camera i { font-size: 0.8125rem; }

    .sk-avatar-controls {
        display: flex;
        align-items: center;
        align-self: start;
        flex-wrap: wrap;
        gap: 0.125rem 0.875rem;
        color: var(--p-text-muted-color);
    }

    .sk-avatar-controls button,
    .sk-avatar-trigger {
        cursor: pointer;
    }

    .sk-avatar-controls button {
        color: var(--p-primary-color);
        font-size: 0.9375rem;
        font-weight: 600;
        min-height: 24px;
    }

    .sk-avatar-controls button:hover { text-decoration: underline; }
    .sk-avatar-controls [role="alert"] { flex-basis: 100%; overflow-wrap: anywhere; }
    .sk-avatar-controls :is(.sk-avatar-remove, [role="alert"]) { color: var(--p-red-700); }
    :root.dark .sk-avatar-controls :is(.sk-avatar-remove, [role="alert"]) { color: var(--p-red-300); }

    @media (max-width: 540px) {
        .sk-dlg__head:has(.sk-avatar-trigger) { padding: 1.125rem; align-items: start; gap: 0.25rem; }
        .sk-dlg__title-group:has(.sk-avatar-trigger) { column-gap: 0.875rem; }
        .sk-avatar-trigger { width: 3.5rem; height: 3.5rem; font-size: 1.125rem; }
    }
</style>
