<script setup lang="ts">
    /**
     * SkSocialLogin
     *
     * "Continue with ..." buttons for the providers switched on in Settings >
     * Security. Renders nothing while none is, or when the server predates the
     * `socialLogin` shared prop.
     */
    import { usePage } from '@inertiajs/vue3';
    import { trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import { computed } from 'vue';
    import { withBasePath } from '@/composables/useBasePath';

    defineOptions({ name: 'SkSocialLogin' });

    /** The `socialLogin` shared prop. */
    export interface SocialLoginProp {
        providers: Array<{ key: string; label: string; icon: string; url: string }>;
        /** A provider account that waits for the register form to be sent. */
        pending: {
            label: string;
            email: string | null;
            first_name: string;
            last_name: string;
            token: string;
        } | null;
        /** The profile page has linked accounts to show, or providers to link. */
        can_manage: boolean;
    }

    const page = usePage<{ socialLogin?: SocialLoginProp }>();
    const providers = computed(() => page.props.socialLogin?.providers ?? []);
</script>

<template>
    <div v-if="providers.length" class="flex flex-col gap-3">
        <div class="flex items-center gap-3 text-sm text-surface-600 dark:text-surface-400">
            <span class="h-px flex-1 bg-surface-200 dark:bg-surface-700" />
            {{ trans('sk-auth.social_login.divider') }}
            <span class="h-px flex-1 bg-surface-200 dark:bg-surface-700" />
        </div>
        <!-- Real links: the server redirects to the provider, and an Inertia visit cannot leave the origin. -->
        <Button
            v-for="provider in providers"
            :key="provider.key"
            as="a"
            :href="withBasePath(provider.url)"
            :label="trans('sk-auth.social_login.continue_with', { provider: provider.label })"
            :icon="provider.icon"
            severity="secondary"
            outlined
            class="w-full"
        />
    </div>
</template>
