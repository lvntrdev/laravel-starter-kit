import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { h } from 'vue';
import { shallowMount, flushPromises } from '@vue/test-utils';
import { DB } from '../core';

// CSV export button: visibility, disabled states and the URL it navigates to.
let response: Record<string, unknown> = {};
const apiGet = vi.fn(() => Promise.resolve(response));

vi.mock('@/composables/useApi', () => ({
    useApi: () => ({ get: apiGet, post: vi.fn(), put: vi.fn(), delete: vi.fn() }),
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

async function mountTable(exportUrl: string | null, query = '') {
    window.history.replaceState({}, '', query ? `/admin/users?${query}` : '/admin/users');

    const builder = DB.table()
        .route('/api/users/dt-api')
        .columnToggle()
        .addFilters(DB.filter().key('status').type('select').options([{ label: 'Active', value: 'active' }]))
        .addColumns(DB.column().key('name').label('Name'), DB.column().key('email').label('Email'));
    if (exportUrl) builder.exportable(exportUrl);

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
});
