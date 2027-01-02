<script setup lang="ts">
    import { Link, useForm } from '@inertiajs/vue3';
    import AuthLayout from '@/layouts/AuthLayout.vue';
    import { withBasePath } from '@/composables/useBasePath';
    import userPassword from '@/routes/user-password';

    const form = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submit = () => {
        form.put(userPassword.update.url(), {
            preserveScroll: true,
            errorBag: 'updatePassword',
            onFinish: () => form.reset('current_password', 'password', 'password_confirmation'),
        });
    };
</script>

<template>
  <AuthLayout :title="$t('sk-auth.password_expired_page.title')">
    <template #header>
      <h2 class="auth-title">
        {{ $t('sk-auth.password_expired_page.heading') }}
      </h2>
      <p class="auth-subtitle">
        {{ $t('sk-auth.password_expired_page.subtitle') }}
      </p>
    </template>

    <form
      class="auth-form"
      @submit.prevent="submit"
    >
      <!-- Current Password -->
      <div class="auth-form__field">
        <label
          for="current_password"
          class="auth-form__label"
        >
          {{ $t('sk-auth.password_expired_page.current_password_label') }}
        </label>
        <IconField>
          <InputIcon class="pi pi-lock" />
          <Password
            v-model="form.current_password"
            input-id="current_password"
            :input-props="{
              autocomplete: 'current-password',
              'aria-expanded': undefined,
              'aria-haspopup': undefined,
            }"
            :invalid="!!form.errors.current_password"
            :feedback="false"
            toggle-mask
            autofocus
            fluid
          />
        </IconField>
        <small
          v-if="form.errors.current_password"
          class="auth-form__error"
        >
          {{ form.errors.current_password }}
        </small>
      </div>

      <!-- New Password -->
      <div class="auth-form__field">
        <label
          for="password"
          class="auth-form__label"
        >
          {{ $t('sk-auth.password_expired_page.password_label') }}
        </label>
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

      <!-- New Password Confirmation -->
      <div class="auth-form__field">
        <label
          for="password_confirmation"
          class="auth-form__label"
        >
          {{ $t('sk-auth.password_expired_page.password_confirmation_label') }}
        </label>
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
        :label="$t('sk-auth.password_expired_page.submit')"
        icon="pi pi-refresh"
        :loading="form.processing"
        class="auth-form__submit"
      />
    </form>

    <template #footer>
      <Link
        :href="withBasePath('/logout')"
        method="post"
        as="button"
        class="auth-link"
      >
        {{ $t('sk-auth.password_expired_page.logout') }}
      </Link>
    </template>
  </AuthLayout>
</template>
