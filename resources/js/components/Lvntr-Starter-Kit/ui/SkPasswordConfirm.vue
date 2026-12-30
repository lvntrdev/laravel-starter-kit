<script setup lang="ts">
    /**
     * SkPasswordConfirm
     *
     * Runs a request the server only accepts after a recent password confirmation
     * (`password.confirm` routes), and asks for the password when it is needed.
     *
     *   <SkPasswordConfirm ref="passwordConfirm" />
     *   await passwordConfirm.value.run(() => api.delete(url));
     */
    import { trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import Dialog from 'primevue/dialog';
    import Password from 'primevue/password';
    import { onBeforeUnmount, ref, useId } from 'vue';
    import { ApiError } from '@/composables/useApi';
    import { withBasePath } from '@/composables/useBasePath';
    import { getXsrfToken } from '@/composables/useCsrf';
    import { protectedRequestMessage } from './passwordConfirm';

    defineOptions({ name: 'SkPasswordConfirm' });

    /** The dialog opened: release what is locked, so closing it can return the focus. */
    const emit = defineEmits<{ ask: [] }>();

    const inputId = `confirm_password_${useId()}`;

    const visible = ref(false);
    const password = ref('');
    const passwordError = ref('');
    const processing = ref(false);

    let disposed = false;
    /** Answers the `ask()` that is waiting for the dialog. */
    let settle: ((confirmed: boolean) => void) | null = null;

    /**
     * Resolves with true once the task has run and with false when the user backed
     * out. Rejects with whatever the status check or the task threw.
     */
    async function run(task: () => unknown): Promise<boolean> {
        const status = await fortify<{ confirmed: boolean }>('GET', '/user/confirmed-password-status');
        let confirmed = !disposed && (status.confirmed || (await ask()));

        while (confirmed) {
            try {
                await task();
                return true;
            } catch (error) {
                if (!(error instanceof ApiError) || error.status !== 423) throw error;
                // The confirmation ran out between the check and the request.
                confirmed = await ask();
            }
        }

        return false;
    }

    function ask(): Promise<boolean> {
        settle?.(false);
        if (disposed) return Promise.resolve(false);

        password.value = '';
        passwordError.value = '';
        visible.value = true;
        emit('ask');

        return new Promise((resolve) => (settle = resolve));
    }

    function close(confirmed: boolean): void {
        visible.value = false;
        settle?.(confirmed);
        settle = null;
    }

    async function submit(): Promise<void> {
        if (processing.value) return;

        const asked = settle;
        processing.value = true;
        passwordError.value = '';

        try {
            await fortify('POST', '/user/confirm-password', { password: password.value });
            // Closed while the password was being checked: the user backed out.
            if (settle === asked) close(true);
        } catch (error) {
            if (settle !== asked) return;
            const serverMessage = error instanceof ApiError ? error.body.errors?.password?.[0] : undefined;
            passwordError.value = serverMessage ?? protectedRequestMessage(error);
        } finally {
            processing.value = false;
        }
    }

    /**
     * Fortify's own endpoints answer without the kit's response envelope, which
     * useApi() requires.
     */
    async function fortify<T>(method: 'GET' | 'POST', path: string, payload?: Record<string, unknown>): Promise<T> {
        const response = await fetch(withBasePath(path), {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': getXsrfToken(),
                ...(payload ? { 'Content-Type': 'application/json' } : {}),
            },
            body: payload ? JSON.stringify(payload) : undefined,
        });
        // A confirmed password is answered with an empty 201.
        const body = await response.json().catch(() => ({}));

        if (!response.ok) throw new ApiError(response.status, body);

        return body as T;
    }

    onBeforeUnmount(() => {
        disposed = true;
        close(false);
    });

    defineExpose({ run });
</script>

<template>
    <!-- Own <Dialog>, not useDialog(): that one is a single global host. -->
    <Dialog
        :visible="visible"
        :header="trans('sk-profile.confirm_password_title')"
        modal
        :style="{ width: '25rem' }"
        :breakpoints="{ '480px': '95vw' }"
        @update:visible="(value: boolean) => !value && close(false)"
    >
        <p class="mb-4 text-sm text-surface-500 dark:text-surface-400">
            {{ trans('sk-profile.confirm_password_message') }}
        </p>

        <form @submit.prevent="submit">
            <div class="flex flex-col gap-1">
                <label :for="inputId" class="text-sm font-medium text-surface-700 dark:text-surface-300">
                    {{ trans('sk-common.password') }}
                </label>
                <!-- PrimeVue sets aria-expanded/aria-haspopup for its strength overlay even with
                     feedback off; a password textbox may not carry them (axe aria-allowed-attr). -->
                <Password
                    v-model="password"
                    :input-id="inputId"
                    :input-props="{
                        autocomplete: 'current-password',
                        'aria-describedby': passwordError ? `${inputId}_error` : undefined,
                        'aria-expanded': undefined,
                        'aria-haspopup': undefined,
                    }"
                    :invalid="!!passwordError"
                    :feedback="false"
                    toggle-mask
                    fluid
                    autofocus
                />
                <small v-if="passwordError" :id="`${inputId}_error`" class="text-red-600 dark:text-red-400">
                    {{ passwordError }}
                </small>
            </div>

            <div class="sk-dlg__form-actions mt-4 flex justify-end gap-2">
                <Button type="button" :label="trans('sk-button.cancel')" severity="secondary" outlined @click="close(false)" />
                <Button type="submit" :label="trans('sk-button.confirm')" icon="pi pi-lock" :loading="processing" />
            </div>
        </form>
    </Dialog>
</template>
