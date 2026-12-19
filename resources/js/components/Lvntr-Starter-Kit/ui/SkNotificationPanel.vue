<script setup lang="ts">
    /**
     * SkNotificationPanel
     *
     * Popover list behind SkNotificationBell. Loaded asynchronously on the first
     * open, so nothing here ships in the static bundle. The bell owns the trigger
     * button and drives the popover through the exposed `toggle(anchor)`.
     */
    import { router } from '@inertiajs/vue3';
    import { getActiveLanguage, trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import Popover from 'primevue/popover';
    import { ref } from 'vue';
    import { withBasePath } from '@/composables/useBasePath';
    import { useNotifications } from '@/composables/useNotifications';
    import type { SkNotificationItem } from '@/composables/useNotifications';
    import { formatDateTime } from '../utils/datetime';

    const emit = defineEmits<{
        show: [];
        hide: [];
    }>();

    const { items, unreadCount, loading, loadError, hasMore, load, loadMore, markRead, markAllRead } =
        useNotifications();

    const popoverRef = ref<InstanceType<typeof Popover> | null>(null);
    const markingAll = ref(false);

    /**
     * Popover reads `event.currentTarget` to recognise clicks on its trigger
     * (so a second bell click closes instead of reopening) and to return focus
     * on Escape. The panel mounts after the click event has finished
     * dispatching, so the bell hands over its button and we pass it as both.
     */
    function toggle(anchor: HTMLElement): void {
        popoverRef.value?.toggle({ currentTarget: anchor } as unknown as Event, anchor);
    }

    defineExpose({ toggle });

    function onShow(): void {
        emit('show');
        void load(1);
    }

    const SEVERITY_CLASS: Record<string, string> = {
        success: 'text-emerald-500',
        warn: 'text-amber-500',
        warning: 'text-amber-500',
        danger: 'text-red-500',
        error: 'text-red-500',
    };

    function iconClass(item: SkNotificationItem): string {
        const severity = SEVERITY_CLASS[item.data.severity ?? ''] ?? 'text-primary-500';
        return `${item.data.icon} ${severity}`;
    }

    const RELATIVE_STEPS: Array<[Intl.RelativeTimeFormatUnit, number]> = [
        ['second', 60],
        ['minute', 60],
        ['hour', 24],
        ['day', 7],
    ];

    function relativeTime(value: string | null): string {
        if (!value) return '';
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return '';

        let delta = (date.getTime() - Date.now()) / 1000;
        try {
            const formatter = new Intl.RelativeTimeFormat(getActiveLanguage() || undefined, { numeric: 'auto' });
            for (const [unit, size] of RELATIVE_STEPS) {
                if (Math.abs(delta) < size) return formatter.format(Math.round(delta), unit);
                delta /= size;
            }
        } catch {
            // Unsupported locale — fall through to the absolute date.
        }

        return formatDateTime(value);
    }

    /** Only http(s) targets are followed; same-origin goes through Inertia. */
    function follow(url: string): void {
        let target: URL;
        try {
            target = new URL(url, window.location.origin);
        } catch {
            return;
        }
        if (target.protocol !== 'http:' && target.protocol !== 'https:') return;

        popoverRef.value?.hide();
        if (target.origin === window.location.origin) {
            router.visit(withBasePath(target.pathname + target.search + target.hash));
        } else {
            window.location.assign(target.href);
        }
    }

    async function open(item: SkNotificationItem): Promise<void> {
        if (!item.read_at) await markRead(item.id);
        if (item.data.url) follow(item.data.url);
    }

    async function handleMarkAll(): Promise<void> {
        markingAll.value = true;
        await markAllRead();
        markingAll.value = false;
    }
</script>

<template>
    <Popover
        ref="popoverRef"
        class="sk-flush-popover"
        @show="onShow"
        @hide="emit('hide')"
    >
        <div class="flex w-[380px] max-w-[92vw] flex-col">
            <div class="flex items-center gap-2 py-2 pl-4 pr-2">
                <span class="text-sm font-semibold text-surface-800 dark:text-surface-0">
                    {{ trans('sk-notification.title') }}
                </span>
                <span
                    v-if="unreadCount > 0"
                    class="text-xs text-surface-500"
                >
                    {{ trans('sk-notification.unread_count', { count: String(unreadCount) }) }}
                </span>
                <Button
                    :label="trans('sk-notification.mark_all_read')"
                    icon="pi pi-check-circle"
                    severity="secondary"
                    size="small"
                    text
                    class="ml-auto"
                    :disabled="unreadCount === 0"
                    :loading="markingAll"
                    @click="handleMarkAll"
                />
            </div>
            <hr class="border-surface-200 dark:border-surface-700">

            <div
                class="max-h-[420px] overflow-y-auto"
                :aria-busy="loading"
            >
                <!-- First load -->
                <div
                    v-if="loading && items.length === 0"
                    class="flex items-center justify-center px-4 py-8 text-surface-400"
                >
                    <i class="pi pi-spin pi-spinner" />
                </div>

                <!-- Error with nothing to show -->
                <div
                    v-else-if="loadError && items.length === 0"
                    class="flex flex-col items-center gap-2 px-4 py-8 text-center"
                >
                    <i class="pi pi-exclamation-triangle text-lg text-surface-400" />
                    <span class="text-sm text-surface-600 dark:text-surface-300">
                        {{ trans('sk-notification.load_error') }}
                    </span>
                    <Button
                        :label="trans('sk-button.retry')"
                        severity="secondary"
                        size="small"
                        text
                        @click="load(1)"
                    />
                </div>

                <!-- Empty -->
                <div
                    v-else-if="items.length === 0"
                    class="flex flex-col items-center gap-2 px-4 py-8 text-center"
                >
                    <i class="pi pi-bell-slash text-lg text-surface-400" />
                    <span class="text-sm text-surface-500">
                        {{ trans('sk-notification.empty') }}
                    </span>
                </div>

                <ul
                    v-else
                    class="m-0 list-none p-0"
                >
                    <li
                        v-for="item in items"
                        :key="item.id"
                        class="flex items-stretch border-b border-surface-100 last:border-b-0 dark:border-surface-800"
                    >
                        <button
                            type="button"
                            class="flex min-w-0 flex-1 cursor-pointer items-start gap-3 py-3 pl-4 pr-2 text-left transition-colors hover:bg-surface-50 dark:hover:bg-surface-800"
                            :title="item.data.url ? trans('sk-notification.open') : undefined"
                            @click="open(item)"
                        >
                            <span
                                class="mt-1.5 size-2 shrink-0 rounded-full"
                                :class="item.read_at ? 'bg-transparent' : 'bg-primary-500'"
                                aria-hidden="true"
                            />
                            <span class="min-w-0 flex-1">
                                <span class="flex items-center gap-1.5">
                                    <i
                                        v-if="item.data.icon"
                                        class="shrink-0 text-xs"
                                        :class="iconClass(item)"
                                        aria-hidden="true"
                                    />
                                    <span
                                        class="truncate text-sm"
                                        :class="
                                            item.read_at
                                                ? 'text-surface-600 dark:text-surface-300'
                                                : 'font-semibold text-surface-800 dark:text-surface-0'
                                        "
                                    >
                                        {{ item.data.title ?? item.type }}
                                    </span>
                                </span>
                                <span
                                    v-if="item.data.body"
                                    class="mt-0.5 line-clamp-2 block text-xs text-surface-500"
                                >
                                    {{ item.data.body }}
                                </span>
                                <span
                                    class="mt-1 block text-[0.7rem] text-surface-400"
                                    :title="formatDateTime(item.created_at)"
                                >
                                    {{ relativeTime(item.created_at) }}
                                </span>
                            </span>
                        </button>
                        <button
                            v-if="!item.read_at"
                            type="button"
                            class="flex w-9 shrink-0 cursor-pointer items-center justify-center text-surface-400 transition-colors hover:bg-surface-50 hover:text-primary-500 focus-visible:text-primary-500 dark:hover:bg-surface-800"
                            :title="trans('sk-notification.mark_read')"
                            :aria-label="trans('sk-notification.mark_read')"
                            @click="markRead(item.id)"
                        >
                            <i class="pi pi-check text-xs" />
                        </button>
                    </li>
                </ul>
            </div>

            <template v-if="items.length > 0 && (hasMore || loadError)">
                <hr class="border-surface-200 dark:border-surface-700">
                <div class="flex items-center justify-center gap-2 px-2 py-1.5">
                    <template v-if="loadError">
                        <span class="text-xs text-surface-500">
                            {{ trans('sk-notification.load_error') }}
                        </span>
                        <Button
                            :label="trans('sk-button.retry')"
                            severity="secondary"
                            size="small"
                            text
                            :loading="loading"
                            @click="load(1)"
                        />
                    </template>
                    <Button
                        v-else
                        :label="trans('sk-notification.load_more')"
                        severity="secondary"
                        size="small"
                        text
                        :loading="loading"
                        @click="loadMore"
                    />
                </div>
            </template>
        </div>
    </Popover>
</template>
