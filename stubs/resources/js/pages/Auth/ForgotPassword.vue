<script setup lang="ts">
    import { ref } from 'vue';
    import { useForm } from '@inertiajs/vue3';
    import AuthLayout from '@/layouts/AuthLayout.vue';
    import { withBasePath } from '@/composables/useBasePath';
    import TurnstileWidget from '@lvntr/components/ui/TurnstileWidget.vue';

    interface Props {
        status?: string;
    }

    const props = defineProps<Props>();
    const turnstileRef = ref<InstanceType<typeof TurnstileWidget>>();

    const form = useForm({
        email: '',
        cf_turnstile_response: '',
    });

    const submit = () => {
        form.post(withBasePath('/forgot-password'), {
            onFinish: () => turnstileRef.value?.reset(),
        });
    };
</script>

<template>
  <AuthLayout :title="$t('sk-auth.forgot_password.title')">
    <template #header>
      <h2 class="auth-title">
        {{ $t('sk-auth.forgot_password.heading') }}
      </h2>
      <p class="auth-subtitle">
        {{ $t('sk-auth.forgot_password.subtitle') }}
      </p>
    </template>

    <!-- Status Message -->
    <div
      v-if="props.status"
      class="auth-status"
    >
      {{ props.status }}
    </div>

    <form
      class="auth-form"
      @submit.prevent="submit"
    >
      <!-- Email -->
      <div class="auth-form__field">
        <label
          for="email"
          class="auth-form__label"
        >{{ $t('sk-auth.forgot_password.email_label') }}</label>
        <IconField>
          <InputIcon class="pi pi-envelope" />
          <InputText
            id="email"
            v-model="form.email"
            type="email"
            :placeholder="$t('sk-auth.forgot_password.email_placeholder')"
            :invalid="!!form.errors.email"
            autocomplete="email"
            autofocus
            fluid
          />
        </IconField>
        <small
          v-if="form.errors.email"
          class="auth-form__error"
        >
          {{ form.errors.email }}
        </small>
      </div>

      <!-- Turnstile -->
      <TurnstileWidget
        ref="turnstileRef"
        v-model="form.cf_turnstile_response"
      />
      <small
        v-if="form.errors.cf_turnstile_response"
        class="auth-form__error"
      >
        {{ form.errors.cf_turnstile_response }}
      </small>

      <!-- Submit -->
      <Button
        type="submit"
        :label="$t('sk-auth.forgot_password.submit')"
        icon="pi pi-envelope"
        :loading="form.processing"
        class="auth-form__submit"
      />
    </form>

    <template #footer>
      <a
        :href="withBasePath('/login')"
        class="auth-link"
        @click.prevent="$inertia.visit(withBasePath('/login'))"
      >{{ $t('sk-auth.forgot_password.back_to_login') }}</a>
    </template>
  </AuthLayout>
</template>
