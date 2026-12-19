<script setup lang="ts">
    import { useForm } from '@inertiajs/vue3';
    import AuthLayout from '@/layouts/AuthLayout.vue';
    import { withBasePath } from '@/composables/useBasePath';

    interface Props {
        token: string;
        email?: string;
    }

    const props = defineProps<Props>();

    const form = useForm({
        token: props.token,
        email: props.email ?? '',
        password: '',
        password_confirmation: '',
    });

    const submit = () => {
        form.post(withBasePath('/reset-password'), {
            onFinish: () => form.reset('password', 'password_confirmation'),
        });
    };
</script>

<template>
  <AuthLayout :title="$t('sk-auth.reset_password.title')">
    <template #header>
      <h2 class="auth-title">
        {{ $t('sk-auth.reset_password.heading') }}
      </h2>
      <p class="auth-subtitle">
        {{ $t('sk-auth.reset_password.subtitle') }}
      </p>
    </template>
    <form
      class="auth-form"
      @submit.prevent="submit"
    >
      <!-- Email -->
      <div class="auth-form__field">
        <label
          for="email"
          class="auth-form__label"
        >{{ $t('sk-auth.reset_password.email_label') }}</label>
        <IconField>
          <InputIcon class="pi pi-envelope" />
          <InputText
            id="email"
            v-model="form.email"
            type="email"
            :placeholder="$t('sk-auth.forgot_password.email_placeholder')"
            :invalid="!!form.errors.email"
            autocomplete="email"
            disabled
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

      <!-- Password -->
      <div class="auth-form__field">
        <label
          for="password"
          class="auth-form__label"
        >{{ $t('sk-auth.reset_password.password_label') }}</label>
        <IconField>
          <InputIcon class="pi pi-lock" />
          <Password
            v-model="form.password"
            input-id="password"
            :input-props="{
              autocomplete: 'new-password',
              'aria-expanded': undefined,
              'aria-haspopup': undefined,
            }"
            :invalid="!!form.errors.password"
            toggle-mask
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

      <!-- Password Confirmation -->
      <div class="auth-form__field">
        <label
          for="password_confirmation"
          class="auth-form__label"
        >{{ $t('sk-auth.reset_password.password_confirmation_label') }}</label>
        <IconField>
          <InputIcon class="pi pi-lock" />
          <Password
            v-model="form.password_confirmation"
            input-id="password_confirmation"
            :input-props="{
              autocomplete: 'new-password',
              'aria-expanded': undefined,
              'aria-haspopup': undefined,
            }"
            :invalid="!!form.errors.password_confirmation"
            :feedback="false"
            toggle-mask
            fluid
          />
        </IconField>
        <small
          v-if="form.errors.password_confirmation"
          class="auth-form__error"
        >
          {{ form.errors.password_confirmation }}
        </small>
      </div>

      <!-- Submit -->
      <Button
        type="submit"
        :label="$t('sk-auth.reset_password.submit')"
        icon="pi pi-refresh"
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
