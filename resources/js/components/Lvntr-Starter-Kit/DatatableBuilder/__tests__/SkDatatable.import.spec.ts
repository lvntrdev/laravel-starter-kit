// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { h } from 'vue';
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { DB } from '../core';

// CSV import button. The dialog is the real one: a stub could not show that the
// first click opens it.
const apiGet = vi.fn();
const apiPost = vi.fn();

vi.mock('@/composables/useApi', () => ({
    ApiError: class extends Error {},
    useApi: () => ({ get: apiGet, post: apiPost, put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', async (importOriginal) => ({
    ...(await importOriginal<typeof import('laravel-vue-i18n')>()),
    trans: (key: string) => key,
}));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => path }));
vi.mock('@/composables/useRefreshBus', () => ({
    useRefreshBus: () => ({ on: vi.fn(), off: vi.fn(), emit: vi.fn() }),
}));

const { default: SkDatatable } = await import('../SkDatatable.vue');

const TABLE_URL = '/api/users/dt-api';
const tableRequests = () => apiGet.mock.calls.filter(([url]) => String(url).startsWith(TABLE_URL)).length;

let wrapper: VueWrapper;

async function mountTable(importKey: string | null | false) {
    const config = DB.table()
        .route(TABLE_URL)
        // Nothing else that would show the toolbar.
        .searchable(false)
        .columnToggle(false)
        .addColumns(DB.column().key('name').label('Name'))
        .importable(importKey)
        .build();

    wrapper = shallowMount(SkDatatable, {
        props: { config },
        attachTo: document.body,
        global: {
            plugins: [PrimeVue],
            mocks: { $t: (key: string) => key },
            stubs: {
                SkCard: {
                    render() {
                        return h('div', (this as { $slots: { content?: () => unknown } }).$slots.content?.());
                    },
                },
                SkImportDialog: false,
                Dialog: false,
                Portal: false,
                Teleport: false,
                Button: false,
                transition: false,
            },
        },
    });
    await flushPromises();
}

const button = () => wrapper.find('button[aria-label="sk-datatable.import_button"]');
const dialog = () => document.querySelector<HTMLElement>('.p-dialog');

describe('SkDatatable — CSV import', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/admin/users');
        sessionStorage.clear();
        localStorage.clear();
        vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
        apiPost.mockReset();
        apiGet.mockReset().mockImplementation((url: string) =>
            Promise.resolve(
                url.startsWith(TABLE_URL)
                    ? { data: [], total: 0, per_page: 10, current_page: 1, last_page: 1, from: 0, to: 0 }
                    : { columns: [{ key: 'name', label: 'Name', required: true }], max_rows: 1000 },
            ),
        );
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    it.each([null, false] as const)('has no button when the key is %s', async (key) => {
        await mountTable(key);

        expect(button().exists()).toBe(false);
    });

    it('opens the dialog on the very first click, and again after closing it', async () => {
        await mountTable('users');
        expect(dialog()).toBeNull();

        await button().trigger('click');
        await vi.waitFor(() => expect(dialog()).not.toBeNull());
        await flushPromises();
        expect(apiGet).toHaveBeenCalledWith('/datatable-imports/users');

        // Escape is bound by the dialog's enter hook: it works only if the dialog really opened.
        document.dispatchEvent(new KeyboardEvent('keydown', { code: 'Escape' }));
        await vi.waitFor(() => expect(dialog()).toBeNull());

        await button().trigger('click');
        await vi.waitFor(() => expect(dialog()).not.toBeNull());
    });

    it('reloads the rows after an import', async () => {
        await mountTable('users');
        await button().trigger('click');
        await vi.waitFor(() => expect(dialog()).not.toBeNull());

        apiPost.mockResolvedValueOnce({
            headers: ['Name'],
            mapping: { name: 0 },
            missing: [],
            rows: 1,
            sample: [{ name: 'Ada' }],
            errors: {},
            error_count: 0,
        });
        const input = dialog()!.querySelector<HTMLInputElement>('input[type="file"]')!;
        Object.defineProperty(input, 'files', { configurable: true, value: [new File(['Name\nAda'], 'users.csv')] });
        input.dispatchEvent(new Event('change'));
        await flushPromises();

        const before = tableRequests();
        apiPost.mockResolvedValueOnce({ imported: 1 });
        const start = [...dialog()!.querySelectorAll('button')].find((b) => b.textContent?.includes('import_start'))!;
        expect(start.disabled).toBe(false);
        start.click();
        await flushPromises();

        expect(apiPost.mock.calls[1][0]).toBe('/datatable-imports/users');
        expect(tableRequests()).toBe(before + 1);
        await vi.waitFor(() => expect(dialog()).toBeNull());
    });
});
