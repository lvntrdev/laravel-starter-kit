<script setup lang="ts">
    import { useForm } from '@inertiajs/vue3';
    import { ref } from 'vue';
    import AuthLayout from '@/layouts/AuthLayout.vue';
    import { withBasePath } from '@/composables/useBasePath';

    const useRecoveryCode = ref(false);

    const form = useForm({
        code: '',
        recovery_code: '',
    });

    const submit = () => {
        form.post(withBasePath('/two-factor-challenge'), {
            onFinish: () => form.reset(),
        });
    };

    const toggleRecovery = () => {
        useRecoveryCode.value = !useRecoveryCode.value;
        form.reset();
        form.clearErrors();
    };
</script>

<template>
  <AuthLayout :title="$t('sk-auth.two_factor.title')">
    <template #header>
      <h2 class="auth-title">
        {{ $t('sk-auth.two_factor.heading') }}
      </h2>
      <p class="auth-subtitle">
        {{
          useRecoveryCode
            ? $t('sk-auth.two_factor.recovery_subtitle')
            : $t('sk-auth.two_factor.subtitle')
        }}
      </p>
    </template>
    <form
      class="auth-form"
      @submit.prevent="submit"
    >
      <!-- TOTP Code -->
      <div
        v-if="!useRecoveryCode"
        class="auth-form__field"
      >
        <InputOtp
          v-model="form.code"
          :length="6"
          :invalid="!!form.errors.code"
          integer-only
          fluid
        />
        <small
          v-if="form.errors.code"
          class="auth-form__error"
        >
          {{ form.errors.code }}
        </small>
      </div>

      <!-- Recovery Code -->
      <div
        v-else
        class="auth-form__field"
      >
        <label
          for="recovery_code"
          class="auth-form__label"
        >{{ $t('sk-auth.two_factor.recovery_code_label') }}</label>
        <InputText
          id="recovery_code"
          v-model="form.recovery_code"
          type="text"
          placeholder="xxxxx-xxxxx"
          :invalid="!!form.errors.recovery_code"
          autocomplete="one-time-code"
          autofocus
          fluid
        />
        <small
          v-if="form.errors.recovery_code"
          class="auth-form__error"
        >
          {{ form.errors.recovery_code }}
        </small>
      </div>

      <!-- Submit -->
      <Button
        type="submit"
        :label="$t('sk-auth.two_factor.submit')"
        icon="pi pi-shield"
        :loading="form.processing"
        class="auth-form__submit"
      />
    </form>

    <template #footer>
      <a
        href="#"
        class="auth-link"
        @click.prevent="toggleRecovery"
      >
        {{ useRecoveryCode ? $t('sk-auth.two_factor.use_code') : $t('sk-auth.two_factor.use_recovery_code') }}
      </a>
    </template>
  </AuthLayout>
</template>
