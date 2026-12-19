<script setup lang="ts">
    import { useForm } from '@inertiajs/vue3';
    import AuthLayout from '@/layouts/AuthLayout.vue';
    import { withBasePath } from '@/composables/useBasePath';

    interface Props {
        status?: string;
    }

    const props = defineProps<Props>();

    const form = useForm({});

    const submit = () => {
        form.post(withBasePath('/email/verification-notification'));
    };
</script>

<template>
  <AuthLayout :title="$t('sk-auth.verify_email.title')">
    <template #header>
      <h2 class="auth-title">
        {{ $t('sk-auth.verify_email.heading') }}
      </h2>
      <p class="auth-subtitle">
        {{ $t('sk-auth.verify_email.subtitle') }}
      </p>
    </template>
    <div
      v-if="props.status === 'verification-link-sent'"
      class="auth-status"
    >
      {{ $t('sk-auth.verify_email.link_sent') }}
    </div>

    <form
      class="auth-form"
      @submit.prevent="submit"
    >
      <Button
        type="submit"
        :label="$t('sk-auth.verify_email.submit')"
        icon="pi pi-envelope"
        :loading="form.processing"
        class="auth-form__submit"
      />
    </form>

    <template #footer>
      <a
        :href="withBasePath('/logout')"
        class="auth-link"
        @click.prevent="$inertia.visit(withBasePath('/logout'), { method: 'post' })"
      >
        {{ $t('sk-auth.verify_email.logout') }}
      </a>
    </template>
  </AuthLayout>
</template>
