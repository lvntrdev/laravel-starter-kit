<script setup lang="ts">
    import { computed, ref } from 'vue';
    import { useForm, usePage } from '@inertiajs/vue3';
    import AuthLayout from '@/layouts/AuthLayout.vue';
    import { withBasePath } from '@/composables/useBasePath';
    import SkSocialLogin, { type SocialLoginProp } from '@lvntr/components/ui/SkSocialLogin.vue';
    import TurnstileWidget from '@lvntr/components/ui/TurnstileWidget.vue';

    const turnstileRef = ref<InstanceType<typeof TurnstileWidget>>();

    // Set when the visitor came back from a provider without an account here.
    const page = usePage<{ socialLogin?: SocialLoginProp }>();
    const linkCancelled = ref(false);
    const pending = computed(() => (linkCancelled.value ? null : (page.props.socialLogin?.pending ?? null)));

    const form = useForm({
        first_name: pending.value?.first_name ?? '',
        last_name: pending.value?.last_name ?? '',
        email: pending.value?.email ?? '',
        password: '',
        password_confirmation: '',
        cf_turnstile_response: '',
    });

    const submit = () => {
        form.transform((data) => ({ ...data, social_token: pending.value?.token })).post(withBasePath('/register'), {
            onFinish: () => {
                form.reset('password', 'password_confirmation');
                turnstileRef.value?.reset();
            },
        });
    };
</script>

<template>
  <AuthLayout :title="$t('sk-auth.register.title')">
    <template #header>
      <h2 class="auth-title">
        {{ $t('sk-auth.register.heading') }}
      </h2>
      <p class="auth-subtitle">
        {{ $t('sk-auth.register.subtitle') }}
      </p>
    </template>

    <Message
      v-if="pending"
      severity="info"
      :closable="false"
      class="mb-6"
    >
      <p>
        {{
          pending.email
            ? $t('sk-auth.social_login.pending_email', { provider: pending.label, email: pending.email })
            : $t('sk-auth.social_login.pending', { provider: pending.label })
        }}
      </p>
      <p class="mt-2">
        {{ $t('sk-auth.social_login.pending_existing', { provider: pending.label }) }}
      </p>
      <Button
        type="button"
        :label="$t('sk-auth.social_login.pending_cancel')"
        severity="secondary"
        size="small"
        outlined
        class="mt-3"
        @click="linkCancelled = true"
      />
    </Message>

    <form
      class="auth-form"
      @submit.prevent="submit"
    >
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div class="auth-form__field">
          <label
            for="first_name"
            class="auth-form__label"
          >{{
            $t('sk-auth.register.first_name_label')
          }}</label>
          <IconField>
            <InputIcon class="pi pi-user" />
            <InputText
              id="first_name"
              v-model="form.first_name"
              type="text"
              :placeholder="$t('sk-auth.register.first_name_placeholder')"
              :invalid="!!form.errors.first_name"
              :aria-describedby="form.errors.first_name ? 'first_name-error' : undefined"
              autocomplete="first_name"
              autofocus
              fluid
            />
          </IconField>
          <small
            v-if="form.errors.first_name"
            id="first_name-error"
            class="auth-form__error"
          >
            {{ form.errors.first_name }}
          </small>
        </div>
        <div class="auth-form__field">
          <label
            for="last_name"
            class="auth-form__label"
          >{{ $t('sk-auth.register.last_name_label') }}</label>
          <IconField>
            <InputIcon class="pi pi-user" />
            <InputText
              id="last_name"
              v-model="form.last_name"
              type="text"
              :placeholder="$t('sk-auth.register.last_name_placeholder')"
              :invalid="!!form.errors.last_name"
              :aria-describedby="form.errors.last_name ? 'last_name-error' : undefined"
              autocomplete="last_name"
              autofocus
              fluid
            />
          </IconField>
          <small
            v-if="form.errors.last_name"
            id="last_name-error"
            class="auth-form__error"
          >
            {{ form.errors.last_name }}
          </small>
        </div>
      </div>

      <!-- Email -->
      <div class="auth-form__field">
        <label
          for="email"
          class="auth-form__label"
        >{{ $t('sk-auth.register.email_label') }}</label>
        <IconField>
          <InputIcon class="pi pi-envelope" />
          <InputText
            id="email"
            v-model="form.email"
            type="email"
            :placeholder="$t('sk-auth.register.email_placeholder')"
            :invalid="!!form.errors.email"
            :aria-describedby="form.errors.email ? 'email-error' : undefined"
            autocomplete="email"
            fluid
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
        <label
          for="password"
          class="auth-form__label"
        >{{ $t('sk-auth.register.password_label') }}</label>
        <IconField>
          <InputIcon class="pi pi-lock" />
          <Password
            v-model="form.password"
            input-id="password"
            :input-props="{
              autocomplete: 'new-password',
              'aria-describedby': form.errors.password ? 'password-error' : undefined,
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
          id="password-error"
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
        >
          {{ $t('sk-auth.register.password_confirmation_label') }}
        </label>
        <IconField>
          <InputIcon class="pi pi-lock" />
          <Password
            v-model="form.password_confirmation"
            input-id="password_confirmation"
            :input-props="{
              autocomplete: 'new-password',
              'aria-describedby': form.errors.password_confirmation
                ? 'password-confirmation-error'
                : undefined,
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
          id="password-confirmation-error"
          class="auth-form__error"
        >
          {{ form.errors.password_confirmation }}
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
        :label="$t('sk-auth.register.submit')"
        icon="pi pi-user-plus"
        :loading="form.processing"
        class="auth-form__submit"
      />

      <SkSocialLogin v-if="!pending" />
    </form>

    <template #footer>
      <span>{{ $t('sk-auth.register.has_account') }}</span>
      {{ ' ' }}
      <a
        :href="withBasePath('/login')"
        class="auth-link"
        @click.prevent="$inertia.visit(withBasePath('/login'))"
      >
        {{ $t('sk-auth.register.sign_in') }}
      </a>
    </template>
  </AuthLayout>
</template>
