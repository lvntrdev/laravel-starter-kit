// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';

const toastAdd = vi.fn();

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
const pageState = vi.hoisted(() => ({ userId: 1 as unknown }));
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ url: '/admin', props: { auth: { user: { id: pageState.userId } } } }),
}));

const THROTTLE_MS = 30_000;
const fetchMock = vi.fn();

type Api = Awaited<typeof import('../useNotifications')>['useNotifications'];
let useNotifications: Api;

function ok(data: unknown) {
    return { ok: true, status: 200, json: async () => ({ success: true, status: 200, message: '', data }) };
}

function fail(status: number) {
    return { ok: false, status, json: async () => ({ success: false, status, message: 'nope', data: null }) };
}

function urls(): string[] {
    return fetchMock.mock.calls.map(([url]) => String(url));
}

function countCalls(): number {
    return urls().filter((url) => url.includes('/notifications/unread-count')).length;
}

/** Mount the bell-style consumer (autoRefresh) and hand back the composable return. */
function mountBell() {
    let api!: ReturnType<Api>;
    const wrapper = mount(
        defineComponent({
            setup() {
                api = useNotifications({ autoRefresh: true });
                return () => h('div');
            },
        }),
    );
    return { wrapper, api };
}

beforeEach(async () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-01-01T00:00:00Z'));
    toastAdd.mockReset();
    fetchMock.mockReset();
    pageState.userId = 1;
    vi.stubGlobal('fetch', fetchMock);
    // Module-level state: a fresh module per test.
    vi.resetModules();
    ({ useNotifications } = await import('../useNotifications'));
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('useNotifications', () => {
    it('refreshes the unread count on mount', async () => {
        fetchMock.mockResolvedValue(ok({ unread_count: 4 }));
        const { wrapper, api } = mountBell();
        await flushPromises();

        expect(countCalls()).toBe(1);
        expect(api.unreadCount.value).toBe(4);
        wrapper.unmount();
    });

    it('markRead decrements the count and sets read_at on the item', async () => {
        fetchMock.mockResolvedValueOnce(ok({ unread_count: 2 }));
        const { wrapper, api } = mountBell();
        await flushPromises();

        fetchMock.mockResolvedValueOnce(
            ok({
                items: [
                    { id: 'a', type: 't', data: {}, read_at: null, created_at: null },
                    { id: 'b', type: 't', data: {}, read_at: null, created_at: null },
                ],
                unread_count: 2,
            }),
        );
        await api.load();
        expect(api.items.value.map((i) => i.read_at)).toEqual([null, null]);

        // Server answers without a count: fall back to a local decrement.
        fetchMock.mockResolvedValueOnce(ok({}));
        expect(await api.markRead('a')).toBe(true);

        expect(api.unreadCount.value).toBe(1);
        expect(api.items.value[0].read_at).not.toBeNull();
        expect(api.items.value[1].read_at).toBeNull();
        expect(urls().at(-1)).toContain('/notifications/a/read');
        wrapper.unmount();
    });

    it('markRead on an already-read item is a no-op without a request', async () => {
        fetchMock.mockResolvedValueOnce(ok({ unread_count: 1 }));
        const { wrapper, api } = mountBell();
        await flushPromises();
        fetchMock.mockResolvedValueOnce(
            ok({ items: [{ id: 'a', type: 't', data: {}, read_at: '2025-01-01T00:00:00Z', created_at: null }] }),
        );
        await api.load();
        const before = fetchMock.mock.calls.length;

        expect(await api.markRead('a')).toBe(true);
        expect(fetchMock.mock.calls.length).toBe(before);
        expect(api.unreadCount.value).toBe(1);
        wrapper.unmount();
    });

    it('markAllRead zeroes the count and marks every loaded item read', async () => {
        fetchMock.mockResolvedValueOnce(ok({ unread_count: 2 }));
        const { wrapper, api } = mountBell();
        await flushPromises();
        fetchMock.mockResolvedValueOnce(
            ok({
                items: [
                    { id: 'a', type: 't', data: {}, read_at: null, created_at: null },
                    { id: 'b', type: 't', data: {}, read_at: null, created_at: null },
                ],
            }),
        );
        await api.load();

        fetchMock.mockResolvedValueOnce(ok({}));
        expect(await api.markAllRead()).toBe(true);

        expect(api.unreadCount.value).toBe(0);
        expect(api.items.value.every((i) => i.read_at !== null)).toBe(true);
        expect(urls().at(-1)).toContain('/notifications/read-all');
        wrapper.unmount();
    });

    it('refreshes on window focus only after the throttle window', async () => {
        fetchMock.mockResolvedValue(ok({ unread_count: 1 }));
        const { wrapper } = mountBell();
        await flushPromises();
        expect(countCalls()).toBe(1);

        vi.advanceTimersByTime(THROTTLE_MS - 1_000);
        window.dispatchEvent(new Event('focus'));
        await flushPromises();
        expect(countCalls()).toBe(1);

        vi.advanceTimersByTime(2_000);
        window.dispatchEvent(new Event('focus'));
        await flushPromises();
        expect(countCalls()).toBe(2);
        wrapper.unmount();
    });

    it('removes its focus listener once the last bell unmounts', async () => {
        fetchMock.mockResolvedValue(ok({ unread_count: 1 }));
        const { wrapper } = mountBell();
        await flushPromises();
        wrapper.unmount();

        vi.advanceTimersByTime(THROTTLE_MS + 1_000);
        window.dispatchEvent(new Event('focus'));
        await flushPromises();
        expect(countCalls()).toBe(1);
    });
});

describe('useNotifications — signed-in user changes', () => {
    it('drops a pending count response from the previous user and fetches the new user\'s count', async () => {
        let resolveOld!: (value: unknown) => void;
        fetchMock.mockImplementationOnce(() => new Promise((resolve) => (resolveOld = resolve)));
        fetchMock.mockResolvedValueOnce(ok({ unread_count: 3 }));

        const first = mountBell();
        first.wrapper.unmount();

        // Inertia logout → login as someone else: the bell mounts again.
        pageState.userId = 2;
        const second = mountBell();
        await flushPromises();

        resolveOld(ok({ unread_count: 7 }));
        await flushPromises();

        expect(countCalls()).toBe(2);
        expect(second.api.unreadCount.value).toBe(3);
        second.wrapper.unmount();
    });
});

describe('useNotifications — silent count failure', () => {
    it.each([
        ['500', () => fetchMock.mockResolvedValue(fail(500))],
        ['409', () => fetchMock.mockResolvedValue(fail(409))],
        ['network error', () => fetchMock.mockRejectedValue(new TypeError('Failed to fetch'))],
    ])('a %s on the count endpoint shows no toast and is not retried before the throttle', async (_label, arrange) => {
        arrange();
        const { wrapper, api } = mountBell();
        await flushPromises();

        expect(countCalls()).toBe(1);
        expect(toastAdd).not.toHaveBeenCalled();
        expect(api.unreadCount.value).toBe(0);

        // A focus inside the throttle window must not start a second request.
        vi.advanceTimersByTime(5_000);
        window.dispatchEvent(new Event('focus'));
        await flushPromises();
        expect(countCalls()).toBe(1);

        // The next focus after the window does.
        vi.advanceTimersByTime(THROTTLE_MS);
        window.dispatchEvent(new Event('focus'));
        await flushPromises();
        expect(countCalls()).toBe(2);
        expect(toastAdd).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('does not let a list response that started before markAllRead undo it', async () => {
        fetchMock.mockResolvedValueOnce(ok({ unread_count: 1 }));
        const { wrapper, api } = mountBell();
        await flushPromises();

        const unread = { id: 'a', type: 't', data: {}, read_at: null, created_at: null };
        let releaseStale!: (value: unknown) => void;
        fetchMock.mockImplementationOnce(() => new Promise((resolve) => (releaseStale = resolve)));
        const pending = api.load();

        fetchMock.mockResolvedValueOnce(ok({ unread_count: 0 }));
        expect(await api.markAllRead()).toBe(true);

        // The stale page (still unread) arrives after the mutation; the refetch reflects it.
        fetchMock.mockResolvedValueOnce(ok({ items: [{ ...unread, read_at: '2026-01-01T00:00:00Z' }], unread_count: 0 }));
        releaseStale(ok({ items: [unread], unread_count: 1 }));
        await pending;
        await flushPromises();

        expect(api.unreadCount.value).toBe(0);
        expect(api.items.value[0].read_at).not.toBeNull();
        wrapper.unmount();
    });
});
