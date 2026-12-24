import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { h } from 'vue';
import { shallowMount, flushPromises } from '@vue/test-utils';
import { DB } from '../core';

// CSV export button: visibility, disabled states and the URL it navigates to.
let response: Record<string, unknown> = {};
const apiGet = vi.fn(() => Promise.resolve(response));
const apiPost = vi.fn((_url: string): Promise<unknown> => Promise.resolve(null));
const toastAdd = vi.fn();
const trans = vi.hoisted(() => vi.fn((key: string, _replacements?: Record<string, string>) => key));

vi.mock('@/composables/useApi', () => ({
    useApi: () => ({ get: apiGet, post: apiPost, put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));
vi.mock('laravel-vue-i18n', async (importOriginal) => ({
    ...(await importOriginal<typeof import('laravel-vue-i18n')>()),
    trans,
}));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
// Deploy sub-path ('' = root deploy); the real helper derives it from Inertia's page URL.
const basePath = vi.hoisted(() => ({ value: '' }));
vi.mock('@/composables/useBasePath', () => ({
    withBasePath: (path: string) => (path.startsWith('/') ? `${basePath.value}${path}` : path),
}));
vi.mock('@/composables/useRefreshBus', () => ({
    useRefreshBus: () => ({ on: vi.fn(), off: vi.fn(), emit: vi.fn() }),
}));

// The component registers PrimeVue's tooltip locally — capture the text it is given.
const tooltips: string[] = [];
vi.mock('primevue/tooltip', () => ({
    default: {
        mounted: (_el: unknown, b: { value: string }) => tooltips.push(b.value),
        updated: (_el: unknown, b: { value: string }) => tooltips.push(b.value),
    },
}));

const { default: SkDatatable } = await import('../SkDatatable.vue');

function payload(total: number, extra: Record<string, unknown> = {}) {
    return { data: [], total, per_page: 10, current_page: 1, last_page: 1, from: 0, to: 0, ...extra };
}

async function mountTable(exportUrl: string | null, queue?: string) {
    window.history.replaceState({}, '', '/admin/users');

    const builder = DB.table()
        .route('/api/users/dt-api')
        .columnToggle()
        .addFilters(DB.filter().key('status').type('select').options([{ label: 'Active', value: 'active' }]))
        .addColumns(DB.column().key('name').label('Name'), DB.column().key('email').label('Email'));
    if (exportUrl || queue) builder.exportable(exportUrl, { queue });

    const wrapper = shallowMount(SkDatatable, {
        props: { config: builder.build() },
        global: {
            mocks: { $t: (k: string) => k },
            // shallowMount stubs SkCard, which hosts the table in its `content` slot — render it through.
            stubs: { SkCard: { render() { return h('div', (this as { $slots: { content?: () => unknown } }).$slots.content?.()); } } },
        },
    });
    await flushPromises();
    return wrapper;
}

describe('SkDatatable — CSV export button', () => {
    const originalLocation = window.location;
    let assigned = '';

    beforeEach(() => {
        sessionStorage.clear();
        localStorage.clear();
        tooltips.length = 0;
        assigned = '';
        basePath.value = '';
        apiGet.mockClear();
        apiPost.mockReset().mockResolvedValue(null);
        toastAdd.mockClear();
        trans.mockClear();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: {
                get href() {
                    return assigned;
                },
                set href(v: string) {
                    assigned = v;
                },
                search: '',
                pathname: '/admin/users',
            },
        });
    });

    afterEach(() => {
        Object.defineProperty(window, 'location', { configurable: true, value: originalLocation });
    });

    it('is absent without an exportUrl', async () => {
        response = payload(5);
        const wrapper = await mountTable(null);

        expect(wrapper.find('button[aria-label="sk-datatable.export"]').exists()).toBe(false);
    });

    it('is disabled when the table is empty', async () => {
        response = payload(0);
        const wrapper = await mountTable('/admin/users/export');
        const btn = wrapper.find('button[aria-label="sk-datatable.export"]');

        expect(btn.exists()).toBe(true);
        expect(btn.attributes('disabled')).toBeDefined();
    });

    it('is disabled with the over-limit tooltip when total exceeds export_max_rows', async () => {
        response = payload(500, { export_max_rows: 100 });
        const wrapper = await mountTable('/admin/users/export');
        const btn = wrapper.find('button[aria-label="sk-datatable.export"]');

        expect(btn.attributes('disabled')).toBeDefined();
        expect(tooltips).toContain('sk-datatable.export_too_many');
    });

    it('navigates to the export URL with filters, sort and columns but no page/per_page', async () => {
        response = payload(5, { export_max_rows: 100 });
        const wrapper = await mountTable('/admin/users/export');
        expect(wrapper.exists()).toBe(true);

        // Restore a sort + filter the same way a returning user would.
        sessionStorage.setItem(
            'dt:/api/users/dt-api',
            JSON.stringify({ search: 'ann', sortKey: 'name', sortOrder: 'desc', page: 3, perPage: 10, filters: { status: 'active' } }),
        );
        sessionStorage.setItem('dt:/api/users/dt-api:reload', '1');
        const w2 = await mountTable('/admin/users/export');

        const btn = w2.find('button[aria-label="sk-datatable.export"]');
        expect(btn.attributes('disabled')).toBeUndefined();
        await btn.trigger('click');

        expect(assigned.startsWith('/admin/users/export?')).toBe(true);
        const params = new URL(assigned, 'http://x').searchParams;
        expect(params.get('filter[search]')).toBe('ann');
        expect(params.get('filter[status]')).toBe('active');
        expect(params.get('sort')).toBe('-name');
        expect(params.get('columns')).toBe('name,email');
        expect(params.has('page')).toBe(false);
        expect(params.has('per_page')).toBe(false);
    });

    it('prefixes the deploy sub-path, like useApi does for the table data', async () => {
        response = payload(5, { export_max_rows: 100 });
        basePath.value = '/panel';
        const wrapper = await mountTable('/admin/users/export');

        await wrapper.find('button[aria-label="sk-datatable.export"]').trigger('click');

        expect(assigned.startsWith('/panel/admin/users/export?')).toBe(true);
    });

    describe('with a queue key', () => {
        const caps = { export_max_rows: 100, export_queued_max_rows: 1000 };
        const button = (wrapper: Awaited<ReturnType<typeof mountTable>>) =>
            wrapper.find('button[aria-label="sk-datatable.export"]');

        it('still downloads directly up to export_max_rows', async () => {
            response = payload(100, caps);
            const wrapper = await mountTable('/admin/users/export', 'users');
            await button(wrapper).trigger('click');

            expect(assigned.startsWith('/admin/users/export?')).toBe(true);
            expect(apiPost).not.toHaveBeenCalled();
        });

        it('queues the filtered set above export_max_rows and confirms it once', async () => {
            sessionStorage.setItem(
                'dt:/api/users/dt-api',
                JSON.stringify({ search: 'ann', sortKey: 'name', sortOrder: 'desc', page: 3, perPage: 10, filters: { status: 'active' } }),
            );
            sessionStorage.setItem('dt:/api/users/dt-api:reload', '1');
            response = payload(1000, caps);
            const wrapper = await mountTable('/admin/users/export', 'users');

            expect(button(wrapper).attributes('disabled')).toBeUndefined();
            expect(tooltips.at(-1)).toBe('sk-datatable.export_queue');

            await button(wrapper).trigger('click');
            await flushPromises();

            const url = new URL(apiPost.mock.calls[0][0], 'http://x');
            expect(url.pathname).toBe('/datatable-exports/users');
            expect(Object.fromEntries(url.searchParams)).toEqual({
                'filter[search]': 'ann',
                'filter[status]': 'active',
                sort: '-name',
                columns: 'name,email',
            });
            expect(assigned).toBe('');
            expect(toastAdd).toHaveBeenCalledOnce();
            expect(toastAdd.mock.calls[0][0]).toMatchObject({ detail: 'sk-datatable.export_queued', group: 'bc' });
        });

        it('sends one request on a double click and shows the loading state meanwhile', async () => {
            let finish!: (value: unknown) => void;
            apiPost.mockImplementationOnce(() => new Promise((resolve) => (finish = resolve)));
            response = payload(500, caps);
            const wrapper = await mountTable('/admin/users/export', 'users');

            // Two native clicks in one tick: the second lands before Vue renders `disabled`.
            const el = button(wrapper).element as HTMLButtonElement;
            el.click();
            el.click();
            await flushPromises();

            expect(apiPost).toHaveBeenCalledOnce();
            expect(button(wrapper).attributes('disabled')).toBeDefined();
            expect(button(wrapper).attributes('aria-busy')).toBe('true');
            expect(button(wrapper).find('.pi-spinner').exists()).toBe(true);

            finish(null);
            await flushPromises();
            expect(button(wrapper).attributes('disabled')).toBeUndefined();
            expect(button(wrapper).find('.pi-spinner').exists()).toBe(false);
        });

        it('re-enables the button after a failed request, without a second message', async () => {
            apiPost.mockRejectedValueOnce(new Error('403'));
            response = payload(500, caps);
            const wrapper = await mountTable('/admin/users/export', 'users');
            await button(wrapper).trigger('click');
            await flushPromises();

            // useApi shows the error itself.
            expect(toastAdd).not.toHaveBeenCalled();
            expect(button(wrapper).attributes('disabled')).toBeUndefined();
        });

        it.each([
            ['above the queued cap', 1001, caps, 'users', '1000'],
            ['when the server sends no queued cap', 101, { export_max_rows: 100 }, 'users', '100'],
            ['without a queue key', 101, caps, undefined, '100'],
        ])('is disabled %s, naming the cap that applies', async (_label, total, extra, queue, max) => {
            response = payload(total, extra);
            const wrapper = await mountTable('/admin/users/export', queue);

            expect(button(wrapper).attributes('disabled')).toBeDefined();
            expect(tooltips.at(-1)).toBe('sk-datatable.export_too_many');
            expect(trans).toHaveBeenLastCalledWith('sk-datatable.export_too_many', { max });
        });

        it('stays off when the url is null', async () => {
            response = payload(500, caps);
            const wrapper = await mountTable(null, 'users');

            expect(button(wrapper).exists()).toBe(false);
            const config = DB.table().route('/dt').addColumns(DB.column().key('id')).exportable(null, { queue: 'users' }).build();
            expect(config.exportQueue).toBeUndefined();
        });
    });
});
