<script setup lang="ts">
    import { useForm } from '@inertiajs/vue3';
    import AuthLayout from '@/layouts/AuthLayout.vue';
    import { withBasePath } from '@/composables/useBasePath';

    const form = useForm({
        password: '',
    });

    const submit = () => {
        form.post(withBasePath('/user/confirm-password'), {
            onFinish: () => form.reset('password'),
        });
    };
</script>

<template>
  <AuthLayout :title="$t('sk-auth.confirm_password.title')">
    <template #header>
      <h2 class="auth-title">
        {{ $t('sk-auth.confirm_password.heading') }}
      </h2>
      <p class="auth-subtitle">
        {{ $t('sk-auth.confirm_password.subtitle') }}
      </p>
    </template>
    <form
      class="auth-form"
      @submit.prevent="submit"
    >
      <!-- Password -->
      <div class="auth-form__field">
        <label
          for="password"
          class="auth-form__label"
        >{{ $t('sk-auth.confirm_password.password_label') }}</label>
        <IconField>
          <InputIcon class="pi pi-lock" />
          <Password
            v-model="form.password"
            input-id="password"
            :input-props="{
              autocomplete: 'current-password',
              'aria-expanded': undefined,
              'aria-haspopup': undefined,
            }"
            :invalid="!!form.errors.password"
            :feedback="false"
            toggle-mask
            autofocus
            fluid
          />
        </IconField>
        <small
          v-if="form.errors.password"
          class="auth-form__error"
        >
          {{ form.errors.password }}
        </small>
      </div>

      <!-- Submit -->
      <Button
        type="submit"
        :label="$t('sk-auth.confirm_password.submit')"
        icon="pi pi-lock"
        :loading="form.processing"
        class="auth-form__submit"
      />
    </form>
  </AuthLayout>
</template>
