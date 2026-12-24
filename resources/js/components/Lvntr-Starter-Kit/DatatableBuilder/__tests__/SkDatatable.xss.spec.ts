// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { h } from 'vue';
import { flushPromises, mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { DB } from '../core';
import { escapeHtml } from '../core/escapeHtml';

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', async (importOriginal) => ({
    ...(await importOriginal<typeof import('laravel-vue-i18n')>()),
    trans: (key: string) => key,
}));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => ({}) }));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => path }));

const { default: SkDatatable } = await import('../SkDatatable.vue');

describe('escapeHtml', () => {
    it('escapes HTML-significant characters', () => {
        expect(escapeHtml(`<>&"'`)).toBe('&lt;&gt;&amp;&quot;&#039;');
    });

    it('turns an XSS payload into inert text', () => {
        const escaped = escapeHtml('<img src=x onerror="globalThis.__xss = true">');

        expect(escaped).toContain('&lt;img');
        expect(escaped).not.toContain('<img');
        expect(escaped).not.toContain('<');
        expect(escaped).not.toContain('>');
    });

    it('stringifies non-string values without throwing', () => {
        expect([escapeHtml(null), escapeHtml(undefined), escapeHtml(42), escapeHtml({ nested: true })]).toEqual([
            '',
            '',
            '42',
            '[object Object]',
        ]);
    });
});

describe('ColumnBuilder custom renderer escaping', () => {
    it('uses the supplied escape helper for user-controlled values', () => {
        const column = DB.column<{ name: string }>()
            .key('name')
            .render((row, escape) => escape(row.name))
            .build();
        const payload = '<img src=x onerror="globalThis.__xss = true">';

        expect(column.render).toBeTypeOf('function');

        const rendered = column.render?.({ name: payload }, escapeHtml);

        expect(rendered).toContain('&lt;img');
        expect(rendered).not.toContain('<img');
    });
});

describe('SkDatatable with a view shared by another user', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
        sessionStorage.clear();
        localStorage.clear();
    });

    it('shows its name, search and filter value as text only', async () => {
        const payload = (id: string) => `<img src=x data-xss="${id}">`;
        const list = {
            can_share: false,
            default_id: 7,
            views: [
                {
                    id: 7,
                    name: payload('name'),
                    is_shared: true,
                    is_own: false,
                    can_delete: false,
                    view: {
                        search: payload('search'),
                        sortKey: payload('sort'),
                        sortOrder: 'asc',
                        perPage: 10,
                        filters: { status: payload('filter') },
                        order: [payload('column'), 'name'],
                        hidden: [],
                    },
                },
            ],
        };
        const rows = { data: [{ id: 1, name: 'Ada' }], total: 1, per_page: 10, current_page: 1, last_page: 1, from: 1, to: 1 };
        vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
        vi.stubGlobal('fetch', async (url: string) => ({
            ok: true,
            status: 200,
            json: async () => ({ success: true, status: 200, message: '', data: url.startsWith('/rows') ? rows : list }),
        }));

        const slot = (name: string) => ({
            methods: { hide() {}, toggle() {} },
            render(this: { $slots: Record<string, (() => unknown) | undefined> }) {
                return h('div', this.$slots[name]?.() as never);
            },
        });
        const wrapper = mount(SkDatatable, {
            attachTo: document.body,
            props: {
                config: DB.table()
                    .route('/rows')
                    .addColumns(DB.column().key('name').label('Name'))
                    .addFilters(DB.filter().key('status').options([{ label: 'Active', value: 'active' }]))
                    .savedViews({ server: 'users' })
                    .build(),
            },
            global: {
                plugins: [PrimeVue],
                mocks: { $t: (key: string, params?: Record<string, string>) => `${key} ${params?.name ?? ''}` },
                directives: { tooltip: {} },
                stubs: { SkCard: slot('content'), Popover: slot('default') },
            },
        });
        await flushPromises();

        // The view was applied, so its values did reach the screen.
        expect(wrapper.find<HTMLInputElement>('.sk-dt-search input').element.value).toBe(payload('search'));
        expect(wrapper.find('.sk-dt-views__item').text()).toContain(payload('name'));
        expect((wrapper.vm as unknown as { activeFilters: Record<string, unknown> }).activeFilters.status).toBe(payload('filter'));
        expect(document.querySelectorAll('[data-xss]')).toHaveLength(0);
        wrapper.unmount();
    });
});
