<script setup lang="ts">
    import { computed, ref } from 'vue';
    import { Link, useForm, usePage } from '@inertiajs/vue3';
    import { ServerError, UserCancelledError, type PasskeyError } from '@laravel/passkeys';
    import { usePasskeyVerify } from '@laravel/passkeys/vue';
    import { trans } from 'laravel-vue-i18n';
    import AuthLayout from '@/layouts/AuthLayout.vue';
    import { withBasePath } from '@/composables/useBasePath';
    import SkSocialLogin from '@lvntr/components/ui/SkSocialLogin.vue';
    import TurnstileWidget from '@lvntr/components/ui/TurnstileWidget.vue';

    interface Props {
        status?: string;
    }

    const props = defineProps<Props>();
    const page = usePage<{ features: { registration: boolean; password_reset: boolean; passkeys?: boolean } }>();
    const turnstileRef = ref<InstanceType<typeof TurnstileWidget>>();

    const form = useForm({
        email: '',
        password: '',
        remember: false,
        cf_turnstile_response: '',
    });

    const submit = () => {
        form.post(withBasePath('/login'), {
            onFinish: () => {
                form.reset('password');
                turnstileRef.value?.reset();
            },
        });
    };

    // ── Passkey sign-in ──────────────────────────────────────────────────────────

    const passkeyMessage = ref('');
    // Stays on after success, so the button cannot be pressed while the next page loads.
    const passkeyAccepted = ref(false);

    const {
        verify: verifyPasskey,
        isLoading: passkeyLoading,
        isSupported: passkeySupported,
    } = usePasskeyVerify({
        // The client's own defaults ignore a sub-path deploy.
        routes: {
            options: withBasePath('/passkeys/login/options'),
            submit: withBasePath('/passkeys/login'),
        },
        remember: () => form.remember,
        onSuccess: (response) => {
            passkeyAccepted.value = true;
            // A full load: the session and its CSRF token are new.
            window.location.assign(response.redirect ?? withBasePath('/'));
        },
        onError: (error) => {
            passkeyMessage.value = passkeyErrorMessage(error);
        },
    });

    const showPasskey = computed(() => page.props.features.passkeys === true && passkeySupported.value);

    function signInWithPasskey() {
        passkeyMessage.value = '';
        // An Inertia login or logout leaves a dead token in this tag, and the client
        // prefers it over the XSRF cookie, which is always current.
        document.querySelector('meta[name="csrf-token"]')?.remove();
        verifyPasskey();
    }

    // The client's messages are English only, so each case gets a translated one.
    function passkeyErrorMessage(error: PasskeyError): string {
        if (error instanceof UserCancelledError) return '';

        const status = error instanceof ServerError ? error.status : null;
        if (status === 429) return trans('sk-auth.login.passkey.throttled');
        if (status === 419) return trans('sk-auth.login.passkey.expired');

        return trans('sk-auth.login.passkey.failed');
    }
</script>

<template>
  <AuthLayout :title="$t('sk-auth.login.title')">
    <template #header>
      <h2 class="auth-title">
        {{ $t('sk-auth.login.heading') }}
      </h2>
      <p class="auth-subtitle">
        {{ $t('sk-auth.login.subtitle') }}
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
        >{{ $t('sk-auth.login.email_label') }}</label>
        <IconField class="auth-input">
          <InputIcon class="auth-input__icon pi pi-envelope" />
          <InputText
            id="email"
            v-model="form.email"
            type="email"
            :placeholder="$t('sk-auth.login.email_placeholder')"
            :invalid="!!form.errors.email"
            :aria-describedby="form.errors.email ? 'email-error' : undefined"
            autocomplete="email"
            autofocus
            fluid
            class="auth-input__control"
          />
        </IconField>
        <small
          v-if="form.errors.email"
          id="email-error"
          class="auth-form__error"
        >
          {{ form.errors.email }}
        </small>
      </div>

      <!-- Password -->
      <div class="auth-form__field">
        <div class="auth-form__row">
          <label
            for="password"
            class="auth-form__label"
          >{{ $t('sk-auth.login.password_label') }}</label>
          <Link
            v-if="page.props.features.password_reset"
            :href="withBasePath('/forgot-password')"
            class="auth-link"
          >
            {{ $t('sk-auth.login.forgot_password_link') }}
          </Link>
        </div>
        <IconField class="auth-input auth-input--password">
          <InputIcon class="auth-input__icon pi pi-lock" />
          <!-- PrimeVue sets aria-expanded/aria-haspopup for its strength overlay even with
               feedback off; a password textbox may not carry them (axe aria-allowed-attr). -->
          <Password
            v-model="form.password"
            input-id="password"
            :input-props="{
              autocomplete: 'current-password',
              'aria-describedby': form.errors.password ? 'password-error' : undefined,
              'aria-expanded': undefined,
              'aria-haspopup': undefined,
            }"
            :invalid="!!form.errors.password"
            :feedback="false"
            toggle-mask
            fluid
            input-class="auth-input__control auth-input__control--password"
            class="auth-password"
          />
        </IconField>
        <small
          v-if="form.errors.password"
          id="password-error"
          class="auth-form__error"
        >
          {{ form.errors.password }}
        </small>
      </div>

      <!-- Remember -->
      <div class="auth-form__options">
        <div class="auth-remember">
          <Checkbox
            v-model="form.remember"
            input-id="remember"
            :binary="true"
          />
          <label
            for="remember"
            class="auth-remember__label"
          >{{ $t('sk-auth.login.remember') }}</label>
        </div>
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
        :label="$t('sk-auth.login.submit')"
        icon="pi pi-arrow-right"
        icon-pos="right"
        :loading="form.processing"
        class="auth-form__submit"
      />

      <!-- Passkey -->
      <div
        v-if="showPasskey"
        class="auth-form__field"
      >
        <Button
          type="button"
          :label="$t('sk-auth.login.passkey.submit')"
          icon="pi pi-key"
          severity="secondary"
          outlined
          :loading="passkeyLoading || passkeyAccepted"
          :disabled="form.processing"
          class="auth-form__submit"
          @click="signInWithPasskey"
        />
        <div aria-live="polite">
          <small
            v-if="passkeyMessage"
            class="auth-form__error"
          >
            {{ passkeyMessage }}
          </small>
        </div>
      </div>

      <SkSocialLogin />
    </form>

    <template
      v-if="page.props.features.registration"
      #footer
    >
      <span>{{ $t('sk-auth.login.no_account') }}</span>
      {{ ' ' }}
      <Link
        :href="withBasePath('/register')"
        class="auth-link"
      >
        {{ $t('sk-auth.login.create_account') }}
      </Link>
    </template>
  </AuthLayout>
</template>
