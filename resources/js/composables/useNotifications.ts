// resources/js/composables/useNotifications.ts

/**
 * Database notifications for the signed-in user (topbar bell + panel).
 *
 * State is module-level so the bell and its lazily loaded panel share one
 * unread count and one list. It is only ever written from client-side code
 * (onMounted, window listeners, user actions) — never during SSR, where module
 * state would be shared across requests.
 *
 * The unread-count refresh runs on every admin page, so it fails SILENTLY: a
 * 500 on an app that has not migrated the notifications table yet, a redirect
 * for an unverified user, or a network error leaves the last known count in
 * place — no toast, no retry. It refreshes on every bell mount (each admin
 * page) and, throttled, when the window regains focus / becomes visible — never
 * on a polling interval. The state is reset when the signed-in user changes, as
 * logout/login are Inertia visits and the module outlives them.
 *
 * Usage:
 *   const { unreadCount } = useNotifications({ autoRefresh: true }); // the bell
 *   const { items, load, markRead, markAllRead } = useNotifications(); // the panel
 */

import { usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, readonly, ref } from 'vue';
import { useApi } from '@/composables/useApi';

/** Notification `data` convention — every key optional, extra keys allowed. */
export interface SkNotificationData {
    title?: string;
    body?: string;
    url?: string;
    icon?: string;
    severity?: string;
    [key: string]: unknown;
}

export interface SkNotificationItem {
    id: string;
    type: string;
    data: SkNotificationData;
    read_at: string | null;
    created_at: string | null;
}

export interface UseNotificationsOptions {
    /** Refresh the unread count on mount and on window focus/visibility (the bell). */
    autoRefresh?: boolean;
}

const PER_PAGE = 15;
const REFRESH_THROTTLE_MS = 30_000;

const unreadCount = ref(0);
const items = ref<SkNotificationItem[]>([]);
const loading = ref(false);
const loadError = ref(false);
const hasMore = ref(false);
const currentPage = ref(0);

let lastCountRefreshAt = 0;
let countRequest: Promise<void> | null = null;
let loadSeq = 0;
/** Bumped when the signed-in user changes; in-flight responses from an older generation are dropped. */
let ownerGeneration = 0;
/** Bumped by every successful mutation; a read that started before one is stale and must not undo it. */
let mutationSeq = 0;
let autoRefreshSubscribers = 0;
let ownerId: unknown = undefined;

function readCount(payload: unknown): number | null {
    if (payload && typeof payload === 'object' && 'unread_count' in payload) {
        const value = Number((payload as { unread_count: unknown }).unread_count);
        return Number.isFinite(value) && value >= 0 ? value : null;
    }

    return null;
}

/** Accepts `[...]` or `{ items | data: [...], unread_count, pagination | meta }`. */
function normalizePage(payload: unknown): { list: SkNotificationItem[]; count: number | null; more: boolean | null } {
    if (Array.isArray(payload)) {
        return { list: payload as SkNotificationItem[], count: null, more: null };
    }

    const body = (payload ?? {}) as Record<string, unknown>;
    const rawList = Array.isArray(body.items) ? body.items : Array.isArray(body.data) ? body.data : [];
    const pagination = (body.pagination ?? body.meta ?? null) as Record<string, unknown> | null;

    let more: boolean | null = null;
    if (pagination) {
        if (typeof pagination.has_more === 'boolean') {
            more = pagination.has_more;
        } else if (pagination.current_page != null && pagination.last_page != null) {
            more = Number(pagination.current_page) < Number(pagination.last_page);
        }
    }

    return { list: rawList as SkNotificationItem[], count: readCount(body), more };
}

function onWindowFocus(): void {
    void refreshCount();
}

function onVisibilityChange(): void {
    if (document.visibilityState === 'visible') {
        void refreshCount();
    }
}

/**
 * Re-read the unread count. Throttled to one request per 30 s unless `force`;
 * the throttle clock starts at request time, so a failure is not retried early.
 */
async function refreshCount(force = false): Promise<void> {
    if (countRequest) return countRequest;
    if (!force && Date.now() - lastCountRefreshAt < REFRESH_THROTTLE_MS) return;

    lastCountRefreshAt = Date.now();
    const api = useApi({ toast: false });

    const gen = ownerGeneration;
    const mut = mutationSeq;
    const run = async (): Promise<void> => {
        try {
            const count = readCount(await api.get('/notifications/unread-count'));
            // Not for the previous signed-in user, and not older than a mark-read that already set the count.
            if (count !== null && gen === ownerGeneration && mut === mutationSeq) unreadCount.value = count;
        } catch {
            // Silent by contract — keep the last known count.
        } finally {
            if (countRequest === request) countRequest = null;
        }
    };
    const request = run();
    countRequest = request;

    return request;
}

export function useNotifications(options: UseNotificationsOptions = {}) {
    const silentApi = useApi({ toast: false });
    const api = useApi();

    /** Load a page of notifications; page 1 replaces the list, later pages append. */
    async function load(page = 1): Promise<void> {
        const seq = ++loadSeq;
        const mut = mutationSeq;
        loading.value = true;
        loadError.value = false;

        try {
            const result = normalizePage(
                await silentApi.get(`/notifications?page=${page}&per_page=${PER_PAGE}`),
            );
            if (seq !== loadSeq) return;
            // A mark-read finished while this page was in flight: its read state is stale — fetch again.
            if (mut !== mutationSeq) return load(page);

            if (page <= 1) {
                items.value = result.list;
            } else {
                const known = new Set(items.value.map((item) => item.id));
                items.value = [...items.value, ...result.list.filter((item) => !known.has(item.id))];
            }

            currentPage.value = page;
            hasMore.value = result.more ?? result.list.length === PER_PAGE;
            if (result.count !== null) unreadCount.value = result.count;
        } catch {
            if (seq === loadSeq) loadError.value = true;
        } finally {
            if (seq === loadSeq) loading.value = false;
        }
    }

    function loadMore(): Promise<void> {
        return load(currentPage.value + 1);
    }

    /** Mark one notification read. Returns false when the request failed (toast shown). */
    async function markRead(id: string): Promise<boolean> {
        const item = items.value.find((entry) => entry.id === id);
        if (item?.read_at) return true;

        const gen = ownerGeneration;
        try {
            const count = readCount(await api.post(`/notifications/${encodeURIComponent(id)}/read`));
            if (gen !== ownerGeneration) return true;
            mutationSeq++;
            if (item) item.read_at = new Date().toISOString();
            unreadCount.value = count ?? Math.max(0, unreadCount.value - 1);
            return true;
        } catch {
            return false;
        }
    }

    /** Mark every unread notification of the user read. */
    async function markAllRead(): Promise<boolean> {
        const gen = ownerGeneration;
        try {
            const count = readCount(await api.post('/notifications/read-all'));
            if (gen !== ownerGeneration) return true;
            mutationSeq++;
            const now = new Date().toISOString();
            items.value.forEach((item) => {
                item.read_at ??= now;
            });
            unreadCount.value = count ?? 0;
            return true;
        } catch {
            return false;
        }
    }

    if (options.autoRefresh) {
        const page = usePage();

        onMounted(() => {
            const userId = (page.props.auth as { user?: { id?: unknown } } | undefined)?.user?.id;
            if (userId !== ownerId) {
                ownerId = userId;
                ownerGeneration++;
                countRequest = null;
                loadSeq++;
                unreadCount.value = 0;
                items.value = [];
                hasMore.value = false;
                currentPage.value = 0;
                loadError.value = false;
                loading.value = false;
            }

            void refreshCount(true);

            if (autoRefreshSubscribers++ === 0) {
                window.addEventListener('focus', onWindowFocus);
                document.addEventListener('visibilitychange', onVisibilityChange);
            }
        });

        onBeforeUnmount(() => {
            if (--autoRefreshSubscribers === 0) {
                window.removeEventListener('focus', onWindowFocus);
                document.removeEventListener('visibilitychange', onVisibilityChange);
            }
        });
    }

    return {
        unreadCount: readonly(unreadCount),
        items: readonly(items),
        loading: readonly(loading),
        loadError: readonly(loadError),
        hasMore: readonly(hasMore),
        refreshCount,
        load,
        loadMore,
        markRead,
        markAllRead,
    };
}
