// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { h, nextTick } from 'vue';
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { DB, type EditableConfig } from '../core';

// In-cell editing. useApi is the real one over a stubbed `fetch`: what counts as "saved"
// (204, envelope, redirect, HTML) is decided there, not in the table.
const toastAdd = vi.fn();

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));
vi.mock('laravel-vue-i18n', async (importOriginal) => ({
    ...(await importOriginal<typeof import('laravel-vue-i18n')>()),
    trans: (key: string) => key,
}));
const definitions = vi.hoisted(() => ({ load: vi.fn() }));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({
        load: definitions.load,
        options: (key: string) => (key === 'orderStatus' ? [{ label: 'Open', value: 1 }, { label: 'Closed', value: 2 }] : []),
        find: (_key: string, value: unknown) => ({ label: `status-${String(value)}` }),
    }),
}));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => path }));

const { default: SkDatatable } = await import('../SkDatatable.vue');

interface Row {
    id?: number | string | null;
    name?: string | null;
    price?: number | string | null;
    status?: number | string;
}

let rows: Row[] = [];
let lastPage = 1;
/** Rows of one page; overrides `rows` when set. */
let pageRows: ((page: number) => Row[]) | null = null;
/** When set, the next table answer waits for it. */
let tableHold: Promise<void> | null = null;
const tableRequests: string[] = [];
const patches: { url: string; body: Record<string, unknown> }[] = [];
let answerPatch: () => Promise<unknown>;

function json(status: number, body: unknown, extra: Record<string, unknown> = {}) {
    return { ok: status < 400, status, redirected: false, json: async () => body, ...extra };
}
const saved = () => json(200, { success: true, status: 200, message: '', data: { any: 'thing' } });

const fetchMock = vi.fn(async (url: string, options: RequestInit) => {
    if (options.method === 'PATCH') {
        patches.push({ url, body: JSON.parse(String(options.body)) });
        return answerPatch();
    }
    tableRequests.push(url);
    const page = Number(new URL(url, 'http://x').searchParams.get('page'));
    const data = structuredClone(pageRows ? pageRows(page) : rows);
    await tableHold;
    return json(200, {
        success: true,
        data: { data, total: 30, per_page: 10, current_page: page, last_page: lastPage, from: 1, to: data.length },
    });
});

/** A PATCH that stays open until the test answers it. */
function holdPatch(): (response?: unknown) => Promise<void> {
    let release!: (value: unknown) => void;
    answerPatch = () => new Promise((resolve) => (release = resolve));
    return async (response = saved()) => {
        release(response);
        await flushPromises();
    };
}

let wrapper: VueWrapper;

interface MountOptions {
    price?: Partial<EditableConfig<Row>>;
    name?: Partial<EditableConfig<Row>>;
    selection?: unknown;
}

async function mountTable({ price, name, selection }: MountOptions = {}) {
    const url = (row: Row) => `/products/${row.id}`;
    const config = DB.table<Row>()
        .route('/api/products/dt')
        .addColumns(
            DB.column<Row>().key('name').label('Name').editable({ type: 'text', url, ...name }),
            DB.column<Row>().key('price').label('Price').editable({ type: 'number', url, ...price }),
            DB.column<Row>().key('status').label('Status').tag('definition').tagKey('orderStatus').editable({ type: 'select', url }),
        )
        .addFilters(DB.filter().key('kind').options([{ label: 'A', value: 'a' }]))
        .build();

    wrapper = shallowMount(SkDatatable, {
        props: { config, ...(selection ? { selection: selection as never } : {}) },
        attachTo: document.body,
        global: {
            plugins: [PrimeVue],
            mocks: { $t: (key: string, params?: Record<string, string>) => (params?.column ? `${key} ${params.column}` : key) },
            stubs: {
                SkCard: {
                    render() {
                        return h('div', (this as { $slots: { content?: () => unknown } }).$slots.content?.());
                    },
                },
                SkDatatableCellEditor: false,
                InputText: false,
                InputNumber: false,
                Select: false,
                Button: false,
                Portal: false,
                Teleport: false,
                VirtualScroller: false,
                transition: false,
            },
        },
    });
    await flushPromises();
}

const pencil = (column: string, rowId: number | string = 1) =>
    wrapper.find<HTMLButtonElement>(`.sk-dt__edit[data-row-id="${rowId}"][data-column="${column}"]`);
const editor = () => wrapper.find('.sk-dt-editor');
const input = () => editor().find<HTMLInputElement>('input');
const combobox = () => editor().find<HTMLElement>('[role="combobox"]');
const button = (label: string) => editor().find<HTMLButtonElement>(`button[aria-label="${label}"]`);
const focused = () => document.activeElement;

async function open(column: string, rowId: number | string = 1) {
    await pencil(column, rowId).trigger('click');
    await nextTick();
}

/** Open the text cell, type and leave it to the test to save. */
async function type(value: string) {
    await open('name');
    await input().setValue(value);
}

const key = (target: { trigger: (event: string, options: object) => Promise<void> }, name: string) =>
    target.trigger('keydown', { key: name, code: name });

describe('SkDatatable — cell editing', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/admin/products');
        sessionStorage.clear();
        localStorage.clear();
        rows = [
            { id: 1, name: 'Pen', price: '12.50', status: '1' },
            { id: 2, name: 'Ink', price: 3, status: 2 },
        ];
        lastPage = 3;
        pageRows = null;
        tableHold = null;
        tableRequests.length = 0;
        patches.length = 0;
        toastAdd.mockClear();
        definitions.load.mockClear();
        answerPatch = async () => saved();
        fetchMock.mockClear();
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    describe('edit button', () => {
        it('follows the value, which keeps its rendering, and names the column', async () => {
            await mountTable();

            expect(pencil('name').attributes('aria-label')).toBe('sk-datatable.edit_cell Name');
            expect(pencil('name').element.closest('td')!.textContent).toContain('Pen');
            expect(pencil('status').element.closest('td')!.querySelector('tag-stub')?.getAttribute('value')).toBe('status-1');
        });

        it('is missing where when(row) refuses and on a row without an id', async () => {
            rows = [{ id: 1, name: 'Pen' }, { id: 2, name: 'Ink' }, { id: null, name: 'Cap' }, { name: 'Nib' }];
            await mountTable({ name: { when: (row) => row.id !== 2 } });

            const ids = wrapper.findAll('.sk-dt__edit[data-column="name"]').map((b) => b.attributes('data-row-id'));
            expect(ids).toEqual(['1']);
        });

        it('leaves a table without editable columns as it was', async () => {
            wrapper = shallowMount(SkDatatable, {
                props: { config: DB.table().route('/api/x').addColumns(DB.column().key('name').label('Name')).build() },
                global: {
                    mocks: { $t: (k: string) => k },
                    stubs: { SkCard: { render() { return h('div', (this as { $slots: { content?: () => unknown } }).$slots.content?.()); } } },
                },
            });
            await flushPromises();

            expect(wrapper.find('.sk-dt__edit').exists()).toBe(false);
            expect(wrapper.find('table').attributes('tabindex')).toBeUndefined();
        });
    });

    describe('editor', () => {
        it('takes the focus and carries the column label', async () => {
            await mountTable();
            await open('name');
            expect(focused()).toBe(input().element);
            expect(input().attributes('aria-label')).toBe('Name');

            await key(input(), 'Escape');
            await open('price');
            expect(focused()).toBe(input().element);
            expect(input().attributes('aria-label')).toBe('Price');

            await key(input(), 'Escape');
            await open('status');
            expect(focused()).toBe(combobox().element);
            expect(combobox().attributes('aria-label')).toBe('Status');
        });

        it('saves with Enter and with the save button', async () => {
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            await flushPromises();
            expect(patches).toEqual([{ url: '/products/1', body: { name: 'Pencil' } }]);

            await type('Marker');
            await button('sk-button.save').trigger('click');
            await flushPromises();
            expect(patches[1]).toEqual({ url: '/products/1', body: { name: 'Marker' } });
        });

        it('cancels with Escape and with the cancel button, keeps Escape from a surrounding dialog', async () => {
            await mountTable();
            const outside = vi.fn();
            document.addEventListener('keydown', outside);

            await type('Pencil');
            await key(input(), 'Escape');
            await flushPromises();
            expect(editor().exists()).toBe(false);
            expect(focused()).toBe(pencil('name').element);
            expect(outside).not.toHaveBeenCalled();
            document.removeEventListener('keydown', outside);

            await type('Pencil');
            // Enter on the cancel button must not save.
            await key(button('sk-button.cancel'), 'Enter');
            await button('sk-button.cancel').trigger('click');
            await flushPromises();
            expect(editor().exists()).toBe(false);
            expect(patches).toEqual([]);
        });

        it('neither saves nor closes on blur, nor on the Enter that ends an IME composition', async () => {
            await mountTable();
            await type('Pencil');
            await input().trigger('blur');
            await input().trigger('keydown', { key: 'Enter', code: 'Enter', isComposing: true });
            await flushPromises();

            expect(editor().exists()).toBe(true);
            expect(patches).toEqual([]);
        });

        it('closes an unchanged value without a request', async () => {
            await mountTable();
            for (const column of ['name', 'price']) {
                await open(column);
                await input().trigger('blur');
                await key(input(), 'Enter');
                await flushPromises();
                expect(editor().exists()).toBe(false);
            }
            await open('status');
            await key(combobox(), 'Enter');

            expect(editor().exists()).toBe(false);
            expect(patches).toEqual([]);
        });

        it('sends an emptied input as null', async () => {
            await mountTable();
            await type('');
            await key(input(), 'Enter');
            await flushPromises();

            expect(patches[0].body).toEqual({ name: null });
        });

        it('reads a numeric string as a number and does not save its rounded display', async () => {
            rows = [{ id: 1, price: '12.50' }, { id: 2, price: '1.23456' }];
            await mountTable();
            await open('price');
            expect(input().element.value).toBe('12.5');
            await key(input(), 'Escape');

            // InputNumber shows 1.235 and re-reads that text on blur.
            await open('price', 2);
            expect(input().element.value).toBe('1.235');
            await input().trigger('blur');
            await key(input(), 'Enter');
            await flushPromises();
            expect(patches).toEqual([]);
        });

        it('saves a number typed right before Enter, and an emptied one as null', async () => {
            await mountTable({ price: { props: { max: 100 } } });
            await open('price', 2);
            const field = input().element;
            field.setSelectionRange(1, 1);
            await input().trigger('keypress', { key: '7', code: 'Digit7' });
            expect(field.value).toBe('37');
            await key(input(), 'Enter');
            await flushPromises();
            expect(patches[0]).toEqual({ url: '/products/2', body: { price: 37 } });

            await open('price', 2);
            input().element.setSelectionRange(0, 1);
            await key(input(), 'Backspace');
            await key(input(), 'Enter');
            await flushPromises();
            expect(patches[1].body).toEqual({ price: null });
        });

        it('leaves Enter and Escape to an open Select list, and takes them once it is closed', async () => {
            vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
            try {
                await mountTable();
                expect(definitions.load).toHaveBeenCalledWith(['orderStatus']);
                await open('status');
                // The row holds "1", the option 1: the present value is still recognised.
                expect(combobox().text()).toBe('Open');

                await key(combobox(), 'ArrowDown');
                expect(combobox().attributes('aria-expanded')).toBe('true');
                await key(combobox(), 'Escape');
                await vi.advanceTimersByTimeAsync(1);
                expect(combobox().attributes('aria-expanded')).toBe('false');
                expect(editor().exists()).toBe(true);

                await key(combobox(), 'ArrowDown');
                await vi.advanceTimersByTimeAsync(1);
                await key(combobox(), 'ArrowDown');
                await key(combobox(), 'Enter');
                await vi.advanceTimersByTimeAsync(1);
                expect(combobox().text()).toBe('Closed');
                expect(patches).toEqual([]);

                await key(combobox(), 'Enter');
                await vi.advanceTimersByTimeAsync(1);
                expect(patches).toEqual([{ url: '/products/1', body: { status: 2 } }]);
            } finally {
                vi.useRealTimers();
            }
        });

        it('opens one at a time: closes an unchanged one, returns to a changed one', async () => {
            await mountTable();
            // Backwards in DOM order too: the new editor mounts before the old one goes.
            await open('name', 2);
            await open('name', 1);
            expect(wrapper.findAll('.sk-dt-editor')).toHaveLength(1);
            expect(pencil('name', 2).exists()).toBe(true);

            await input().setValue('Pencil');
            pencil('name', 2).element.focus();
            await pencil('name', 2).trigger('click');
            expect(wrapper.findAll('.sk-dt-editor')).toHaveLength(1);
            expect(input().element.value).toBe('Pencil');
            expect(focused()).toBe(input().element);
        });
    });

    describe('saving', () => {
        it('disables the controls and ignores a second save', async () => {
            const answer = holdPatch();
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            await key(input(), 'Enter');
            await button('sk-button.save').trigger('click');

            expect(patches).toHaveLength(1);
            expect(input().element.disabled).toBe(true);
            expect(button('sk-button.save').element.disabled).toBe(true);
            expect(button('sk-button.cancel').element.disabled).toBe(true);
            await answer();
        });

        it('reads the rows again without the loading row, keeps the selection, returns to the button', async () => {
            const selection = {
                clearSelection: vi.fn(),
                isRowSelected: () => false,
                isPageFullySelected: () => false,
                isPagePartiallySelected: () => false,
                hasSelection: { value: true },
                isAllFilteredMode: { value: false },
            };
            await mountTable({ selection });
            await type('Pencil');
            rows[0].name = 'Pencil';

            const seen: boolean[] = [];
            const observer = new MutationObserver(() => seen.push(wrapper.find('.sk-dt__loading').exists()));
            observer.observe(wrapper.element, { childList: true, subtree: true });
            await key(input(), 'Enter');
            await flushPromises();
            observer.disconnect();

            expect(tableRequests).toHaveLength(2);
            expect(seen.length).toBeGreaterThan(0);
            expect(seen).not.toContain(true);
            expect(selection.clearSelection).not.toHaveBeenCalled();
            expect(pencil('name').element.closest('td')!.textContent).toContain('Pencil');
            expect(focused()).toBe(pencil('name').element);
        });

        it('takes a 204 as saved', async () => {
            answerPatch = async () => ({ ok: true, status: 204, redirected: false });
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            await flushPromises();

            expect(editor().exists()).toBe(false);
            expect(toastAdd).not.toHaveBeenCalled();
        });

        it.each([
            ['the first error of the key', { errors: { name: ['Too short', 'Second'] }, message: 'Invalid' }, 'Too short'],
            ['the message when the key has none', { errors: { other: ['x'] }, message: 'Invalid' }, 'Invalid'],
        ])('shows %s of a 422 under the editor', async (_title, body, expected) => {
            answerPatch = async () => json(422, { success: false, status: 422, ...body });
            await mountTable();
            await type('P');
            await key(input(), 'Enter');
            await flushPromises();

            const error = editor().find('[role="alert"]');
            expect(error.text()).toBe(expected);
            expect(input().attributes('aria-describedby')).toBe(error.attributes('id'));
            expect(input().element.value).toBe('P');
            expect(focused()).toBe(input().element);
            expect(toastAdd).not.toHaveBeenCalled();
            expect(tableRequests).toHaveLength(1);
        });

        it.each(['price', 'status'])('links the error to the focusable element of the %s control', async (column) => {
            answerPatch = async () => json(422, { success: false, status: 422, errors: { [column]: ['No'] }, message: '' });
            await mountTable();
            await open(column, 2);
            // The editor's own event: how a value is entered is covered above.
            wrapper.findComponent({ name: 'SkDatatableCellEditor' }).vm.$emit('save', 9);
            await flushPromises();

            const control = column === 'price' ? input() : combobox();
            expect(control.attributes('aria-describedby')).toBe(editor().find('[role="alert"]').attributes('id'));
        });

        it.each([
            ['a server error', () => json(500, { success: false, status: 500, message: 'Boom' })],
            ['a followed redirect to a page', () => json(200, null, { redirected: true, json: async () => JSON.parse('<') })],
            ['a followed redirect to a JSON envelope', () => ({ ...saved(), redirected: true })],
            ['a network failure', () => Promise.reject(new TypeError('Failed to fetch'))],
        ])('shows a toast for %s and keeps the typed value', async (_title, answer) => {
            answerPatch = async () => answer();
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            await flushPromises();

            expect(toastAdd).toHaveBeenCalledTimes(1);
            expect(toastAdd.mock.calls[0][0]).toMatchObject({ severity: 'error', group: 'bc' });
            expect(input().element.value).toBe('Pencil');
            expect(input().element.disabled).toBe(false);
            expect(tableRequests).toHaveLength(1);
        });

        it('focuses the table when the edited row no longer matches the filter', async () => {
            await mountTable();
            await type('Pencil');
            rows = [rows[1]];
            await key(input(), 'Enter');
            await flushPromises();

            expect(editor().exists()).toBe(false);
            expect(pencil('name', 1).exists()).toBe(false);
            expect(focused()).toBe(wrapper.find('table').element);
        });

        it('keeps following the row by its id when the refetch moves it', async () => {
            await mountTable();
            await type('Zinc');
            rows = [rows[1], { ...rows[0], name: 'Zinc' }];
            await key(input(), 'Enter');
            await flushPromises();

            expect(focused()).toBe(pencil('name', 1).element);
            expect(wrapper.findAll('tbody tr')[1].element.contains(focused())).toBe(true);
        });

        it('steps back to the last page when the current one is empty', async () => {
            window.history.replaceState({}, '', '/admin/products?page=3');
            await mountTable();
            await type('Pencil');
            pageRows = (page) => (page === 3 ? [] : [{ id: 9, name: 'Last' }]);
            lastPage = 2;
            await key(input(), 'Enter');
            await flushPromises();

            expect(tableRequests.map((u) => new URL(u, 'http://x').searchParams.get('page'))).toEqual(['3', '3', '2']);
            expect(wrapper.find('tbody').text()).toContain('Last');
            expect(window.location.search).toContain('page=2');
        });

        it('does not take the focus back from a field the user moved to', async () => {
            const answer = holdPatch();
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            const search = wrapper.find<HTMLInputElement>('.sk-dt-search input').element;
            search.focus();
            await answer();

            expect(editor().exists()).toBe(false);
            expect(focused()).toBe(search);
        });
    });

    describe('changing the rows', () => {
        type Vm = { goToPage: (page: number) => void; activeFilters: Record<string, unknown>; initializing: boolean };
        const changes: [string, () => unknown][] = [
            ['page', () => (wrapper.vm as unknown as Vm).goToPage(2)],
            ['sort', () => wrapper.findAll('th')[1].trigger('click')],
            ['search', () => wrapper.find('.sk-dt-search input').setValue('ink')],
            ['filter', () => ((wrapper.vm as unknown as Vm).activeFilters.kind = 'a')],
        ];

        it.each(changes)('a %s change closes the editor', async (_title, change) => {
            await mountTable();
            await type('Pencil');
            await change();
            await flushPromises();

            expect(editor().exists()).toBe(false);
        });

        it.each(changes)('a save answering after a %s change neither reopens nor refocuses', async (_title, change) => {
            const answer = holdPatch();
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            await change();
            await flushPromises();
            const before = tableRequests.length;
            (focused() as HTMLElement).blur();

            await answer();

            expect(editor().exists()).toBe(false);
            expect(focused()).toBe(document.body);
            // That change may have been answered from before the save.
            expect(tableRequests.length).toBeGreaterThan(before);
        });

        it('a late save leaves a cell opened meanwhile alone and reads the rows once it closes', async () => {
            const answer = holdPatch();
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            (wrapper.vm as unknown as Vm).goToPage(2);
            await flushPromises();
            await open('name', 2);
            await input().setValue('Typed');
            await answer();

            expect(input().element.value).toBe('Typed');
            expect(tableRequests).toHaveLength(2);

            await key(input(), 'Escape');
            await flushPromises();
            expect(tableRequests).toHaveLength(3);
            expect(focused()).toBe(pencil('name', 2).element);
        });

        it.each([
            ['closed', () => key(input(), 'Escape')],
            ['hidden with its column', () => (wrapper.vm as unknown as { hiddenColumns: Set<string> }).hiddenColumns.add('name')],
        ])('rows that arrive after another cell was opened wait until it is %s', async (_title, end) => {
            const answer = holdPatch();
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            (wrapper.vm as unknown as Vm).goToPage(2);
            await flushPromises();
            let release!: () => void;
            tableHold = new Promise((resolve) => (release = resolve));
            rows = [...rows].reverse(); // the row that is about to be edited moves
            await answer();
            expect(tableRequests).toHaveLength(3);

            await open('name', 2);
            await input().setValue('Typed');
            release();
            await flushPromises();
            expect(input().element.value).toBe('Typed');

            await end();
            await flushPromises();
            expect(tableRequests).toHaveLength(4);
            expect(wrapper.findAll('.sk-dt__edit[data-column="price"]').map((el) => el.attributes('data-row-id'))).toEqual(['2', '1']);
        });

        it('a late failure still shows, as a toast', async () => {
            const answer = holdPatch();
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            (wrapper.vm as unknown as Vm).goToPage(2);
            await flushPromises();
            await answer(json(422, { success: false, status: 422, message: 'Invalid', errors: { name: ['No'] } }));

            expect(editor().exists()).toBe(false);
            expect(toastAdd).toHaveBeenCalledTimes(1);
        });

        it('a save answering after the table is gone does nothing', async () => {
            const answer = holdPatch();
            await mountTable();
            await type('Pencil');
            await key(input(), 'Enter');
            wrapper.unmount();
            await answer();

            expect(tableRequests).toHaveLength(1);
        });
    });
});
