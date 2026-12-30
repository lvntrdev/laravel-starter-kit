<script setup lang="ts">
    import { router } from '@inertiajs/vue3';
    import { PasskeyExistsError, Passkeys, ServerError, UserCancelledError } from '@laravel/passkeys';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import { formatDate } from '@lvntr/components/utils/datetime';
    import axios from 'axios';
    import { trans } from 'laravel-vue-i18n';
    import { withBasePath } from '@/composables/useBasePath';
    import { useConfirm } from '@/composables/useConfirm';

    export interface PasskeyItem {
        id: number;
        name: string;
        authenticator: string | null;
        created_at: string | null;
        last_used_at: string | null;
    }

    interface Props {
        passkeys: PasskeyItem[];
    }

    defineProps<Props>();

    /** A request the server only accepts after a recent password confirmation. */
    interface ProtectedTask {
        key: 'add' | number;
        execute: () => Promise<void>;
    }

    const { confirmAction } = useConfirm();

    // Null until mounted: the server cannot know what the browser supports.
    const supported = ref<boolean | null>(null);
    const name = ref('');
    const nameError = ref('');
    const busyKey = ref<ProtectedTask['key'] | null>(null);
    const successMessage = ref('');
    const errorMessage = ref('');

    onMounted(() => {
        supported.value = Passkeys.isSupported();
    });

    // Closes a browser prompt that is still open when the user leaves the tab.
    onUnmounted(() => Passkeys.cancel());

    function submitAdd() {
        const passkeyName = name.value.trim();
        // Checked here because the server sees the name only after the device has stored the passkey.
        nameError.value = passkeyName === '' ? trans('sk-profile.passkeys_name_required') : '';
        if (nameError.value) return;

        start({ key: 'add', execute: () => addPasskey(passkeyName) });
    }

    async function addPasskey(passkeyName: string) {
        // An Inertia login or logout leaves a dead token in this tag, and the client
        // prefers it over the XSRF cookie, which is always current.
        document.querySelector('meta[name="csrf-token"]')?.remove();

        await Passkeys.register({
            name: passkeyName,
            // The client's own defaults ignore a sub-path deploy.
            routes: {
                options: withBasePath('/user/passkeys/options'),
                submit: withBasePath('/user/passkeys'),
            },
        });

        name.value = '';
        successMessage.value = trans('sk-profile.passkeys_added');
        refresh();
    }

    function confirmDelete(passkey: PasskeyItem) {
        confirmAction({
            header: trans('sk-profile.passkeys_delete_title'),
            message: trans('sk-profile.passkeys_delete_message', { name: passkey.name }),
            icon: 'pi pi-trash',
            acceptLabel: trans('sk-button.delete'),
            acceptClass: 'p-button-danger',
            onAccept: () => start({ key: passkey.id, execute: () => deletePasskey(passkey.id) }),
        });
    }

    async function deletePasskey(id: number) {
        try {
            await axios.delete(withBasePath(`/user/passkeys/${id}`));
        } catch (error) {
            // Deleted in another tab, or the feature was switched off and the passkey
            // still exists: show the current state instead of claiming success.
            if (statusOf(error) === 404) refresh();
            throw error;
        }

        successMessage.value = trans('sk-profile.passkeys_deleted');
        refresh();
    }

    function refresh() {
        router.reload({ only: ['passkeys'] });
    }

    /** Runs the task, asking for the password first when the last confirmation is too old. */
    function start(task: ProtectedTask) {
        return run(task, async () => {
            const { data } = await axios.get<{ confirmed: boolean }>(withBasePath('/user/confirmed-password-status'));

            if (data.confirmed) {
                await task.execute();
            } else {
                askForPassword(task);
            }
        });
    }

    async function run(task: ProtectedTask, work: () => Promise<void>) {
        if (busyKey.value !== null) return;

        busyKey.value = task.key;
        successMessage.value = '';
        errorMessage.value = '';

        try {
            await work();
        } catch (error) {
            if (statusOf(error) === 423) {
                // The confirmation ran out between the check and the request.
                askForPassword(task);
            } else {
                errorMessage.value = messageFor(error);
            }
        } finally {
            busyKey.value = null;
        }
    }

    function statusOf(error: unknown): number | undefined {
        if (error instanceof ServerError) return error.status;

        return axios.isAxiosError(error) ? error.response?.status : undefined;
    }

    // The client's messages are English only, so each case gets a translated one.
    function messageFor(error: unknown): string {
        if (error instanceof UserCancelledError) return '';
        if (error instanceof PasskeyExistsError) return trans('sk-profile.passkeys_exists');

        const status = statusOf(error);
        if (status === 429) return trans('sk-profile.passkeys_throttled');
        if (status === 419) return trans('sk-profile.passkeys_expired');

        return trans('sk-profile.passkeys_failed');
    }

    // ── Password Confirmation Dialog ─────────────────────────────────────────────

    const showPasswordDialog = ref(false);
    const password = ref('');
    const passwordError = ref('');
    const passwordProcessing = ref(false);
    const pendingTask = shallowRef<ProtectedTask | null>(null);

    function askForPassword(task: ProtectedTask) {
        pendingTask.value = task;
        password.value = '';
        passwordError.value = '';
        showPasswordDialog.value = true;
    }

    async function submitPassword() {
        if (passwordProcessing.value) return;

        const task = pendingTask.value;
        passwordProcessing.value = true;
        passwordError.value = '';

        try {
            await axios.post(withBasePath('/user/confirm-password'), { password: password.value });
        } catch (error) {
            const serverMessage = axios.isAxiosError<{ errors?: { password?: string[] } }>(error)
                ? error.response?.data?.errors?.password?.[0]
                : undefined;
            passwordError.value = serverMessage ?? messageFor(error);
            return;
        } finally {
            passwordProcessing.value = false;
        }

        // Closed while the password was being checked: the user backed out.
        if (!task || !showPasswordDialog.value) return;

        showPasswordDialog.value = false;
        await run(task, task.execute);
    }
</script>

<template>
  <div>
    <SkCard>
      <template #title>
        {{ $t('sk-profile.passkeys_title') }}
      </template>
      <template #subtitle>
        {{ $t('sk-profile.passkeys_subtitle') }}
      </template>
      <template #content>
        <div>
          <ul
            v-if="passkeys.length"
            role="list"
            class="space-y-3"
          >
            <li
              v-for="passkey in passkeys"
              :key="passkey.id"
              :aria-labelledby="`passkey-name-${passkey.id}`"
              class="flex items-center gap-3 rounded-lg border border-surface-200 px-4 py-3 dark:border-surface-700"
            >
              <div class="min-w-0 flex-1">
                <p
                  :id="`passkey-name-${passkey.id}`"
                  class="text-sm font-semibold break-words text-surface-900 dark:text-surface-100"
                >
                  {{ passkey.name }}
                </p>
                <p class="mt-0.5 text-xs text-surface-500 dark:text-surface-400">
                  <template v-if="passkey.authenticator">
                    {{ passkey.authenticator }} ·
                  </template>
                  <template v-if="passkey.created_at">
                    {{ $t('sk-profile.passkeys_added_at', { date: formatDate(passkey.created_at) }) }} ·
                  </template>
                  {{
                    passkey.last_used_at
                      ? $t('sk-profile.passkeys_last_used_at', { date: formatDate(passkey.last_used_at) })
                      : $t('sk-profile.passkeys_never_used')
                  }}
                </p>
              </div>
              <Button
                :label="$t('sk-button.delete')"
                :aria-label="$t('sk-profile.passkeys_delete_named', { name: passkey.name })"
                icon="pi pi-trash"
                severity="danger"
                size="small"
                text
                :loading="busyKey === passkey.id"
                :disabled="busyKey !== null"
                @click="confirmDelete(passkey)"
              />
            </li>
          </ul>
          <p
            v-else
            class="text-sm text-surface-500 dark:text-surface-400"
          >
            {{ $t('sk-profile.passkeys_empty') }}
          </p>

          <div
            aria-live="polite"
            class="text-sm"
          >
            <p
              v-if="successMessage"
              class="mt-4 text-green-700 dark:text-green-400"
            >
              {{ successMessage }}
            </p>
            <p
              v-if="errorMessage"
              class="mt-4 text-red-600 dark:text-red-400"
            >
              {{ errorMessage }}
            </p>
          </div>

          <!-- Full-bleed footer: -mx-6 / -mb-[22px] cancel SkCard body padding -->
          <div
            class="-mx-6 -mb-[22px] mt-5 border-t border-surface-200 px-6 py-[14px] dark:border-surface-700"
          >
            <p
              v-if="supported === false"
              class="flex items-start gap-2 text-sm text-surface-500 dark:text-surface-400"
            >
              <i class="pi pi-info-circle mt-0.5" />
              {{ $t('sk-profile.passkeys_unsupported') }}
            </p>
            <form
              v-else
              novalidate
              @submit.prevent="submitAdd"
            >
              <label
                for="passkey_name"
                class="text-sm font-medium text-surface-700 dark:text-surface-300"
              >
                {{ $t('sk-profile.passkeys_name_label') }}
              </label>
              <div class="mt-1 flex flex-wrap items-center gap-3">
                <InputText
                  id="passkey_name"
                  v-model="name"
                  :placeholder="$t('sk-profile.passkeys_name_placeholder')"
                  :invalid="!!nameError"
                  :aria-describedby="nameError ? 'passkey_name_error' : undefined"
                  maxlength="255"
                  autocomplete="off"
                  required
                  class="w-full sm:w-72"
                />
                <Button
                  type="submit"
                  :label="$t('sk-profile.passkeys_add')"
                  icon="pi pi-plus"
                  :loading="busyKey === 'add'"
                  :disabled="busyKey !== null"
                />
              </div>
              <small
                v-if="nameError"
                id="passkey_name_error"
                class="mt-1 block text-red-600 dark:text-red-400"
              >
                {{ nameError }}
              </small>
            </form>
          </div>
        </div>
      </template>
    </SkCard>

    <!-- Password Confirmation Dialog -->
    <Dialog
      v-model:visible="showPasswordDialog"
      :header="$t('sk-profile.confirm_password_title')"
      modal
      :style="{ width: '25rem' }"
    >
      <p class="mb-4 text-sm text-surface-500 dark:text-surface-400">
        {{ $t('sk-profile.confirm_password_message') }}
      </p>

      <form @submit.prevent="submitPassword">
        <div class="flex flex-col gap-1">
          <label
            for="confirm_password_passkeys"
            class="text-sm font-medium text-surface-700 dark:text-surface-300"
          >
            {{ $t('sk-common.password') }}
          </label>
          <Password
            v-model="password"
            input-id="confirm_password_passkeys"
            :input-props="{
              autocomplete: 'current-password',
              'aria-describedby': passwordError ? 'confirm_password_passkeys_error' : undefined,
              'aria-expanded': undefined,
              'aria-haspopup': undefined,
            }"
            :invalid="!!passwordError"
            :feedback="false"
            toggle-mask
            fluid
            autofocus
          />
          <small
            v-if="passwordError"
            id="confirm_password_passkeys_error"
            class="text-red-600 dark:text-red-400"
          >
            {{ passwordError }}
          </small>
        </div>

        <div class="sk-dlg__form-actions mt-4 flex justify-end gap-2">
          <Button
            type="button"
            :label="$t('sk-button.cancel')"
            severity="secondary"
            outlined
            @click="showPasswordDialog = false"
          />
          <Button
            type="submit"
            :label="$t('sk-button.confirm')"
            icon="pi pi-lock"
            :loading="passwordProcessing"
          />
        </div>
      </form>
    </Dialog>
  </div>
</template>
