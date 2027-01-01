<!-- resources/js/components/Admin/UserForm.vue -->
<script setup lang="ts">
    import adminUsers from '@/routes/users';
    import { usePage } from '@inertiajs/vue3';
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import { trans } from 'laravel-vue-i18n';

    interface Props {
        userId?: string | null;
        inDialog?: boolean;
        roleOptions?: { label: string; value: string }[];
        timezones?: string[];
    }

    const props = withDefaults(defineProps<Props>(), {
        userId: null,
        inDialog: false,
        roleOptions: () => [],
        timezones: () => [],
    });

    const emit = defineEmits<{
        success: [];
        cancel: [];
    }>();

    const formRef = ref<InstanceType<typeof SkForm>>();
    const page = usePage<{ timezone: string; locale?: string }>();
    const isEdit = computed(() => !!props.userId);
    const isSelf = computed(() => isEdit.value && props.userId === String(page.props.auth?.user?.id ?? ''));
    const editDialog = computed(() => isEdit.value && props.inDialog);
    const passwordOpen = ref(false);
    const showPassword = () => !editDialog.value || passwordOpen.value;
    const needsCurrentPassword = ({ email, password }: Record<string, unknown>) =>
        isSelf.value &&
        ((typeof email === 'string' && email.trim() !== page.props.auth?.user?.email) ||
            (typeof password === 'string' && password !== ''));
    const avatar = computed(() => formRef.value?.remoteData as { avatar_url?: string | null; initials?: string } | null);
    const initials = computed(() => {
        const values = formRef.value?.currentValues;
        const letters = ['first_name', 'last_name']
            .map((key) => Array.from(String(values?.[key] ?? '').trim())[0])
            .join('');
        return letters.toLocaleUpperCase(page.props.locale === 'tr' ? 'tr' : 'en') || avatar.value?.initials;
    });

    function togglePassword() {
        passwordOpen.value = !passwordOpen.value;
        if (!passwordOpen.value) {
            // A collapsed password section must never submit an unseen password.
            formRef.value?.setValue('password', '');
            formRef.value?.setValue('password_confirmation', '');
        }
    }

    watch(
        () => needsCurrentPassword(formRef.value?.currentValues ?? {}),
        (required) => {
            if (!required) formRef.value?.setValue('current_password', '');
        },
    );

    function handleSuccess() {
        if (isSelf.value) {
            void nextTick(() => {
                formRef.value?.setValue('current_password', '');
                formRef.value?.setValue('password', '');
                formRef.value?.setValue('password_confirmation', '');
            });
        }
        emit('success');
    }

    const timezoneOptions = computed(() => [
        {
            label: trans('sk-user.timezone_site_default', { timezone: page.props.timezone }),
            value: null,
        },
        ...props.timezones.map((timezone) => ({ label: timezone, value: timezone })),
    ]);

    const formConfig = computed(() => {
        const builder = FB.form()
            .layout('vertical')
            .cols(2)
            .submit({
                url: isEdit.value ? adminUsers.update.url(props.userId!) : adminUsers.store.url(),
                method: isEdit.value ? 'put' : 'post',
            })
            .inDialog(props.inDialog)
            .actionsPosition('bottom');

        if (isEdit.value) {
            builder.dataUrl(adminUsers.data.url(props.userId!)).dataKey('user');
        }

        if (editDialog.value) {
            builder.actionLabels({ submit: 'sk-user.save_changes' });
        }

        return builder
            .addFields(
                FB.inputText().key('first_name'),
                FB.inputText().key('last_name'),
                FB.inputText().key('email').inputType('email').class('col-span-full'),
                FB.select().key('role').options(props.roleOptions).filter(true),
                FB.select().key('status').default('active').definitionOptions('userStatus'),
                FB.select()
                    .key('timezone')
                    .label('sk-user.timezone')
                    .options(timezoneOptions.value)
                    .placeholder(props.inDialog ? 'sk-user.timezone_default' : 'sk-common.select')
                    .filter(true)
                    .icon('pi pi-clock')
                    .hint(props.inDialog ? 'sk-user.timezone_short_hint' : 'sk-user.timezone_hint')
                    .optional()
                    .default(null)
                    .class('col-span-full'),
                ...(editDialog.value ? [FB.slot().key('passwordToggle').class('col-span-full')] : []),
                FB.password()
                    .key('password')
                    .visible(showPassword)
                    .generator()
                    .required(!isEdit.value)
                    .toggleMask()
                    .hint(isEdit.value ? 'sk-user.password_hint' : undefined)
                    .default(''),
                FB.password()
                    .key('password_confirmation')
                    .visible(showPassword)
                    .required(!isEdit.value)
                    .toggleMask()
                    .default(''),
                ...(isSelf.value
                    ? [
                          FB.password()
                              .key('current_password')
                              .label('sk-profile.current_password')
                              .props({ autocomplete: 'current-password' })
                              .visible(needsCurrentPassword)
                              .toggleMask()
                              .class('col-span-full')
                              .default(''),
                      ]
                    : []),
            )
            .build();
    });

    defineExpose({ reset: () => formRef.value?.reset() });
</script>

<template>
  <div>
    <AvatarUpload
      v-if="isEdit && avatar"
      :avatar-url="avatar.avatar_url"
      :in-dialog-header="editDialog"
      :initials="editDialog ? initials : undefined"
      :upload-url="adminUsers.uploadAvatar.url(userId!)"
      :delete-url="adminUsers.deleteAvatar.url(userId!)"
      :is-card="!inDialog"
      v-bind="inDialog ? {} : { class: 'mb-6 pb-6 border-b border-surface-200 dark:border-surface-700' }"
    />
    <SkForm
      ref="formRef"
      :config="formConfig"
      @success="handleSuccess"
      @cancel="emit('cancel')"
    >
      <template #passwordToggle>
        <button
          type="button"
          class="flex w-full cursor-pointer items-center gap-3 border-t border-surface-200 pt-5 text-sm font-semibold hover:text-primary dark:border-surface-700"
          :aria-expanded="passwordOpen"
          :disabled="formRef?.processing"
          @click="togglePassword"
        >
          <i
            class="pi pi-lock text-muted-color"
            aria-hidden="true"
          />
          {{ $t('sk-user.change_password') }}
          <i
            class="pi ml-auto text-xs"
            :class="passwordOpen ? 'pi-chevron-up' : 'pi-chevron-down'"
            aria-hidden="true"
          />
        </button>
      </template>
    </SkForm>
  </div>
</template>
