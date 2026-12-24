// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { h } from 'vue';
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { DB } from '../core';
import type { ServerView } from '../useServerViews';

// Views kept in the account: the menu, and the order in which a table picks its opening state.
const toastAdd = vi.fn();
const confirmDelete = vi.fn();
const confirmAction = vi.fn();

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));
vi.mock('laravel-vue-i18n', async (importOriginal) => ({
    ...(await importOriginal<typeof import('laravel-vue-i18n')>()),
    trans: (key: string) => key,
}));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => ({ confirmDelete, confirmAction }) }));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => path }));

const { default: SkDatatable } = await import('../SkDatatable.vue');

const ROUTE = '/api/users/dt';
const VIEWS = '/datatable-views/users';

function view(id: number, name: string, extra: Partial<ServerView> = {}): ServerView {
    return {
        id,
        name,
        is_shared: false,
        is_own: true,
        can_delete: true,
        view: {
            search: 'ada',
            sortKey: 'email',
            sortOrder: 'desc',
            perPage: 20,
            filters: { status: 'active' },
            order: ['email', 'name'],
            hidden: [],
        },
        ...extra,
    };
}

let list: { can_share: boolean; default_id: number | null; views: ServerView[] };
let answerList: () => Promise<unknown>;
let answerWrite: () => unknown;
/** Column meta of the rows endpoint; most backends of these tests send none. */
let columns: { key: string; visible?: boolean }[] | undefined;
const tableRequests: URLSearchParams[] = [];
const writes: { method: string; url: string; body?: unknown }[] = [];

const envelope = (data: unknown, status = 200) => ({
    ok: status < 400,
    status,
    json: async () => ({ success: status < 400, status, message: 'Refused', data }),
});

const fetchMock = vi.fn(async (url: string, options: RequestInit) => {
    if (url.startsWith(ROUTE)) {
        tableRequests.push(new URL(url, 'http://x').searchParams);
        const data = { data: [{ id: 1, name: 'Ada' }], total: 1, per_page: 10, current_page: 1, last_page: 1, from: 1, to: 1, columns };
        return envelope(data);
    }
    if (options.method === 'GET') return answerList();
    writes.push({ method: options.method!, url, body: options.body ? JSON.parse(String(options.body)) : undefined });
    return answerWrite();
});

function holdList(): () => Promise<void> {
    let release!: () => void;
    answerList = () => new Promise((resolve) => (release = () => resolve(envelope(list))));
    return async () => {
        release();
        await flushPromises();
    };
}

let wrapper: VueWrapper;

async function mountTable(server: string | null = 'users') {
    const config = DB.table()
        .route(ROUTE)
        .addColumns(DB.column().key('name').label('Name'), DB.column().key('email').label('Email'))
        .addFilters(DB.filter().key('status').options([{ label: 'Active', value: 'active' }, { label: 'Passive', value: 'passive' }]))
        .savedViews({ server })
        .build();

    wrapper = shallowMount(SkDatatable, {
        props: { config, refreshKey: 'users-table' },
        global: {
            mocks: { $t: (key: string, params?: Record<string, string>) => (params?.name ? `${key} ${params.name}` : key) },
            plugins: [PrimeVue],
            stubs: {
                SkCard: { render() { return h('div', (this as { $slots: { content?: () => unknown } }).$slots.content?.()); } },
                Popover: { methods: { hide() {}, toggle() {} }, render() { return h('div', (this as { $slots: { default?: () => unknown } }).$slots.default?.()); } },
                InputText: false,
                Button: false,
            },
        },
    });
    await flushPromises();
}

/** Past the 350ms search debounce and the 500ms guard, twice. */
const settle = async () => {
    await vi.advanceTimersByTimeAsync(2000);
    await flushPromises();
};
const loading = () => wrapper.find('.sk-dt__loading').exists();
const searchBox = () => wrapper.find<HTMLInputElement>('.sk-dt-search input');
const filters = () => (wrapper.vm as unknown as { activeFilters: Record<string, unknown> }).activeFilters;
const button = (label: string) => wrapper.find<HTMLButtonElement>(`button[aria-label="${label}"]`);
const names = () => wrapper.findAll('.sk-dt-views__item').map((el) => el.find('.sk-dt-colmenu__label').text());

const localView = { name: 'Old', search: 'x', sortKey: '', sortOrder: 'asc', perPage: 10, filters: {}, order: ['name', 'email'], hidden: [] };
const storeLocal = (...views: unknown[]) => localStorage.setItem(`dt:views:${ROUTE}`, JSON.stringify(views));
const storedLocal = () => JSON.parse(localStorage.getItem(`dt:views:${ROUTE}`) ?? '[]') as { name: string }[];

beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    window.history.replaceState({}, '', '/admin/users');
    sessionStorage.clear();
    localStorage.clear();
    list = { can_share: true, default_id: null, views: [view(1, 'Admins'), view(2, 'Team', { is_shared: true })] };
    answerList = async () => envelope(list);
    answerWrite = () => envelope(list);
    columns = undefined;
    tableRequests.length = 0;
    writes.length = 0;
    fetchMock.mockClear();
    toastAdd.mockClear();
    confirmDelete.mockClear();
    confirmAction.mockClear();
    vi.stubGlobal('fetch', fetchMock);
    vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
});

afterEach(() => {
    wrapper.unmount();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('SkDatatable — opening order', () => {
    it('opens with the default view and asks for the rows once', async () => {
        list.default_id = 1;
        await mountTable();
        await settle();

        expect(tableRequests).toHaveLength(1);
        const [request] = tableRequests;
        expect(request.get('filter[search]')).toBe('ada');
        expect(request.get('filter[status]')).toBe('active');
        expect(request.get('sort')).toBe('-email');
        expect(request.get('per_page')).toBe('20');
        expect(request.get('columns')).toBe('email,name');
    });

    it.each([100, 400, 900])('shows the loading state until a list answering after %i ms, still one request', async (ms) => {
        list.default_id = 1;
        const answer = holdList();
        await mountTable();
        await vi.advanceTimersByTimeAsync(ms);
        expect(loading()).toBe(true);
        expect(tableRequests).toHaveLength(0);

        await answer();
        await settle();
        expect(loading()).toBe(false);
        expect(tableRequests).toHaveLength(1);
        expect(tableRequests[0].get('filter[search]')).toBe('ada');
    });

    it('opens with the config when there is no default, or it is gone', async () => {
        list.default_id = 99;
        await mountTable();
        await settle();

        expect(tableRequests).toHaveLength(1);
        expect(tableRequests[0].has('filter[search]')).toBe(false);
        expect(tableRequests[0].get('per_page')).toBe('10');
    });

    it.each(['sort=name', 'page=2', 'per_page=50', 'filter[search]=bob', 'filter[status]=passive'])(
        'a URL with %s wins, without waiting for the list',
        async (query) => {
            list.default_id = 1;
            const answer = holdList();
            window.history.replaceState({}, '', `/admin/users?${query}`);
            await mountTable();
            expect(tableRequests).toHaveLength(1);

            await answer();
            await settle();
            expect(tableRequests).toHaveLength(1);
            const [name, value] = query.split('=');
            expect(tableRequests[0].get(name)).toBe(value);
            expect(tableRequests[0].get('filter[search]')).not.toBe('ada');
        },
    );

    it.each(['type=x', 'sort=session_date&page=3', 'filter[other]=1'])('a URL with only %s is not a state of this table', async (query) => {
        list.default_id = 1;
        window.history.replaceState({}, '', `/admin/users?${query}`);
        await mountTable();
        await settle();

        expect(tableRequests).toHaveLength(1);
        expect(tableRequests[0].get('filter[search]')).toBe('ada');
        expect(tableRequests[0].get('page')).toBe('1');
    });

    it('the state of a reload wins, even an empty one and next to an unrelated parameter', async () => {
        list.default_id = 1;
        window.history.replaceState({}, '', '/admin/users?type=x');
        sessionStorage.setItem(`dt:${ROUTE}`, JSON.stringify({ search: '', sortKey: 'name', sortOrder: 'asc', page: 1, perPage: 10, filters: {} }));
        sessionStorage.setItem(`dt:${ROUTE}:reload`, '1');
        await mountTable();
        await settle();

        expect(tableRequests).toHaveLength(1);
        expect(tableRequests[0].get('sort')).toBe('name');
        expect(tableRequests[0].has('filter[search]')).toBe(false);
    });

    it.each([
        ['before the search is debounced', 100],
        ['after the search has fetched', 600],
    ])('a search entered while waiting wins, list answering %s', async (_title, ms) => {
        list.default_id = 1;
        const answer = holdList();
        await mountTable();
        await searchBox().setValue('bob');
        await vi.advanceTimersByTimeAsync(ms);
        await answer();
        await settle();

        expect(tableRequests.map((r) => r.get('filter[search]'))).toEqual(['bob']);
        expect(tableRequests[0].has('filter[status]')).toBe(false);
        expect(searchBox().element.value).toBe('bob');
        expect(loading()).toBe(false);
    });

    it('a filter picked while waiting wins and does not wait', async () => {
        list.default_id = 1;
        const answer = holdList();
        await mountTable();
        filters().status = 'passive';
        await flushPromises();
        expect(tableRequests).toHaveLength(1);

        await answer();
        await settle();
        expect(tableRequests).toHaveLength(1);
        expect(tableRequests[0].get('filter[status]')).toBe('passive');
        expect(tableRequests[0].has('filter[search]')).toBe(false);
    });

    it('a search typed on right after the default was applied is fetched', async () => {
        list.default_id = 1;
        await mountTable();
        await searchBox().setValue('adam');
        await settle();

        expect(tableRequests.map((r) => r.get('filter[search]'))).toEqual(['ada', 'adam']);
    });

    it('a refresh from outside does not cost the default view', async () => {
        list.default_id = 1;
        const answer = holdList();
        await mountTable();
        await (wrapper.vm as unknown as { refresh: () => Promise<void> }).refresh();
        await answer();
        await settle();

        expect(tableRequests.map((r) => r.get('filter[search]'))).toEqual(['ada']);
    });

    it('fetches nothing once the table is gone', async () => {
        const answer = holdList();
        await mountTable();
        wrapper.unmount();
        await answer();
        await settle();

        expect(tableRequests).toHaveLength(0);
    });

    it('places a column only the server knows, and sorts by it once it is confirmed', async () => {
        columns = [{ key: 'name' }, { key: 'email' }, { key: 'updated_at', visible: false }];
        const known = view(1, 'Recent');
        known.view = { ...known.view, order: ['name', 'updated_at', 'email'] };
        list = { ...list, default_id: 1, views: [known] };
        await mountTable();
        await settle();
        expect(tableRequests).toHaveLength(1);
        expect(tableRequests[0].get('columns')!.split(',').sort()).toEqual(['email', 'name', 'updated_at']);
        const keys = () => (wrapper.vm as unknown as { displayColumns: { key: string }[] }).displayColumns.map((c) => c.key);
        expect(keys()).toEqual(['name', 'updated_at', 'email']);

        wrapper.unmount();
        localStorage.clear();
        tableRequests.length = 0;
        window.history.replaceState({}, '', '/admin/users');
        known.view.sortKey = 'updated_at';
        await mountTable();
        await settle();
        // Never sent before the server has published the column: an unknown sort is a 400.
        expect(tableRequests.map((r) => r.get('sort'))).toEqual([null, '-updated_at']);
    });

    it('drops a sort the table does not know', async () => {
        list.default_id = 1;
        list.views[0].view.sortKey = 'dropped';
        list.views[0].view.order = ['dropped', 'name', 'email'];
        await mountTable();
        await settle();

        expect(tableRequests).toHaveLength(1);
        expect(tableRequests[0].has('sort')).toBe(false);
    });

    it('does not take a sort from the column order this browser remembers', async () => {
        columns = [{ key: 'name' }, { key: 'email' }];
        localStorage.setItem(`dt:cols:${ROUTE}`, JSON.stringify({ order: ['name', 'dropped', 'email'], hidden: [] }));
        list.default_id = 1;
        list.views[0].view.sortKey = 'dropped';
        await mountTable();
        await settle();

        expect(tableRequests.length).toBeGreaterThan(0);
        expect(tableRequests.every((request) => !request.has('sort'))).toBe(true);
    });

    it('survives a view whose empty texts came back as null', async () => {
        list.default_id = 1;
        list.views[0].view = { ...list.views[0].view, search: null, sortKey: null, filters: [] } as never;
        await mountTable();
        await settle();

        expect(tableRequests).toHaveLength(1);
        expect(wrapper.find('tbody').text()).toContain('Ada');
        expect(tableRequests[0].has('filter[search]')).toBe(false);
    });
});

describe('SkDatatable — a failed list', () => {
    it('leaves the table working without a toast and hides saving', async () => {
        answerList = async () => envelope(null, 500);
        storeLocal(localView);
        await mountTable();
        await settle();

        expect(tableRequests).toHaveLength(1);
        expect(loading()).toBe(false);
        expect(toastAdd).not.toHaveBeenCalled();
        expect(wrapper.find('.sk-dt-views__save').exists()).toBe(false);
        expect(wrapper.text()).toContain('sk-datatable.views_unavailable');
        // The views of this browser still apply, but cannot move.
        expect(names()).toEqual(['Old']);
        expect(button('Old: sk-datatable.view_to_account').exists()).toBe(false);
    });
});

describe('SkDatatable — account views menu', () => {
    it('saves the present state and takes the answer as the new list', async () => {
        await mountTable();
        await settle();
        await searchBox().setValue('eve');
        await settle();
        answerWrite = () => envelope({ ...list, views: [view(3, 'Eve')] });
        await wrapper.find('.sk-dt-views__save input').setValue('  Eve ');
        await wrapper.find('.sk-dt-views__save').trigger('submit');
        await flushPromises();

        expect(writes).toEqual([
            {
                method: 'POST',
                url: VIEWS,
                body: {
                    name: 'Eve',
                    view: { search: 'eve', sortKey: '', sortOrder: 'asc', perPage: 10, filters: { status: null }, order: ['name', 'email'], hidden: [] },
                },
            },
        ]);
        expect(names()).toEqual(['Eve']);
        expect(wrapper.find<HTMLInputElement>('.sk-dt-views__save input').element.value).toBe('');
        expect(storedLocal()).toEqual([]);
    });

    it('keeps the list and the typed name when a save is refused, and shows why', async () => {
        await mountTable();
        answerWrite = () => envelope(null, 422);
        await wrapper.find('.sk-dt-views__save input').setValue('Eve');
        await wrapper.find('.sk-dt-views__save').trigger('submit');
        await flushPromises();

        expect(names()).toEqual(['Admins', 'Team']);
        expect(wrapper.find<HTMLInputElement>('.sk-dt-views__save input').element.value).toBe('Eve');
        expect(toastAdd.mock.calls[0][0]).toMatchObject({ detail: 'Refused' });
    });

    it('marks and toggles the default', async () => {
        list.default_id = 1;
        await mountTable();
        const star = (name: string) => button(`${name}: sk-datatable.view_default`);
        expect(star('Admins').attributes('aria-pressed')).toBe('true');
        expect(star('Team').attributes('aria-pressed')).toBe('false');

        answerWrite = () => envelope({ ...list, default_id: 2 });
        await star('Team').trigger('click');
        await flushPromises();
        expect(star('Admins').attributes('aria-pressed')).toBe('false');
        await star('Team').trigger('click');
        await flushPromises();

        expect(writes).toEqual([
            { method: 'PUT', url: `${VIEWS}/default`, body: { view_id: 2 } },
            { method: 'PUT', url: `${VIEWS}/default`, body: { view_id: null } },
        ]);
    });

    it('offers sharing for own views only, and unsharing also without the permission', async () => {
        const foreign = view(3, 'Foreign', { is_shared: true, is_own: false, can_delete: false });
        list.views.push(foreign);
        const labels = () =>
            wrapper.findAll('.sk-dt-views__item').map((el) =>
                el.findAll('button').map((b) => b.attributes('aria-label') ?? '').filter((l) => /share|delete/.test(l)));

        await mountTable();
        expect(labels()).toEqual([
            ['Admins: sk-datatable.view_share', 'sk-datatable.delete_view Admins'],
            ['Team: sk-datatable.view_unshare', 'sk-datatable.delete_view Team'],
            [],
        ]);
        await button('Admins: sk-datatable.view_share').trigger('click');
        await flushPromises();
        await button('Team: sk-datatable.view_unshare').trigger('click');
        await flushPromises();
        expect(writes).toEqual([
            { method: 'PATCH', url: `${VIEWS}/1`, body: { is_shared: true } },
            { method: 'PATCH', url: `${VIEWS}/2`, body: { is_shared: false } },
        ]);

        wrapper.unmount();
        list.can_share = false;
        await mountTable();
        expect(labels()).toEqual([
            ['sk-datatable.delete_view Admins'],
            ['Team: sk-datatable.view_unshare', 'sk-datatable.delete_view Team'],
            [],
        ]);
    });

    it('deletes a private view at once and asks before a shared one', async () => {
        await mountTable();
        await button('sk-datatable.delete_view Admins').trigger('click');
        await flushPromises();
        expect(confirmDelete).not.toHaveBeenCalled();
        expect(writes).toEqual([{ method: 'DELETE', url: `${VIEWS}/1`, body: undefined }]);

        await button('sk-datatable.delete_view Team').trigger('click');
        await flushPromises();
        expect(writes).toHaveLength(1);
        (confirmDelete.mock.calls[0][0] as () => void)();
        await flushPromises();
        expect(writes[1]).toEqual({ method: 'DELETE', url: `${VIEWS}/2`, body: undefined });
    });

    it('applies a view with one request', async () => {
        await mountTable();
        await settle();
        await wrapper.find('.sk-dt-views__apply').trigger('click');
        await settle();

        expect(tableRequests).toHaveLength(2);
        expect(tableRequests[1].get('filter[search]')).toBe('ada');
    });

    it('moves a view of this browser only once the server has it', async () => {
        storeLocal(localView);
        await mountTable();
        expect(wrapper.text()).toContain('sk-datatable.views_local');
        const move = () => button('Old: sk-datatable.view_to_account').trigger('click').then(flushPromises);

        answerWrite = () => envelope(null, 422);
        await move();
        expect(storedLocal().map((v) => v.name)).toEqual(['Old']);

        answerWrite = () => envelope({ ...list, views: [view(5, 'Old')] });
        await move();
        const { name, ...snapshot } = localView;
        expect(writes[1]).toEqual({ method: 'POST', url: VIEWS, body: { name, view: snapshot } });
        expect(storedLocal()).toEqual([]);
        expect(names()).toEqual(['Old']);
        expect(wrapper.text()).not.toContain('sk-datatable.views_local');
    });

    it('asks before a moved view replaces one of the same name in the account', async () => {
        storeLocal({ ...localView, name: 'admins ' });
        await mountTable();
        await wrapper.find('.sk-dt-views__item .pi-cloud-upload').trigger('click');
        await flushPromises();
        expect(writes).toEqual([]);

        (confirmAction.mock.calls[0][0] as { onAccept: () => void }).onAccept();
        await flushPromises();
        expect(writes).toHaveLength(1);
        expect(storedLocal()).toEqual([]);
    });

    it('sends one write at a time', async () => {
        await mountTable();
        let release!: () => void;
        answerWrite = () => new Promise((resolve) => (release = () => resolve(envelope(list))));
        await button('Admins: sk-datatable.view_default').trigger('click');

        expect(button('sk-datatable.delete_view Team').element.disabled).toBe(true);
        expect(button('Team: sk-datatable.view_default').element.disabled).toBe(true);
        release();
        await flushPromises();
        expect(button('sk-datatable.delete_view Team').element.disabled).toBe(false);
    });
});

describe('SkDatatable — savedViews({ server: null })', () => {
    it('stays in the browser: no list request, no wait, no account buttons', async () => {
        storeLocal(localView);
        await mountTable(null);
        await settle();

        expect(fetchMock.mock.calls.some(([url]) => url.startsWith('/datatable-views'))).toBe(false);
        expect(tableRequests).toHaveLength(1);
        expect(names()).toEqual(['Old']);
        expect(wrapper.find('.sk-dt-views__action').exists()).toBe(false);

        await wrapper.find('.sk-dt-views__save input').setValue('Mine');
        await wrapper.find('.sk-dt-views__save').trigger('submit');
        expect(storedLocal().map((v) => v.name)).toEqual(['Old', 'Mine']);
        expect(writes).toEqual([]);
    });
});
