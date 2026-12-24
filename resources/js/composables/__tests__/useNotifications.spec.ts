// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';

const toastAdd = vi.fn();

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
const pageState = vi.hoisted(() => ({ userId: 1 as unknown }));
const routerVisit = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({
    router: { visit: routerVisit },
    usePage: () => ({
        url: '/admin',
        props: {
            get auth() {
                return { user: pageState.userId === null ? null : { id: pageState.userId } };
            },
        },
    }),
}));

const THROTTLE_MS = 30_000;
const fetchMock = vi.fn();

type Api = Awaited<typeof import('../useNotifications')>['useNotifications'];
let useNotifications: Api;
let connectNotifications: Awaited<typeof import('../useNotifications')>['connectNotifications'];
let openNotificationUrl: Awaited<typeof import('../useNotifications')>['openNotificationUrl'];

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
    routerVisit.mockReset();
    fetchMock.mockReset();
    pageState.userId = 1;
    vi.stubGlobal('fetch', fetchMock);
    // Module-level state: a fresh module per test.
    vi.resetModules();
    ({ useNotifications, connectNotifications, openNotificationUrl } = await import('../useNotifications'));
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

describe('openNotificationUrl', () => {
    const assign = vi.fn();

    beforeEach(() => {
        assign.mockReset();
        // Deployed under /panel: Inertia reports '/admin' for this location.
        vi.stubGlobal('location', { origin: 'https://app.test', pathname: '/panel/admin', assign });
    });

    it('opens a normal link through Inertia', () => {
        expect(openNotificationUrl('/orders/42?x=1#top')).toBe(true);

        expect(routerVisit).toHaveBeenCalledExactlyOnceWith('/panel/orders/42?x=1#top');
        expect(assign).not.toHaveBeenCalled();
    });

    it('opens a download as a browser navigation, with the deploy sub-path', () => {
        expect(openNotificationUrl('/datatable-exports/users/1', true)).toBe(true);

        expect(assign).toHaveBeenCalledExactlyOnceWith('/panel/datatable-exports/users/1');
        expect(routerVisit).not.toHaveBeenCalled();
    });

    it('opens another origin as given, download or not', () => {
        openNotificationUrl('https://files.test/a.csv');
        openNotificationUrl('https://files.test/a.csv', true);

        expect(assign.mock.calls).toEqual([['https://files.test/a.csv'], ['https://files.test/a.csv']]);
    });

    it('refuses a non-http(s) download', () => {
        expect(openNotificationUrl('javascript:alert(1)', true)).toBe(false);

        expect(assign).not.toHaveBeenCalled();
        expect(routerVisit).not.toHaveBeenCalled();
    });
});

describe('useNotifications — live updates over Echo', () => {
    /** Listeners per channel, like Echo keeps them. */
    function fakeEcho() {
        const channels = new Map<string, Set<(notification: object) => void>>();
        const echo = {
            private: (name: string) => {
                if (!channels.has(name)) channels.set(name, new Set());
                const listeners = channels.get(name)!;
                return {
                    notification: (callback: (notification: object) => void) => listeners.add(callback),
                    stopListeningForNotification: (callback: (notification: object) => void) => listeners.delete(callback),
                };
            },
            leave: vi.fn((name: string) => channels.delete(name)),
        };
        const push = (name: string, notification: object) =>
            channels.get(name)?.forEach((listener) => listener(notification));
        return { echo, channels, push };
    }

    it('shows a toast and re-reads the count when a notification is pushed', async () => {
        const { echo, push } = fakeEcho();
        connectNotifications(() => echo);
        fetchMock.mockResolvedValueOnce(ok({ unread_count: 0 }));
        const { wrapper, api } = mountBell();
        await flushPromises();

        fetchMock.mockResolvedValueOnce(ok({ unread_count: 1 }));
        push('App.Models.User.1', { title: 'New order', body: '#42', url: '/orders/42', severity: 'danger' });
        await flushPromises();

        expect(api.unreadCount.value).toBe(1);
        const message = toastAdd.mock.calls[0][0];
        expect(message).toMatchObject({ summary: 'New order', detail: '#42', severity: 'error', group: 'bc' });
        message.actions[0].command();
        expect(routerVisit).toHaveBeenCalledWith('/orders/42');
        wrapper.unmount();
    });

    it('downloads from the toast of a notification that carries a file', async () => {
        const assign = vi.fn();
        vi.stubGlobal('location', { origin: 'https://app.test', pathname: '/admin', assign });
        const { echo, push } = fakeEcho();
        connectNotifications(() => echo);
        fetchMock.mockResolvedValue(ok({ unread_count: 1 }));
        const { wrapper } = mountBell();
        await flushPromises();

        push('App.Models.User.1', { title: 'Export', url: '/datatable-exports/users/1', download: true });
        toastAdd.mock.calls[0][0].actions[0].command();

        expect(assign).toHaveBeenCalledExactlyOnceWith('/datatable-exports/users/1');
        expect(routerVisit).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('does not trust a count that was requested before the push', async () => {
        const { echo, push } = fakeEcho();
        connectNotifications(() => echo);
        let releaseOld!: (value: unknown) => void;
        fetchMock.mockImplementationOnce(() => new Promise((resolve) => (releaseOld = resolve)));
        const { wrapper, api } = mountBell();

        fetchMock.mockResolvedValueOnce(ok({ unread_count: 1 }));
        push('App.Models.User.1', {});
        releaseOld(ok({ unread_count: 0 }));
        await flushPromises();

        expect(countCalls()).toBe(2);
        expect(api.unreadCount.value).toBe(1);
        expect(toastAdd.mock.calls[0][0]).toMatchObject({ summary: 'sk-notification.new', severity: 'info' });
        wrapper.unmount();
    });

    it('stops listening with the last bell and leaves the channel of the previous user', async () => {
        const { echo, channels } = fakeEcho();
        connectNotifications(() => echo);
        fetchMock.mockResolvedValue(ok({ unread_count: 0 }));

        const first = mountBell();
        await flushPromises();
        expect(channels.get('App.Models.User.1')?.size).toBe(1);
        first.wrapper.unmount();
        expect(channels.get('App.Models.User.1')?.size).toBe(0);
        expect(echo.leave).not.toHaveBeenCalled();

        pageState.userId = 2;
        const second = mountBell();
        await flushPromises();
        expect(echo.leave).toHaveBeenCalledWith('App.Models.User.1');
        expect(channels.get('App.Models.User.2')?.size).toBe(1);
        second.wrapper.unmount();
    });

    it('leaves the private channel when the user signs out', async () => {
        const { echo } = fakeEcho();
        connectNotifications(() => echo);
        fetchMock.mockResolvedValue(ok({ unread_count: 0 }));
        const { wrapper } = mountBell();
        await flushPromises();

        pageState.userId = null;
        wrapper.unmount();

        expect(echo.leave).toHaveBeenCalledExactlyOnceWith('App.Models.User.1');
    });

    it('keeps the bell working when Echo is not configured', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
        connectNotifications(() => {
            throw new Error('Echo has not been configured');
        });
        fetchMock.mockResolvedValue(ok({ unread_count: 3 }));
        const { wrapper, api } = mountBell();
        await flushPromises();

        expect(api.unreadCount.value).toBe(3);
        expect(warn).toHaveBeenCalledOnce();
        expect(() => wrapper.unmount()).not.toThrow();
        warn.mockRestore();
    });
});
