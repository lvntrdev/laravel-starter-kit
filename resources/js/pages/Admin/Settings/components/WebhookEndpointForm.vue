<script setup lang="ts">
    /**
     * Create / edit form of one webhook endpoint. The endpoints return
     * ApiResponse JSON, so SkForm runs in external (v-model) mode, like
     * DefinitionForm.
     */
    import { useApi } from '@/composables/useApi';
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import { Button } from 'primevue';
    import { ref } from 'vue';
    import { WEBHOOKS_URL, type WebhookEndpoint, type WebhookEvent } from './webhooks';

    interface Props {
        /** Endpoint to edit. Null creates one. */
        endpoint?: WebhookEndpoint | null;
        events: WebhookEvent[];
        /** Called once the endpoint is stored; a new one comes with its signing secret. */
        onSaved?: (secret: string | null) => void;
        onCancel?: () => void;
    }

    const props = withDefaults(defineProps<Props>(), {
        endpoint: null,
        onSaved: undefined,
        onCancel: undefined,
    });

    const api = useApi();
    const loading = ref(false);
    const errors = ref<Record<string, string>>({});

    const form = ref<Record<string, unknown>>({
        name: props.endpoint?.name ?? '',
        url: props.endpoint?.url ?? '',
        events: [...(props.endpoint?.events ?? [])],
        is_active: props.endpoint?.is_active ?? true,
    });

    const formConfig = FB.form()
        .layout('vertical')
        .cols(1)
        .inDialog(true)
        .isCard(false)
        .addFields(
            FB.inputText().key('name').label('sk-webhooks.fields.name').required(),
            FB.inputText()
                .key('url')
                .label('sk-webhooks.fields.url')
                .placeholder('https://')
                .hint('sk-webhooks.fields.url_hint')
                .required(),
            FB.multiselect()
                .key('events')
                .label('sk-webhooks.fields.events')
                .options(props.events.map(({ key, label }) => ({ label, value: key })))
                .filter(true)
                .required(),
            FB.toggleSwitch()
                .key('is_active')
                .label('sk-webhooks.fields.is_active')
                .description('sk-webhooks.fields.is_active_hint')
                .default(true),
        )
        .build();

    async function handleSubmit(): Promise<void> {
        errors.value = {};
        loading.value = true;

        try {
            if (props.endpoint) {
                await api.put(`${WEBHOOKS_URL}/${props.endpoint.id}`, form.value);
                props.onSaved?.(null);
            } else {
                const { secret } = await api.post<{ secret: string }>(WEBHOOKS_URL, form.value);
                props.onSaved?.(secret);
            }
        } catch (err: unknown) {
            // useApi already showed the toast; put field errors next to their field.
            const fields = (err as { body?: { errors?: Record<string, string[]> } }).body?.errors ?? {};
            errors.value = Object.fromEntries(
                Object.entries(fields).map(([field, messages]) => [field, messages[0] ?? '']),
            );
        } finally {
            loading.value = false;
        }
    }
</script>

<template>
    <SkForm v-model="form" :config="formConfig" :errors="errors">
        <template #actions>
            <Button
                type="button"
                :label="$t('sk-button.cancel')"
                severity="secondary"
                outlined
                :disabled="loading"
                @click="props.onCancel?.()"
            />
            <Button
                :label="props.endpoint ? $t('sk-button.update') : $t('sk-webhooks.add_endpoint')"
                :icon="props.endpoint ? 'pi pi-check' : 'pi pi-plus'"
                :loading="loading"
                @click="handleSubmit"
            />
        </template>
    </SkForm>
</template>
