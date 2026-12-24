import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/** The maintenance tab with the real password dialog; only the server is faked. */

const get = vi.fn();
const post = vi.fn();
const del = vi.fn();
const toastAdd = vi.fn();
const reload = vi.fn();
const fetchMock = vi.fn();
const asked: Array<{ accept: () => unknown }> = [];

vi.mock('@inertiajs/vue3', () => ({ router: { reload } }));
vi.mock('@/composables/useApi', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/composables/useApi')>()),
    useApi: () => ({ get, post, delete: del }),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({
        confirmAction: ({ onAccept }: { onAccept: () => unknown }) => asked.push({ accept: onAccept }),
    }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));

const trans = (key: string) => key;
vi.mock('laravel-vue-i18n', () => ({ trans, getActiveLanguage: () => 'en' }));

const { ApiError } = await import('@/composables/useApi');
const { default: MaintenanceTab } = await import('../MaintenanceTab.vue');

window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
})) as unknown as typeof window.matchMedia;

const LINK = 'https://app.test/let-me-in';
const up = { active: false, bypass_url: null, single_server: true };
const down = { active: true, bypass_url: LINK, single_server: true };

const apiError = (status: number) =>
    new ApiError(status, { success: false, status, message: `failed ${status}`, data: null });

let wrapper: VueWrapper;

async function mountTab(): Promise<void> {
    wrapper = mount(MaintenanceTab, {
        attachTo: document.body,
        global: { plugins: [PrimeVue], mocks: { $t: trans } },
    });
    await flushPromises();
}

const button = (name: string) =>
    [...document.querySelectorAll<HTMLButtonElement>('button')].find(
        (el) => (el.getAttribute('aria-label') ?? el.textContent)?.trim() === name,
    );

async function clickAndAccept(name: string): Promise<void> {
    button(name)!.click();
    void asked.at(-1)!.accept();
    await flushPromises();
}

describe('MaintenanceTab', () => {
    beforeEach(() => {
        vi.resetAllMocks();
        asked.length = 0;
        vi.stubGlobal('fetch', fetchMock);
        get.mockResolvedValue(up);
        // The password was not confirmed lately; any password is right.
        fetchMock.mockImplementation(async (_url: string, init: RequestInit) =>
            init.method === 'GET'
                ? new Response(JSON.stringify({ confirmed: false }), { status: 200 })
                : new Response(null, { status: 201 }),
        );
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    it('says what stops and how to get back in before the site is closed', async () => {
        await mountTab();

        expect(wrapper.text()).toContain('sk-maintenance.status.off');
        expect(wrapper.text()).toContain('sk-maintenance.effects.schedule');
        expect(wrapper.text()).toContain('sk-maintenance.recovery');
        expect(wrapper.text()).toContain('sk-maintenance.single_server');
        expect(button('sk-maintenance.disable')).toBeUndefined();
    });

    it('asks for the password, closes the site and shows the link', async () => {
        post.mockResolvedValue(down);
        await mountTab();
        await clickAndAccept('sk-maintenance.enable');

        expect(post).not.toHaveBeenCalled();
        const dialog = document.querySelector('[role="dialog"]')!;
        const input = dialog.querySelector('input')!;
        input.value = 'any';
        input.dispatchEvent(new Event('input'));
        dialog.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();

        expect(post).toHaveBeenCalledExactlyOnceWith('/settings/maintenance');
        expect(wrapper.find<HTMLInputElement>('input[readonly]').element.value).toBe(LINK);
        expect(reload).toHaveBeenCalledWith({ only: ['systemBanner'] });
    });

    it('opens the site again without a password', async () => {
        get.mockResolvedValue(down);
        del.mockResolvedValue(up);
        await mountTab();
        await clickAndAccept('sk-maintenance.disable');

        expect(fetchMock).not.toHaveBeenCalled();
        expect(del).toHaveBeenCalledExactlyOnceWith('/settings/maintenance');
        expect(wrapper.text()).toContain('sk-maintenance.status.off');
        expect(wrapper.find('input[readonly]').exists()).toBe(false);
    });

    it('shows why it failed and keeps the state', async () => {
        get.mockResolvedValueOnce(down).mockRejectedValue(apiError(503));
        del.mockRejectedValue(apiError(503));
        await mountTab();
        await clickAndAccept('sk-maintenance.disable');

        expect(toastAdd).toHaveBeenCalledWith(expect.objectContaining({ severity: 'error', detail: 'failed 503' }));
        expect(wrapper.find<HTMLInputElement>('input[readonly]').element.value).toBe(LINK);
        expect(reload).not.toHaveBeenCalled();
    });

    it('says so when the site was closed without a link', async () => {
        get.mockResolvedValue({ ...down, bypass_url: null, single_server: false });
        await mountTab();

        expect(wrapper.text()).toContain('sk-maintenance.link.missing');
        expect(wrapper.text()).not.toContain('sk-maintenance.single_server');
    });

    it('offers another try when the state cannot be loaded', async () => {
        get.mockRejectedValueOnce(new TypeError('offline'));
        await mountTab();
        expect(wrapper.get('[role="alert"]').text()).toBe('sk-maintenance.errors.load_failed');

        button('sk-button.refresh')!.click();
        await flushPromises();
        expect(wrapper.text()).toContain('sk-maintenance.status.off');
    });
});
