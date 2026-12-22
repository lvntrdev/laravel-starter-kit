<script setup lang="ts">
    /**
     * SkNotificationPreferences
     *
     * The signed-in user's notification matrix: one row per type the app
     * registered with the NotificationTypes facade, one switch per channel the
     * user may turn off. Each switch saves on its own.
     */
    import { trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import ToggleSwitch from 'primevue/toggleswitch';
    import { onMounted, ref } from 'vue';
    import { useApi } from '@/composables/useApi';
    import SkCard from './SkCard.vue';

    defineOptions({ name: 'SkNotificationPreferences' });

    type Channel = 'database' | 'mail';

    interface PreferenceRow {
        key: string;
        label: string;
        description: string | null;
        channels: Partial<Record<Channel, boolean>>;
    }

    const PREFERENCES_URL = '/notifications/preferences';
    const CHANNELS: Channel[] = ['database', 'mail'];

    const api = useApi();
    const rows = ref<PreferenceRow[]>([]);
    const loading = ref(true);
    const failed = ref(false);
    /** "type.channel" of the switches being saved. */
    const saving = ref<Set<string>>(new Set());

    async function load(): Promise<void> {
        loading.value = true;
        failed.value = false;
        try {
            rows.value = await api.get<PreferenceRow[]>(PREFERENCES_URL);
        } catch {
            failed.value = true;
        } finally {
            loading.value = false;
        }
    }

    onMounted(load);

    async function toggle(row: PreferenceRow, channel: Channel, wanted: boolean): Promise<void> {
        const id = `${row.key}.${channel}`;
        if (saving.value.has(id)) return;

        saving.value.add(id);
        row.channels[channel] = wanted;
        try {
            await api.put(PREFERENCES_URL, { preferences: { [row.key]: { [channel]: wanted } } });
        } catch {
            // useApi already showed the error; show what is really stored.
            row.channels[channel] = !wanted;
        } finally {
            saving.value.delete(id);
        }
    }
</script>

<template>
    <SkCard flush>
        <template #title>{{ trans('sk-notification.preferences.title') }}</template>
        <template #subtitle>{{ trans('sk-notification.preferences.subtitle') }}</template>
        <template #content>
            <div v-if="loading" class="flex justify-center p-10">
                <i class="pi pi-spin pi-spinner text-2xl text-surface-400" aria-hidden="true" />
            </div>

            <div v-else-if="failed" class="flex flex-col items-center gap-3 p-10 text-surface-500">
                <span>{{ trans('sk-notification.preferences.load_error') }}</span>
                <Button :label="trans('sk-button.retry')" icon="pi pi-refresh" size="small" outlined @click="load" />
            </div>

            <table v-else class="w-full text-sm">
                <thead>
                    <tr class="border-b border-surface-200 text-surface-500 dark:border-surface-700">
                        <th scope="col" class="px-4 py-3 text-left font-semibold">
                            {{ trans('sk-notification.preferences.type') }}
                        </th>
                        <th
                            v-for="channel in CHANNELS"
                            :key="channel"
                            scope="col"
                            class="w-24 px-4 py-3 text-center font-semibold"
                        >
                            {{ trans(`sk-notification.channels.${channel}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in rows"
                        :key="row.key"
                        class="border-b border-surface-100 last:border-b-0 dark:border-surface-800"
                    >
                        <th scope="row" class="px-4 py-3 text-left font-medium text-surface-800 dark:text-surface-100">
                            {{ row.label }}
                            <span v-if="row.description" class="block text-xs font-normal text-surface-500">
                                {{ row.description }}
                            </span>
                        </th>
                        <td v-for="channel in CHANNELS" :key="channel" class="px-4 py-3 text-center">
                            <ToggleSwitch
                                v-if="row.channels[channel] !== undefined"
                                :model-value="row.channels[channel]"
                                :disabled="saving.has(`${row.key}.${channel}`)"
                                :aria-label="`${row.label}: ${trans(`sk-notification.channels.${channel}`)}`"
                                @update:model-value="(value: boolean) => toggle(row, channel, value)"
                            />
                            <span v-else :title="trans('sk-notification.preferences.not_available')">
                                <span aria-hidden="true">–</span>
                                <span class="sr-only">{{ trans('sk-notification.preferences.not_available') }}</span>
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </template>
    </SkCard>
</template>
