// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, nextTick } from 'vue';
import PrimeVue from 'primevue/config';
import Select from 'primevue/select';

const apiGet = vi.fn();
const apiPost = vi.fn();
const toastAdd = vi.fn();

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements?: Record<string, string>) =>
        replacements ? `${key} ${Object.values(replacements).join(' ')}` : key,
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => `/panel${path}` }));
vi.mock('@/composables/useApi', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/composables/useApi')>()),
    useApi: () => ({ get: apiGet, post: apiPost }),
}));

const { ApiError } = await import('@/composables/useApi');
const { default: SkImportDialog } = await import('../SkImportDialog.vue');

const COLUMNS = [
    { key: 'email', label: 'E-mail', required: true },
    { key: 'role', label: 'Role', required: false },
];

function preview(overrides: Record<string, unknown> = {}) {
    return {
        headers: ['Mail', 'Group'],
        mapping: { email: 0 },
        missing: [],
        rows: 2,
        sample: [{ email: 'a@example.test' }, { email: null }],
        errors: {},
        error_count: 0,
        ...overrides,
    };
}

function apiError(status: number, errors?: Record<string, string[]>, message = `failed ${status}`) {
    return new ApiError(status, { success: false, status, message, data: null, errors });
}

const DialogStub = defineComponent({
    name: 'DialogStub',
    props: { visible: Boolean, closable: Boolean },
    emits: ['update:visible'],
    setup: (props, { slots }) => () => (props.visible ? h('div', [slots.default?.(), slots.footer?.()]) : null),
});

async function mountDialog() {
    const wrapper = mount(SkImportDialog, {
        props: {
            importKey: 'users',
            visible: true,
            'onUpdate:visible': (visible: boolean) => wrapper.setProps({ visible }),
        },
        global: { plugins: [PrimeVue], stubs: { Dialog: DialogStub } },
    });
    await flushPromises();
    return wrapper;
}

type Wrapper = Awaited<ReturnType<typeof mountDialog>>;

const csv = (name = 'users.csv') => new File(['Mail,Group'], name, { type: 'text/csv' });

async function choose(wrapper: Wrapper, file = csv()) {
    const input = wrapper.find('input[type="file"]');
    Object.defineProperty(input.element, 'files', { configurable: true, value: [file] });
    await input.trigger('change');
    await flushPromises();
}

async function map(wrapper: Wrapper, column: number, header: number | null) {
    wrapper.findAllComponents(Select)[column].vm.$emit('update:modelValue', header);
    await flushPromises();
}

const importButton = (wrapper: Wrapper) =>
    wrapper.findAll('button').find((button) => button.text() === 'sk-datatable.import_start')!;
const importDisabled = (wrapper: Wrapper) => importButton(wrapper).attributes('disabled') !== undefined;
const alerts = (wrapper: Wrapper) => wrapper.findAll('[role="alert"]').map((alert) => alert.text());
const sent = (call: number) => Object.fromEntries(apiPost.mock.calls[call][1] as FormData);

function deferred() {
    let resolve!: (value: unknown) => void;
    let reject!: (error: unknown) => void;
    const promise = new Promise((res, rej) => ((resolve = res), (reject = rej)));
    return { promise, resolve, reject };
}

describe('SkImportDialog', () => {
    beforeEach(() => {
        apiGet.mockReset().mockResolvedValue({ columns: COLUMNS, max_rows: 1000 });
        apiPost.mockReset().mockResolvedValue(preview());
        toastAdd.mockReset();
        // PrimeVue's Select listens to it on mount; jsdom has none.
        vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
    });

    it('loads the columns when it is mounted open and links the template with the base path', async () => {
        const wrapper = await mountDialog();

        expect(apiGet).toHaveBeenCalledExactlyOnceWith('/datatable-imports/users');
        expect(wrapper.find('a').attributes('href')).toBe('/panel/datatable-imports/users/template');
        const input = wrapper.find('input[type="file"]');
        expect(wrapper.find(`label[for="${input.attributes('id')}"]`).exists()).toBe(true);
        expect(importDisabled(wrapper)).toBe(true);
    });

    it('previews a chosen file without a mapping, so the server matches the headers', async () => {
        const wrapper = await mountDialog();
        const file = csv();
        await choose(wrapper, file);

        expect(apiPost.mock.calls[0][0]).toBe('/datatable-imports/users/preview');
        expect(Object.keys(sent(0))).toEqual(['file']);
        expect((sent(0).file as File).name).toBe('users.csv');

        const selects = wrapper.findAllComponents(Select);
        expect(selects.map((select) => select.props('modelValue'))).toEqual([0, null]);
        expect(selects[0].props('options')).toEqual([
            { label: 'sk-datatable.import_not_mapped', value: null },
            { label: 'Mail', value: 0 },
            { label: 'Group', value: 1 },
        ]);
        expect(wrapper.text()).toContain('sk-datatable.import_row_count 2');
        expect(wrapper.text()).toContain('a@example.test');
        expect(importDisabled(wrapper)).toBe(false);
    });

    it('takes a dropped file', async () => {
        const wrapper = await mountDialog();
        await wrapper.find('label').trigger('drop', { dataTransfer: { files: [csv('dropped.csv')] } });
        await flushPromises();

        expect((sent(0).file as File).name).toBe('dropped.csv');
    });

    it('sends every column on a mapping change, unmapped ones as an empty string', async () => {
        const wrapper = await mountDialog();
        await choose(wrapper);
        await map(wrapper, 1, 1);

        expect(sent(1)).toMatchObject({ 'mapping[email]': '0', 'mapping[role]': '1' });

        apiPost.mockResolvedValue(preview({ mapping: {}, missing: ['E-mail'] }));
        await map(wrapper, 0, null);

        expect(sent(2)).toMatchObject({ 'mapping[email]': '', 'mapping[role]': '' });
        expect(importDisabled(wrapper)).toBe(true);
        expect(alerts(wrapper)).toEqual(['sk-datatable.import_missing_columns E-mail']);
    });

    it('moves a header that another column already uses', async () => {
        const wrapper = await mountDialog();
        await choose(wrapper);
        await map(wrapper, 1, 0);

        expect(sent(1)).toMatchObject({ 'mapping[email]': '', 'mapping[role]': '0' });
    });

    it('ignores a preview that arrives after a newer one', async () => {
        const wrapper = await mountDialog();
        await choose(wrapper);

        const slow = deferred();
        const fast = deferred();
        apiPost.mockReturnValueOnce(slow.promise).mockReturnValueOnce(fast.promise);
        await map(wrapper, 1, 1);
        await map(wrapper, 1, null);
        expect(importDisabled(wrapper)).toBe(true);

        fast.resolve(preview({ rows: 7 }));
        await flushPromises();
        slow.resolve(preview({ rows: 99, missing: ['E-mail'] }));
        await flushPromises();

        expect(wrapper.text()).toContain('sk-datatable.import_row_count 7');
        expect(importDisabled(wrapper)).toBe(false);
    });

    it.each([
        ['a required column is missing', { missing: ['E-mail'] }],
        ['rows have errors', { errors: { 'rows.2.email': ['Invalid.'] }, error_count: 1 }],
        ['the file has no rows', { rows: 0, sample: [] }],
    ])('keeps the import button disabled when %s', async (_label, overrides) => {
        apiPost.mockResolvedValue(preview(overrides));
        const wrapper = await mountDialog();
        await choose(wrapper);

        expect(importDisabled(wrapper)).toBe(true);
    });

    it('lists the row errors and says when the list is cut', async () => {
        apiPost.mockResolvedValue(
            preview({ errors: { 'rows.3.email': ['Invalid.', 'Too long.'] }, error_count: 250 }),
        );
        const wrapper = await mountDialog();
        await choose(wrapper);

        expect(alerts(wrapper)).toEqual(['sk-datatable.import_error_count 250']);
        expect(wrapper.find('tbody tr').findAll('th, td').map((cell) => cell.text())).toEqual([
            'sk-datatable.import_row 3',
            'E-mail',
            'Invalid. Too long.',
        ]);
        expect(wrapper.text()).toContain('sk-datatable.import_errors_truncated 1');
    });

    it('imports with the file and mapping, reports the count and closes', async () => {
        const wrapper = await mountDialog();
        await choose(wrapper);

        const request = deferred();
        apiPost.mockReturnValueOnce(request.promise);
        await importButton(wrapper).trigger('click');
        expect(apiPost.mock.calls[1][0]).toBe('/datatable-imports/users');
        expect(sent(1)).toMatchObject({ 'mapping[email]': '0', 'mapping[role]': '' });
        expect(sent(1).file).toBeInstanceOf(File);

        // Running: no second import, and no closing that would hide the outcome.
        expect(importDisabled(wrapper)).toBe(true);
        wrapper.findComponent(DialogStub).vm.$emit('update:visible', false);
        await nextTick();
        expect(wrapper.props('visible')).toBe(true);

        request.resolve({ imported: 2 });
        await flushPromises();
        expect(toastAdd).toHaveBeenCalledOnce();
        expect(toastAdd.mock.calls[0][0]).toMatchObject({ severity: 'success', detail: 'sk-datatable.import_success 2' });
        expect(wrapper.emitted('imported')).toEqual([[2]]);
        expect(wrapper.props('visible')).toBe(false);
    });

    it('shows the row errors of a refused import in the same list', async () => {
        const wrapper = await mountDialog();
        await choose(wrapper);
        apiPost.mockRejectedValueOnce(apiError(422, { 'rows.2.email': ['Taken.'], 'rows.3': ['Exists.'] }));
        await importButton(wrapper).trigger('click');
        await flushPromises();

        expect(alerts(wrapper)).toEqual(['sk-datatable.import_error_count 2']);
        expect(wrapper.text()).toContain('Taken.');
        expect(wrapper.text()).toContain('sk-datatable.import_row 3');
        expect(wrapper.text()).toContain('Exists.');
        expect(importDisabled(wrapper)).toBe(true);
        expect(wrapper.emitted('imported')).toBeUndefined();
        expect(wrapper.props('visible')).toBe(true);
    });

    it('keeps the import possible after a server failure', async () => {
        const wrapper = await mountDialog();
        await choose(wrapper);
        apiPost.mockRejectedValueOnce(apiError(500, undefined, 'Server error'));
        await importButton(wrapper).trigger('click');
        await flushPromises();

        expect(alerts(wrapper)).toEqual(['Server error']);
        expect(importDisabled(wrapper)).toBe(false);
    });

    it('shows a file error of the preview', async () => {
        apiPost.mockRejectedValue(apiError(422, { file: ['Not a CSV.'] }, 'The given data was invalid.'));
        const wrapper = await mountDialog();
        await choose(wrapper);

        expect(alerts(wrapper)).toEqual(['Not a CSV.']);
        expect(importDisabled(wrapper)).toBe(true);
    });

    it('drops the old verdict when a mapping preview fails, and can retry it', async () => {
        const wrapper = await mountDialog();
        await choose(wrapper);
        apiPost.mockRejectedValueOnce(new TypeError('Failed to fetch'));
        await map(wrapper, 1, 1);

        expect(alerts(wrapper)[0]).toContain('sk-message.network_error');
        expect(importDisabled(wrapper)).toBe(true);

        await wrapper.find('[role="alert"] button').trigger('click');
        await flushPromises();
        expect(sent(2)).toMatchObject({ 'mapping[email]': '0', 'mapping[role]': '1' });
        expect(alerts(wrapper)).toEqual([]);
        expect(importDisabled(wrapper)).toBe(false);
    });

    it('loads the columns again with the file when they failed on opening', async () => {
        apiGet.mockRejectedValueOnce(apiError(500, undefined, 'Server error'));
        const wrapper = await mountDialog();
        expect(alerts(wrapper)[0]).toContain('Server error');

        await choose(wrapper);
        expect(apiGet).toHaveBeenCalledTimes(2);
        expect(alerts(wrapper)).toEqual([]);
        expect(importDisabled(wrapper)).toBe(false);
    });

    it('starts over with another file', async () => {
        apiPost.mockResolvedValueOnce(preview({ errors: { 'rows.2.email': ['Invalid.'] }, error_count: 1 }));
        const wrapper = await mountDialog();
        await choose(wrapper);
        await map(wrapper, 1, 1);

        const next = deferred();
        apiPost.mockReturnValueOnce(next.promise);
        await choose(wrapper, csv('fixed.csv'));

        expect(wrapper.text()).toContain('fixed.csv');
        expect(wrapper.findAllComponents(Select)).toHaveLength(0);
        expect(Object.keys(sent(2))).toEqual(['file']);
    });

    it('is empty after closing and reopening, even when an old preview arrives late', async () => {
        const wrapper = await mountDialog();
        const late = deferred();
        apiPost.mockReturnValueOnce(late.promise);
        await choose(wrapper);

        await wrapper.setProps({ visible: false });
        await wrapper.setProps({ visible: true });
        late.resolve(preview());
        await flushPromises();

        expect(wrapper.text()).not.toContain('users.csv');
        expect(wrapper.findAllComponents(Select)).toHaveLength(0);
        expect(importDisabled(wrapper)).toBe(true);
        expect(apiGet).toHaveBeenCalledTimes(2);
    });

    it('starts over when it is pointed at another table while open', async () => {
        const wrapper = await mountDialog();
        await choose(wrapper);
        expect(importDisabled(wrapper)).toBe(false);

        await wrapper.setProps({ importKey: 'products' });
        await flushPromises();

        expect(apiGet).toHaveBeenLastCalledWith('/datatable-imports/products');
        expect(wrapper.findAllComponents(Select)).toHaveLength(0);
        expect(importDisabled(wrapper)).toBe(true);
    });

    it('cannot import while no column is mapped', async () => {
        apiPost.mockResolvedValue(preview({ mapping: {}, sample: [{}, {}] }));
        const wrapper = await mountDialog();
        await choose(wrapper);

        expect(importDisabled(wrapper)).toBe(true);
    });
});
