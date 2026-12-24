import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { h } from 'vue';

/** The webhooks tab with the real tables and the real dialog; only the server is faked. */

const SECRET = 'whsec_dGhlLXNlY3JldA==';

const get = vi.fn();
const post = vi.fn();
const del = vi.fn();
const toastAdd = vi.fn();
let onAccept: () => unknown = () => {};

vi.mock('@/composables/useApi', () => ({ useApi: () => ({ get, post, put: vi.fn(), delete: del }) }));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({
        confirmDelete: (accept: () => unknown) => (onAccept = accept),
        confirmAction: (options: { onAccept: () => unknown }) => (onAccept = options.onAccept),
    }),
}));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key, getActiveLanguage: () => 'en' }));

const { default: WebhooksTab } = await import('../WebhooksTab.vue');
const { default: AppDialog } = await import('@lvntr/components/ui/AppDialog.vue');
const { useDialog } = await import('@/composables/useDialog');

window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
})) as unknown as typeof window.matchMedia;
const scrollIntoView = vi.fn();
Element.prototype.scrollIntoView = scrollIntoView;

const endpoint = {
    id: 7,
    name: 'Orders <b>bot</b>',
    url: 'https://example.test/hook',
    events: ['user.created'],
    is_active: true,
    created_at: '2026-12-23T10:00:00Z',
};

const delivery = {
    id: 31,
    uuid: '019b4a5e-0000-7000-8000-000000000031',
    endpoint_id: 7,
    endpoint_name: endpoint.name,
    event: 'user.created',
    status: 'failed',
    attempts: 6,
    response_status: 500,
    duration_ms: 12,
    error: 'HTTP 500',
    last_attempt_at: '2026-12-23T10:00:00Z',
    next_attempt_at: null,
    created_at: '2026-12-23T10:00:00Z',
    can_retry: true,
    payload: '{"type":"user.created"}',
    response_excerpt: '<img src="x" onerror="alert(1)"><h1>Down</h1>',
};

const page = (data: unknown[]) => ({
    data,
    total: data.length,
    per_page: 10,
    current_page: 1,
    last_page: 1,
    from: 1,
    to: data.length,
});

let detail: Record<string, unknown>;
let queueIsSync: boolean;
let wrapper: VueWrapper;

async function mountTab(): Promise<void> {
    wrapper = mount(
        { render: () => h('div', [h(WebhooksTab), h(AppDialog)]) },
        { attachTo: document.body, global: { plugins: [PrimeVue], mocks: { $t: (key: string) => key } } },
    );
    await flushPromises();
}

/** Anywhere on the page: dialogs and menus are teleported. */
const button = (name: string, root: ParentNode = document) =>
    root.querySelector<HTMLButtonElement>(`button[aria-label="${name}"]`)!;

async function click(name: string): Promise<void> {
    button(name).click();
    await flushPromises();
}

const requests = (path: string) => get.mock.calls.map(([url]) => url as string).filter((url) => url.includes(path));

function setUrl(query: string): void {
    window.history.replaceState({}, '', `/settings?${query}`);
}

describe('WebhooksTab', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.clearAllMocks();
        sessionStorage.clear();
        localStorage.clear();
        setUrl('tab=webhooks');
        detail = delivery;
        queueIsSync = false;
        get.mockImplementation(async (url: string) => {
            if (url.includes('/deliveries/dt')) return page([delivery]);
            if (url.includes('/deliveries/')) return detail;
            if (url.includes('/form')) {
                return {
                    endpoint: null,
                    events: [{ key: 'user.created', label: 'User created' }],
                    queue_is_sync: queueIsSync,
                };
            }
            return page([endpoint]);
        });
        post.mockResolvedValue({ secret: SECRET });
    });

    afterEach(() => {
        wrapper.unmount();
        vi.runAllTimers();
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('shows the secret of a new endpoint once and drops it on close', async () => {
        await mountTab();
        await click('sk-webhooks.add_endpoint');

        const dialog = document.querySelector('[role="dialog"]')!;
        button('sk-webhooks.add_endpoint', dialog).click();
        await flushPromises();

        expect(post).toHaveBeenCalledWith('/settings/webhooks', { name: '', url: '', events: [], is_active: true });
        expect(document.body.textContent).toContain(SECRET);

        await click('sk-webhooks.secret_modal.confirm');
        vi.advanceTimersByTime(300);
        await flushPromises();

        expect(document.body.innerHTML).not.toContain(SECRET);
        expect(JSON.stringify(useDialog().state)).not.toContain(SECRET);
        expect(window.location.href).not.toContain(SECRET);
        expect(JSON.stringify([{ ...sessionStorage }, { ...localStorage }])).not.toContain(SECRET);
        expect(JSON.stringify(toastAdd.mock.calls)).not.toContain(SECRET);
    });

    it('asks before it replaces a secret, then shows the new one', async () => {
        await mountTab();
        await click('sk-datatable.row_actions');
        const item = [...document.querySelectorAll<HTMLElement>('[role="menuitem"]')].find((el) =>
            el.textContent?.includes('sk-webhooks.renew_secret'),
        )!;
        item.querySelector<HTMLElement>('a, [data-pc-section="itemlink"]')!.click();
        await flushPromises();
        expect(post).not.toHaveBeenCalled();

        await onAccept();
        await flushPromises();

        expect(post).toHaveBeenCalledWith('/settings/webhooks/7/secret');
        expect(document.body.textContent).toContain(SECRET);
    });

    it.each([
        ['failed', true],
        ['pending', false],
        // Its job was lost.
        ['pending', true],
    ])('a %s delivery with can_retry=%s decides the retry button', async (status, canRetry) => {
        detail = { ...delivery, status, can_retry: canRetry };
        await mountTab();
        await click('sk-webhooks.deliveries.detail_title');

        expect(button('sk-webhooks.retry').disabled).toBe(!canRetry);
    });

    it('sends a delivery again, shows the answer and refreshes the table', async () => {
        post.mockResolvedValue({ ...delivery, status: 'pending', can_retry: false, attempts: 0 });
        await mountTab();
        await click('sk-webhooks.deliveries.detail_title');
        const before = requests('/deliveries/dt').length;

        await click('sk-webhooks.retry');

        expect(post).toHaveBeenCalledWith('/settings/webhooks/deliveries/31/retry');
        expect(button('sk-webhooks.retry').disabled).toBe(true);
        expect(requests('/deliveries/dt')).toHaveLength(before + 1);
    });

    it('shows what the receiver answered as text, never as markup', async () => {
        await mountTab();
        await click('sk-webhooks.deliveries.detail_title');

        const dialog = document.querySelector('[role="dialog"]')!;
        expect(dialog.textContent).toContain(delivery.response_excerpt);
        expect(dialog.querySelector('img, h1')).toBeNull();
        // The endpoint name reaches the tables too.
        expect(document.querySelector('td b')).toBeNull();
    });

    it('shows a payload that is not JSON as it is', async () => {
        detail = { ...delivery, payload: '{"broken' };
        await mountTab();
        await click('sk-webhooks.deliveries.detail_title');

        expect(document.querySelector('[role="dialog"] pre')!.textContent).toBe('{"broken');
    });

    it('filters the deliveries by the endpoint of a row, and clears that when it is deleted', async () => {
        await mountTab();
        vi.advanceTimersByTime(500);

        await click('sk-webhooks.show_deliveries');
        expect(requests('/deliveries/dt').at(-1)).toContain(`${encodeURIComponent('filter[endpoint_id]')}=7`);
        expect(document.querySelector('.sk-dt-pill--active')!.textContent).toContain(endpoint.name);
        expect(scrollIntoView).toHaveBeenCalled();

        await click('sk-datatable.row_actions');
        const item = [...document.querySelectorAll<HTMLElement>('[role="menuitem"]')].find((el) =>
            el.textContent?.includes('sk-button.delete'),
        )!;
        item.querySelector<HTMLElement>('a, [data-pc-section="itemlink"]')!.click();
        await onAccept();
        await flushPromises();

        expect(del).toHaveBeenCalledWith('/settings/webhooks/7');
        expect(requests('/deliveries/dt').at(-1)).not.toContain('endpoint_id');
    });

    it('refreshes the deliveries after a test and on the refresh button', async () => {
        await mountTab();
        await click('sk-webhooks.send_test');
        expect(post).toHaveBeenCalledWith('/settings/webhooks/7/test');
        expect(requests('/deliveries/dt')).toHaveLength(2);

        await click('sk-button.refresh');
        expect(requests('/deliveries/dt')).toHaveLength(3);
    });

    it('keeps the two tables out of each other’s page and search after a reload', async () => {
        setUrl('tab=webhooks&page=3&filter[search]=bot');
        await mountTab();

        expect(requests('/webhooks/dt').some((url) => url.includes('page=3') && url.includes('bot'))).toBe(true);
        expect(requests('/deliveries/dt').at(-1)).toContain('page=1');
        expect(requests('/deliveries/dt').at(-1)).not.toContain('search');
        // The deliveries write nothing to the URL either.
        expect(window.location.search).toContain('tab=webhooks');
        expect(window.location.search).toContain('bot');
    });

    it('warns when the queue runs in the request', async () => {
        await mountTab();
        expect(document.body.textContent).not.toContain('sk-webhooks.queue_sync_warning');
        wrapper.unmount();

        queueIsSync = true;
        await mountTab();
        expect(document.body.textContent).toContain('sk-webhooks.queue_sync_warning');
    });
});
