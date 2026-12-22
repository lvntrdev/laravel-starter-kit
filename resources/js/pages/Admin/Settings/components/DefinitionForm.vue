<script setup lang="ts">
    /**
     * Create / edit form of one definition entry (one label per interface
     * language). Key and value are fixed once the entry exists, so the edit form
     * does not show them as fields.
     *
     * The endpoints return ApiResponse JSON, so SkForm runs in external
     * (v-model) mode, like ContentLanguageForm.
     */
    import { useApi } from '@/composables/useApi';
    import type { TagColor, TagSeverity } from '@lvntr/components/DatatableBuilder/core/types';
    import { FB } from '@lvntr/components/FormBuilder/core';
    import SkForm from '@lvntr/components/FormBuilder/SkForm.vue';
    import { trans } from 'laravel-vue-i18n';
    import { Button } from 'primevue';
    import { computed, ref } from 'vue';
    import { DEFINITIONS_URL, type DefinitionEntry } from './definitions';

    interface Props {
        /** Interface languages: { code: name }. */
        languages: Record<string, string>;
        /** Target list. Null opens the form for a new list. */
        dictionaryKey?: string | null;
        /** Entry to edit. Null creates one. */
        entry?: DefinitionEntry | null;
        /** A system entry cannot be switched off, so its toggle is left out. */
        isSystem?: boolean;
        /** Called with the list key once the entry is stored. */
        onSaved?: (key: string) => void;
        onCancel?: () => void;
    }

    const props = withDefaults(defineProps<Props>(), {
        dictionaryKey: null,
        entry: null,
        isSystem: false,
        onSaved: undefined,
        onCancel: undefined,
    });

    const SEVERITIES: Array<TagSeverity | TagColor> = [
        'success', 'info', 'warn', 'danger', 'secondary', 'contrast',
        'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'blue',
        'indigo', 'violet', 'purple', 'fuchsia', 'pink', 'rose', 'slate',
    ];

    const api = useApi();
    const loading = ref(false);
    const errors = ref<Record<string, string>>({});

    const labelField = (locale: string): string => `label_${locale}`;

    const form = ref<Record<string, unknown>>({
        key: props.dictionaryKey ?? '',
        value: '',
        severity: props.entry?.severity ?? null,
        icon: props.entry?.icon ?? '',
        is_active: props.entry?.is_active ?? true,
        ...Object.fromEntries(
            Object.keys(props.languages).map((locale) => [labelField(locale), props.entry?.labels[locale] ?? '']),
        ),
    });

    const severityOptions = computed(() => {
        const current = props.entry?.severity;
        // A seeder may use a combination the list does not offer ("green,soft"): keep it.
        const values: string[] = current && !(SEVERITIES as string[]).includes(current)
            ? [current, ...SEVERITIES]
            : [...SEVERITIES];

        return [
            { label: trans('sk-definitions.fields.severity_none'), value: null },
            ...values.map((value) => ({ label: value, value })),
        ];
    });

    const formConfig = computed(() =>
        FB.form()
            .layout('vertical')
            .cols(2)
            .inDialog(true)
            .isCard(false)
            .addFields(
                ...(props.dictionaryKey === null
                    ? [
                          FB.inputText()
                              .key('key')
                              .label('sk-definitions.fields.key')
                              .hint(trans('sk-definitions.fields.key_hint'))
                              .required()
                              .colSpan(2),
                      ]
                    : []),
                ...(props.entry === null
                    ? [
                          FB.inputText()
                              .key('value')
                              .label('sk-definitions.fields.value')
                              .hint(trans('sk-definitions.fields.value_hint'))
                              .required()
                              .colSpan(2),
                      ]
                    : []),
                ...Object.entries(props.languages).map(([locale, name]) =>
                    FB.inputText()
                        .key(labelField(locale))
                        .label(`${trans('sk-definitions.fields.label')} (${name})`)
                        .required(),
                ),
                FB.select()
                    .key('severity')
                    .label('sk-definitions.fields.severity')
                    .options(severityOptions.value)
                    .filter(true)
                    .optional(),
                FB.inputText()
                    .key('icon')
                    .label('sk-definitions.fields.icon')
                    .hint(trans('sk-definitions.fields.icon_hint'))
                    .optional(),
                ...(props.isSystem
                    ? []
                    : [
                          FB.toggleSwitch()
                              .key('is_active')
                              .label('sk-definitions.fields.is_active')
                              .description('sk-definitions.fields.is_active_hint')
                              .default(true)
                              .colSpan(2),
                      ]),
            )
            .build(),
    );

    async function handleSubmit(): Promise<void> {
        errors.value = {};
        loading.value = true;

        const payload: Record<string, unknown> = {
            labels: Object.fromEntries(
                Object.keys(props.languages).map((locale) => [locale, form.value[labelField(locale)]]),
            ),
            severity: form.value.severity || null,
            icon: form.value.icon || null,
            is_active: form.value.is_active,
        };

        try {
            let key = props.dictionaryKey ?? '';

            if (props.entry) {
                await api.put(`${DEFINITIONS_URL}/${props.entry.id}`, payload);
            } else {
                // The stored spelling can differ from the typed one ("Department").
                ({ key } = await api.post<{ key: string }>(DEFINITIONS_URL, {
                    ...payload,
                    key: form.value.key,
                    value: form.value.value,
                }));
            }

            props.onSaved?.(key);
        } catch (err: unknown) {
            // useApi already showed the toast; put field errors next to their field.
            const fields = (err as { body?: { errors?: Record<string, string[]> } }).body?.errors ?? {};
            errors.value = Object.fromEntries(
                Object.entries(fields).map(([field, messages]) => [
                    field.replace(/^labels\./, 'label_'),
                    messages[0] ?? '',
                ]),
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
                :label="props.entry ? $t('sk-button.update') : $t('sk-button.create')"
                :icon="props.entry ? 'pi pi-check' : 'pi pi-plus'"
                :loading="loading"
                @click="handleSubmit"
            />
        </template>
    </SkForm>
</template>
