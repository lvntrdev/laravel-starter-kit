<script setup lang="ts">
    /**
     * Settings > Definitions: the lists behind selects, filters and tags.
     *
     * A system list is one the code relies on: only the look of its entries can
     * change. Writes need settings.update; the backend enforces both rules, this
     * screen only hides what would be refused.
     */
    import { useApi } from '@/composables/useApi';
    import { useCan } from '@/composables/useCan';
    import { useConfirm } from '@/composables/useConfirm';
    import { useDefinition } from '@/composables/useDefinition';
    import { useDialog } from '@/composables/useDialog';
    import SkCard from '@lvntr/components/ui/SkCard.vue';
    import { getActiveLanguage, trans } from 'laravel-vue-i18n';
    import { Button, Column, DataTable, Message, Select, Tag } from 'primevue';
    import type { DataTableRowReorderEvent } from 'primevue/datatable';
    import { useToast } from 'primevue/usetoast';
    import { computed, onMounted, ref } from 'vue';
    import DefinitionForm from './DefinitionForm.vue';
    import { DEFINITIONS_URL, type DefinitionDictionary, type DefinitionEntry } from './definitions';

    const api = useApi();
    const toast = useToast();
    const dialog = useDialog();
    const { confirmDelete } = useConfirm();
    const { can } = useCan();
    const { invalidate } = useDefinition();

    const languages = ref<Record<string, string>>({});
    const dictionaries = ref<DefinitionDictionary[]>([]);
    const selectedKey = ref<string | null>(null);
    const loading = ref(true);
    const failed = ref(false);
    const reordering = ref(false);

    const selected = computed(() => dictionaries.value.find((d) => d.key === selectedKey.value) ?? null);
    const canEdit = computed(() => can('settings.update'));
    const canChangeEntries = computed(() => canEdit.value && selected.value?.is_system === false);

    function labelOf(entry: DefinitionEntry): string {
        return entry.labels[getActiveLanguage()] ?? Object.values(entry.labels)[0] ?? entry.value;
    }

    async function load(key: string | null = selectedKey.value): Promise<void> {
        loading.value = true;
        failed.value = false;
        try {
            const data = await api.get<{ languages: Record<string, string>; dictionaries: DefinitionDictionary[] }>(
                DEFINITIONS_URL,
            );
            languages.value = data.languages;
            dictionaries.value = data.dictionaries;
            selectedKey.value = (data.dictionaries.find((d) => d.key === key) ?? data.dictionaries[0])?.key ?? null;
        } catch {
            failed.value = true;
        } finally {
            loading.value = false;
        }
    }

    onMounted(() => load());

    function changed(key: string, message: string): void {
        // Selects and tables elsewhere in the panel keep the old list otherwise.
        invalidate(key);
        toast.add({
            severity: 'success',
            summary: trans('sk-definitions.title'),
            detail: message,
            group: 'bc',
            life: 3000,
        });
        void load(key);
    }

    function openForm(header: string, icon: string, dictionaryKey: string | null, entry: DefinitionEntry | null): void {
        dialog.open(
            DefinitionForm,
            {
                languages: languages.value,
                dictionaryKey,
                entry,
                isSystem: entry !== null && selected.value?.is_system === true,
                onSaved: (key: string) => {
                    dialog.close();
                    changed(
                        key,
                        trans(entry ? 'sk-message.updated' : 'sk-message.created', {
                            entity: trans('sk-definitions.entity'),
                        }),
                    );
                },
                onCancel: () => dialog.close(),
            },
            header,
            { width: '640px', icon },
        );
    }

    function remove(entry: DefinitionEntry): void {
        const key = selectedKey.value;
        if (key === null) return;

        confirmDelete(
            async () => {
                try {
                    await api.delete(`${DEFINITIONS_URL}/${entry.id}`);
                    changed(key, trans('sk-message.deleted', { entity: trans('sk-definitions.entity') }));
                } catch {
                    // useApi already showed the error.
                }
            },
            trans('sk-definitions.delete_confirm', { name: labelOf(entry) }),
        );
    }

    async function saveOrder(items: DefinitionEntry[]): Promise<void> {
        const dictionary = selected.value;
        if (!dictionary || reordering.value) return;

        dictionary.items = items;
        reordering.value = true;
        try {
            await api.put(`${DEFINITIONS_URL}/order`, {
                key: dictionary.key,
                values: items.map((item) => item.value),
            });
            invalidate(dictionary.key);
        } catch {
            // Someone else changed the list, or the request failed: show the stored order.
            await load(dictionary.key);
        } finally {
            reordering.value = false;
        }
    }

    function move(index: number, step: 1 | -1): void {
        const items = [...(selected.value?.items ?? [])];
        const [entry] = items.splice(index, 1);
        if (!entry) return;
        items.splice(index + step, 0, entry);
        void saveOrder(items);
    }
</script>

<template>
    <SkCard flush>
        <template #title>{{ $t('sk-definitions.title') }}</template>
        <template #subtitle>{{ $t('sk-definitions.subtitle') }}</template>
        <template v-if="canEdit" #actions>
            <Button
                :label="$t('sk-definitions.new_dictionary')"
                icon="pi pi-plus"
                size="small"
                outlined
                :disabled="Object.keys(languages).length === 0"
                @click="openForm(trans('sk-definitions.new_dictionary'), 'pi pi-plus', null, null)"
            />
        </template>
        <template #content>
            <div v-if="loading && dictionaries.length === 0" class="flex justify-center p-10">
                <i class="pi pi-spin pi-spinner text-2xl text-surface-400" aria-hidden="true" />
            </div>

            <div v-else-if="failed" class="flex flex-col items-center gap-3 p-10 text-surface-500">
                <span>{{ $t('sk-definitions.load_error') }}</span>
                <Button :label="$t('sk-button.refresh')" icon="pi pi-refresh" size="small" outlined @click="load()" />
            </div>

            <p v-else-if="!selected" class="p-10 text-center text-surface-500">
                {{ $t('sk-definitions.empty') }}
            </p>

            <template v-else>
                <div class="flex flex-wrap items-center gap-3 p-4">
                    <Select
                        v-model="selectedKey"
                        :options="dictionaries"
                        option-label="key"
                        option-value="key"
                        :filter="dictionaries.length > 8"
                        :aria-label="$t('sk-definitions.dictionary')"
                        class="w-full sm:w-72"
                    >
                        <template #option="{ option }">
                            <span class="flex w-full items-center justify-between gap-3">
                                <span>{{ option.key }}</span>
                                <i v-if="option.is_system" class="pi pi-lock text-xs text-surface-400" aria-hidden="true" />
                            </span>
                        </template>
                    </Select>
                    <Tag v-if="selected.is_system" icon="pi pi-lock" severity="secondary" :value="$t('sk-definitions.system')" />
                    <Button
                        v-if="canChangeEntries"
                        class="sm:ml-auto"
                        :label="$t('sk-definitions.add_entry')"
                        icon="pi pi-plus"
                        size="small"
                        @click="openForm(trans('sk-definitions.add_entry'), 'pi pi-plus', selected.key, null)"
                    />
                </div>

                <Message v-if="selected.is_system" severity="secondary" class="mx-4 mb-4" :closable="false">
                    {{ $t('sk-definitions.system_hint') }}
                </Message>

                <DataTable
                    :value="selected.items"
                    data-key="id"
                    :loading="loading || reordering"
                    @row-reorder="(event: DataTableRowReorderEvent) => saveOrder(event.value)"
                >
                    <Column v-if="canChangeEntries" row-reorder header-style="width: 3rem" />
                    <Column :header="$t('sk-definitions.fields.label')">
                        <template #body="{ data }">
                            <span class="flex flex-wrap items-center gap-2">
                                <Tag
                                    v-if="data.severity || data.icon"
                                    :value="labelOf(data)"
                                    :severity="data.severity ?? 'secondary'"
                                    :icon="data.icon ?? undefined"
                                />
                                <span v-else>{{ labelOf(data) }}</span>
                                <Tag v-if="!data.is_active" severity="secondary" :value="$t('sk-definitions.inactive')" />
                            </span>
                        </template>
                    </Column>
                    <Column :header="$t('sk-definitions.fields.value')">
                        <template #body="{ data }">
                            <code class="font-mono text-sm text-surface-600 dark:text-surface-400">{{ data.value }}</code>
                        </template>
                    </Column>
                    <Column v-if="canEdit" body-class="whitespace-nowrap text-right!">
                        <template #body="{ data, index }">
                            <template v-if="canChangeEntries">
                                <Button
                                    icon="pi pi-arrow-up"
                                    size="small"
                                    severity="secondary"
                                    text
                                    :disabled="index === 0 || reordering"
                                    :aria-label="$t('sk-definitions.move_up', { name: labelOf(data) })"
                                    @click="move(index, -1)"
                                />
                                <Button
                                    icon="pi pi-arrow-down"
                                    size="small"
                                    severity="secondary"
                                    text
                                    :disabled="index === selected.items.length - 1 || reordering"
                                    :aria-label="$t('sk-definitions.move_down', { name: labelOf(data) })"
                                    @click="move(index, 1)"
                                />
                            </template>
                            <Button
                                icon="pi pi-pencil"
                                size="small"
                                severity="warn"
                                text
                                :aria-label="`${$t('sk-button.edit')}: ${labelOf(data)}`"
                                @click="openForm(trans('sk-definitions.edit_entry'), 'pi pi-pencil', selected.key, data)"
                            />
                            <Button
                                v-if="canChangeEntries"
                                icon="pi pi-trash"
                                size="small"
                                severity="danger"
                                text
                                :aria-label="`${$t('sk-button.delete')}: ${labelOf(data)}`"
                                @click="remove(data)"
                            />
                        </template>
                    </Column>
                </DataTable>
            </template>
        </template>
    </SkCard>
</template>
