import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { FB } from '../core';
import type { FormBuilderConfig } from '../core';

/**
 * Multi-step forms (`FB.wizard()`) rendered by SkForm: step order, the server-side
 * step check, what Enter does, and the single save at the end.
 *
 * Real `useForm` and real PrimeVue Stepper; only the Inertia transport, `fetch` and
 * the inputs themselves are replaced.
 */

const apiGet = vi.fn();
const toastAdd = vi.fn();
const fetchMock = vi.fn();
const can = vi.fn(() => true);
/** One call per save: method, url, payload after `transform()`. */
const visits = vi.fn();
/** Errors the next save answers with; `null` saves. */
let saveErrors: Record<string, string> | null = null;

const { basePath } = vi.hoisted(() => ({ basePath: { value: '' } }));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => `${basePath.value}${path}` }));
vi.mock('@/composables/useApi', () => ({
    useApi: () => ({ get: apiGet, post: vi.fn(), put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useCan', () => ({ useCan: () => ({ can }) }));
vi.mock('@/composables/useCsrf', () => ({ getXsrfToken: () => 'xsrf' }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

vi.mock('@inertiajs/core', async (importOriginal) => {
    const actual = await importOriginal<Record<string, unknown>>();

    interface VisitOptions {
        onStart?: (visit: unknown) => unknown;
        onSuccess?: (page: unknown) => unknown;
        onError?: (errors: Record<string, string>) => unknown;
        onFinish?: (visit: unknown) => unknown;
    }

    const visit = (method: string) => async (url: string, data: unknown, options: VisitOptions) => {
        visits(method, url, data);
        options.onStart?.({});
        await Promise.resolve();
        if (saveErrors) await options.onError?.(saveErrors);
        else await options.onSuccess?.({ props: {} });
        options.onFinish?.({});
    };

    return {
        ...actual,
        router: {
            ...(actual.router as Record<string, unknown>),
            post: visit('post'),
            put: visit('put'),
            patch: visit('patch'),
            on: () => () => {},
        },
    };
});

const { default: SkForm } = await import('../SkForm.vue');

const mounted: Array<{ unmount: () => void }> = [];

function mountForm(config: FormBuilderConfig, slots: Record<string, unknown> = {}) {
    const wrapper = mount(SkForm, {
        props: { config },
        slots,
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key }, stubs: { SkFormInput: true } },
    });
    mounted.push(wrapper);
    return wrapper;
}

type Wrapper = ReturnType<typeof mountForm>;

function button(wrapper: Wrapper, label: string) {
    return wrapper.findAll('.sk-fb__actions button').find((b) => b.text() === label);
}

function tabs(wrapper: Wrapper) {
    return wrapper.findAll('[role="tab"]');
}

function panel(wrapper: Wrapper, key: string) {
    return wrapper.find(`[data-sk-step="${key}"]`);
}

function isShown(wrapper: Wrapper, key: string): boolean {
    return (panel(wrapper, key).element as HTMLElement).style.display !== 'none';
}

/** Presses the real button, so the native submit event is part of the test. */
async function press(wrapper: Wrapper, label: string): Promise<void> {
    (button(wrapper, label)!.element as HTMLButtonElement).click();
    await flushPromises();
}

const passed = () => new Response(null, { status: 204, headers: { Precognition: 'true' } });
const failed = (errors: Record<string, string[]>) =>
    new Response(JSON.stringify({ success: false, errors }), { status: 422, headers: { Precognition: 'true' } });

function deferredFetch() {
    let resolve!: (response: Response) => void;
    fetchMock.mockImplementationOnce(() => new Promise<Response>((r) => (resolve = r)));
    return (response: Response) => resolve(response);
}

function sentHeaders(call = 0): Record<string, string> {
    return fetchMock.mock.calls[call][1].headers;
}

function sentBody(call = 0): Record<string, unknown> {
    return JSON.parse(fetchMock.mock.calls[call][1].body);
}

/** general: name, email · details: note (only for a company), items · files: gallery, birthday */
function wizard() {
    return FB.wizard()
        .submit({ url: '/items', method: 'post' })
        .addSteps(
            FB.step('steps.general')
                .key('general')
                .addFields(FB.inputText().key('name'), FB.inputText().key('email')),
            FB.step('steps.details')
                .key('details')
                .subtitle('steps.details_help')
                .addFields(FB.section('Rows').addFields(FB.repeater().key('items').addFields(FB.inputNumber().key('price')))),
            FB.step('steps.files')
                .key('files')
                .addFields(FB.fileUpload().key('gallery').multiple(), FB.datePicker().key('birthday')),
        );
}

beforeEach(() => {
    apiGet.mockReset();
    toastAdd.mockClear();
    visits.mockClear();
    can.mockReset().mockReturnValue(true);
    saveErrors = null;
    fetchMock.mockReset().mockImplementation(async () => passed());
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    for (const wrapper of mounted.splice(0)) wrapper.unmount();
    vi.unstubAllGlobals();
});

describe('SkForm wizard — rendering', () => {
    it('mounts every step and shows only the active one', async () => {
        const wrapper = mountForm(wizard().build());

        expect(tabs(wrapper).map((t) => t.text())).toEqual(['1steps.general', '2steps.details', '3steps.files']);
        expect(isShown(wrapper, 'general')).toBe(true);
        expect(isShown(wrapper, 'details')).toBe(false);
        expect(panel(wrapper, 'files').findAll('sk-form-input-stub')).toHaveLength(2);

        const filesInput = panel(wrapper, 'files').find('sk-form-input-stub').element;
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'sk-button.next');

        expect(isShown(wrapper, 'files')).toBe(true);
        expect(isShown(wrapper, 'general')).toBe(false);
        expect(panel(wrapper, 'files').find('sk-form-input-stub').element).toBe(filesInput);
    });

    it('announces the list and the panels with the right roles, and focuses the new panel', async () => {
        const wrapper = mountForm(wizard().build());

        expect(wrapper.find('.p-stepper').attributes('role')).toBe('presentation');
        expect(wrapper.find('.p-steplist').attributes('role')).toBe('tablist');
        expect(wrapper.find('.p-steplist [aria-current]').exists()).toBe(false);

        // jsdom focuses hidden elements too, a browser does not: record what was visible at that moment.
        let visibleOnFocus: boolean | undefined;
        panel(wrapper, 'details').element.addEventListener('focus', () => {
            visibleOnFocus = isShown(wrapper, 'details');
        });
        await press(wrapper, 'sk-button.next');

        expect(document.activeElement).toBe(panel(wrapper, 'details').element);
        expect(visibleOnFocus).toBe(true);
        expect(panel(wrapper, 'details').attributes('aria-label')).toBe('steps.details');
        expect(panel(wrapper, 'details').text()).toContain('steps.details_help');
        expect(tabs(wrapper).map((t) => t.attributes('aria-selected'))).toEqual(['false', 'true', 'false']);
    });

    it('leaves a form without steps as it was', async () => {
        const config = FB.form()
            .submit({ url: '/items', method: 'post' })
            .addFields(FB.inputText().key('name'))
            .build();
        const wrapper = mountForm(config);

        expect(wrapper.find('.p-stepper').exists()).toBe(false);
        expect(wrapper.find('form').attributes('novalidate')).toBeUndefined();
        expect(wrapper.find('form > .sk-fb__grid').exists()).toBe(true);
        expect(wrapper.find('.sk-fb__actions').classes()).not.toContain('flex-wrap');
        expect(wrapper.findAll('.sk-fb__actions button').map((b) => b.text())).toEqual(['sk-button.save']);
        expect(wrapper.vm.activeStep).toBe('');
        expect(wrapper.vm.isLastStep).toBe(true);

        wrapper.vm.setValue('name', 'Ada');
        await wrapper.vm.next();
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(visits).toHaveBeenCalledTimes(1);
    });

    it('shows the first step in the loading skeleton', async () => {
        apiGet.mockReturnValue(new Promise(() => {}));
        const config = wizard().dataUrl('/items/1/data').build();
        const wrapper = mountForm(config);
        await flushPromises();

        expect(wrapper.findAll('.sk-fb__skeleton .flex-col')).toHaveLength(2);
    });

    it('passes field slots into every step', () => {
        const wrapper = mountForm(wizard().build(), { 'field-gallery': '<i class="gallery-probe" />' });

        expect(panel(wrapper, 'files').find('.gallery-probe').exists()).toBe(true);
    });
});

describe('SkForm wizard — step check request', () => {
    it('asks the submit route to validate only the visible fields of the step', async () => {
        const wrapper = mountForm(wizard().submit({ url: '/items/1', method: 'patch' }).build());
        wrapper.vm.setValue('name', 'Ada');
        wrapper.vm.setValue('birthday', new Date(2024, 2, 10));
        wrapper.vm.setValue('gallery', [new File(['x'], 'a.png')]);

        await press(wrapper, 'sk-button.next');

        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/items/1');
        expect(init.method).toBe('PATCH');
        expect(sentHeaders()).toMatchObject({
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': 'xsrf',
            Precognition: 'true',
            'Precognition-Validate-Only':
                'name,name.*,name.*.*,name.*.*.*,email,email.*,email.*.*,email.*.*.*',
        });
        // Every step's values, dates as the save sends them, no files.
        expect(sentBody()).toEqual({ name: 'Ada', email: null, items: [], birthday: '2024-03-10' });
    });

    it('checks and saves inside the sub-path the app is deployed under', async () => {
        basePath.value = '/panel';
        const wrapper = mountForm(wizard().submit({ url: '/items/1', method: 'patch' }).build());

        await press(wrapper, 'sk-button.next');
        wrapper.vm.submit();
        await flushPromises();
        basePath.value = '';

        expect(fetchMock.mock.calls[0][0]).toBe('/panel/items/1');
        expect(visits).toHaveBeenCalledWith('patch', '/panel/items/1', expect.anything());
    });

    it('leaves out hidden, invisible and file fields, and opens sections', async () => {
        const wrapper = mountForm(
            FB.wizard()
                .submit({ url: '/items', method: 'post' })
                .addSteps(
                    FB.step().addFields(
                        FB.section('A').addFields(FB.inputText().key('name'), FB.inputText().key('token').hidden()),
                        FB.section('B').visible(() => false).addFields(FB.inputText().key('secret')),
                        FB.inputText().key('company').visible((v) => v.name === 'x'),
                        FB.fileUpload().key('photo'),
                    ),
                    FB.step().addFields(FB.inputText().key('later')),
                )
                .build(),
        );

        await press(wrapper, 'sk-button.next');

        expect(sentHeaders()['Precognition-Validate-Only']).toBe('name,name.*,name.*.*,name.*.*.*');
    });

    it('moves on without a request when the step has nothing to check', async () => {
        const wrapper = mountForm(
            FB.wizard()
                .submit({ url: '/items', method: 'post' })
                .addSteps(
                    FB.step().key('photo').addFields(FB.title('Photo'), FB.fileUpload().key('photo')),
                    FB.step().key('name').addFields(FB.inputText().key('name')),
                )
                .build(),
        );

        await press(wrapper, 'sk-button.next');

        expect(fetchMock).not.toHaveBeenCalled();
        expect(wrapper.vm.activeStep).toBe('name');
    });
});

describe('SkForm wizard — step check answer', () => {
    it('stays and shows the errors of the step, then clears them and moves on', async () => {
        const wrapper = mountForm(wizard().build());
        fetchMock.mockResolvedValueOnce(failed({ name: ['Name is required.', 'Second'] }));

        await press(wrapper, 'sk-button.next');

        expect(wrapper.vm.activeStep).toBe('general');
        expect(panel(wrapper, 'general').find('.sk-fb__error').text()).toBe('Name is required.');
        expect(toastAdd).not.toHaveBeenCalled();

        await press(wrapper, 'sk-button.next');

        expect(wrapper.vm.activeStep).toBe('details');
        expect(wrapper.find('.sk-fb__error').exists()).toBe(false);
    });

    it('replaces an earlier error of the step that no longer applies', async () => {
        const wrapper = mountForm(wizard().build());
        fetchMock.mockResolvedValueOnce(failed({ name: ['Name'] }));
        await press(wrapper, 'sk-button.next');
        fetchMock.mockResolvedValueOnce(failed({ email: ['Email'] }));
        await press(wrapper, 'sk-button.next');

        expect(wrapper.findAll('.sk-fb__error').map((e) => e.text())).toEqual(['Email']);
    });

    it('is not held back by errors of other steps', async () => {
        const wrapper = mountForm(wizard().build());
        // `name_suffix` only looks like `name`.
        fetchMock.mockResolvedValueOnce(failed({ birthday: ['Later'], name_suffix: ['Other'] }));

        await press(wrapper, 'sk-button.next');

        expect(wrapper.vm.activeStep).toBe('details');
        expect(wrapper.find('.sk-fb__error').exists()).toBe(false);
    });

    it.each([['items.0.price'], ['title.en']])('counts `%s` as an error of the step', async (errorKey) => {
        const wrapper = mountForm(
            FB.wizard()
                .submit({ url: '/items', method: 'post' })
                .addSteps(
                    FB.step()
                        .key('first')
                        .addFields(
                            FB.repeater().key('items').addFields(FB.inputNumber().key('price')),
                            FB.inputText().key('title'),
                        ),
                    FB.step().key('second').addFields(FB.inputText().key('later')),
                )
                .build(),
        );
        fetchMock.mockResolvedValueOnce(failed({ [errorKey]: ['Wrong'] }));

        await press(wrapper, 'sk-button.next');
        expect(wrapper.vm.activeStep).toBe('first');

        await press(wrapper, 'sk-button.next');
        expect(wrapper.vm.activeStep).toBe('second');
    });

    it.each<[string, () => Promise<Response>]>([
        ['204 without the header', async () => new Response(null, { status: 204 })],
        ['422 without the header', async () => new Response('{"errors":{"name":["x"]}}', { status: 422 })],
        ['a page', async () => new Response('<html>', { status: 200, headers: { Precognition: 'true' } })],
        ['an expired session', async () => new Response('{}', { status: 419 })],
        ['a 422 without errors', async () => new Response('{}', { status: 422, headers: { Precognition: 'true' } })],
        ['no network', async () => Promise.reject(new TypeError('Failed to fetch'))],
    ])('stays and shows a toast on %s', async (_name, answer) => {
        const wrapper = mountForm(wizard().build());
        fetchMock.mockImplementationOnce(answer);

        await press(wrapper, 'sk-button.next');

        expect(wrapper.vm.activeStep).toBe('general');
        expect(toastAdd).toHaveBeenCalledTimes(1);
        expect(toastAdd.mock.calls[0][0].detail).toBe('sk-common.step_check_error');
        expect(button(wrapper, 'sk-button.next')!.attributes('disabled')).toBeUndefined();
    });

    it('shows the loading state and ignores a second Next while checking', async () => {
        const wrapper = mountForm(wizard().build());
        const answer = deferredFetch();

        await press(wrapper, 'sk-button.next');
        expect(button(wrapper, 'sk-button.next')!.classes()).toContain('p-button-loading');
        void wrapper.vm.next();
        await wrapper.find('form').trigger('submit');
        expect(fetchMock).toHaveBeenCalledTimes(1);

        answer(passed());
        await flushPromises();
        expect(wrapper.vm.activeStep).toBe('details');
    });

    it('ignores an answer that arrives after reset()', async () => {
        const wrapper = mountForm(wizard().build());
        await press(wrapper, 'sk-button.next');
        const answer = deferredFetch();
        await press(wrapper, 'sk-button.next');

        wrapper.vm.reset();
        await flushPromises();
        answer(passed());
        await flushPromises();

        expect(wrapper.vm.activeStep).toBe('general');
        expect(tabs(wrapper)[1].attributes('disabled')).toBeDefined();
        expect(button(wrapper, 'sk-button.next')!.classes()).not.toContain('p-button-loading');
    });

    it('returns to the first step and drops the answer when `dataUrl` changes', async () => {
        apiGet.mockResolvedValue({ name: 'Ada' });
        const edit = (id: number) =>
            wizard()
                .submit({ url: `/items/${id}`, method: 'put' })
                .dataUrl(`/items/${id}/data`)
                .reloadOnDataUrlChange()
                .build();
        const wrapper = mountForm(edit(1));
        await flushPromises();
        await press(wrapper, 'sk-button.next');
        const answer = deferredFetch();
        await press(wrapper, 'sk-button.next');

        await wrapper.setProps({ config: edit(2) });
        await flushPromises();
        answer(failed({ items: ['Late'] }));
        await flushPromises();

        expect(wrapper.vm.activeStep).toBe('general');
        expect(wrapper.find('.sk-fb__error').exists()).toBe(false);
    });

    it.each<[string, () => Response]>([
        ['a pass', passed],
        ['an error', () => failed({ name: ['Old'] })],
    ])('asks again when a value changed during the check: %s for the old value does not count', async (_name, old) => {
        const wrapper = mountForm(wizard().build());
        wrapper.vm.setValue('name', 'Ada');
        const answer = deferredFetch();
        await press(wrapper, 'sk-button.next');

        wrapper.vm.setValue('name', '');
        fetchMock.mockResolvedValueOnce(failed({ name: ['Name is required.'] }));
        answer(old());
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(sentBody(0).name).toBe('Ada');
        expect(sentBody(1).name).toBe('');
        expect(wrapper.vm.activeStep).toBe('general');
        expect(wrapper.findAll('.sk-fb__error').map((e) => e.text())).toEqual(['Name is required.']);
        expect(button(wrapper, 'sk-button.next')!.classes()).not.toContain('p-button-loading');
    });

    it('refuses to follow a redirect', async () => {
        const wrapper = mountForm(wizard().build());
        await press(wrapper, 'sk-button.next');

        expect(fetchMock.mock.calls[0][1].redirect).toBe('error');
    });

    it("keeps a file's error, which the check cannot judge", async () => {
        saveErrors = { 'gallery.0': 'Too large.', title: 'Title is required.' };
        const wrapper = mountForm(
            FB.wizard()
                .submit({ url: '/items/1', method: 'put' })
                .addSteps(
                    FB.step().key('first').addFields(FB.inputText().key('title'), FB.fileUpload().key('gallery').multiple()),
                    FB.step().key('second').addFields(FB.inputText().key('later')),
                )
                .build(),
        );
        wrapper.vm.submit();
        await flushPromises();

        await press(wrapper, 'sk-button.next');

        expect(wrapper.vm.activeStep).toBe('second');
        expect(panel(wrapper, 'first').findAll('.sk-fb__error').map((e) => e.text())).toEqual(['Too large.']);
    });

    it('drops the answer when the user went back meanwhile', async () => {
        const wrapper = mountForm(wizard().build());
        await press(wrapper, 'sk-button.next');
        const answer = deferredFetch();
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'sk-button.previous');
        answer(passed());
        await flushPromises();

        expect(wrapper.vm.activeStep).toBe('general');
    });
});

describe('SkForm wizard — moving between steps', () => {
    it('create: back and visited steps are open, later ones are not', async () => {
        const wrapper = mountForm(wizard().build());
        const locked = () => tabs(wrapper).map((t) => t.attributes('disabled') !== undefined);

        expect(locked()).toEqual([false, true, true]);
        await press(wrapper, 'sk-button.next');
        expect(locked()).toEqual([false, false, true]);

        await tabs(wrapper)[0].trigger('click');
        expect(wrapper.vm.activeStep).toBe('general');
        expect(locked()).toEqual([false, false, true]);

        await tabs(wrapper)[1].trigger('click');
        expect(wrapper.vm.activeStep).toBe('details');
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('create: the save button is only on the last step', async () => {
        const wrapper = mountForm(wizard().build());
        const labels = () => wrapper.findAll('.sk-fb__actions button').map((b) => b.text());

        expect(labels()).toEqual(['sk-button.next']);
        await press(wrapper, 'sk-button.next');
        expect(labels()).toEqual(['sk-button.previous', 'sk-button.next']);
        expect(wrapper.vm.isLastStep).toBe(false);
        await press(wrapper, 'sk-button.next');
        expect(labels()).toEqual(['sk-button.previous', 'sk-button.save']);
        expect(wrapper.vm.isLastStep).toBe(true);
        expect(visits).not.toHaveBeenCalled();
    });

    it('edit: every step is open and can be saved', async () => {
        const wrapper = mountForm(wizard().submit({ url: '/items/1', method: 'put' }).build());

        expect(tabs(wrapper).every((t) => t.attributes('disabled') === undefined)).toBe(true);
        expect(button(wrapper, 'sk-button.update')).toBeDefined();
        expect(button(wrapper, 'sk-button.next')!.attributes('type')).toBe('button');

        await tabs(wrapper)[2].trigger('click');
        expect(wrapper.vm.activeStep).toBe('files');
        expect(fetchMock).not.toHaveBeenCalled();

        await tabs(wrapper)[0].trigger('click');
        await press(wrapper, 'sk-button.next');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.activeStep).toBe('details');
        expect(visits).not.toHaveBeenCalled();
    });

    it('without the permission: free navigation, no request, no save button', async () => {
        can.mockReturnValue(false);
        const wrapper = mountForm(wizard().permission('items.create').build());

        expect(tabs(wrapper).every((t) => t.attributes('disabled') === undefined)).toBe(true);
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'sk-button.next');

        expect(wrapper.vm.activeStep).toBe('files');
        expect(button(wrapper, 'sk-button.save')).toBeUndefined();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('validateSteps(false): Next only moves', async () => {
        const wrapper = mountForm(wizard().validateSteps(false).build());

        await press(wrapper, 'sk-button.next');

        expect(wrapper.vm.activeStep).toBe('details');
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('skips a step without a visible field and numbers the rest', async () => {
        const wrapper = mountForm(
            FB.wizard()
                .submit({ url: '/items', method: 'post' })
                .addSteps(
                    FB.step('a').key('a').addFields(FB.inputText().key('type')),
                    FB.step('b')
                        .key('b')
                        .addFields(
                            FB.inputText().key('token').hidden(),
                            FB.section('S').addFields(FB.inputText().key('vat').visible((v) => v.type === 'company')),
                        ),
                    FB.step('c').key('c').addFields(FB.inputText().key('note')),
                )
                .build(),
        );

        expect(tabs(wrapper).map((t) => t.text())).toEqual(['1a', '2c']);
        await press(wrapper, 'sk-button.next');
        expect(wrapper.vm.activeStep).toBe('c');

        // The active step is kept by key while another one appears before it.
        wrapper.vm.setValue('type', 'company');
        await flushPromises();
        expect(tabs(wrapper).map((t) => t.text())).toEqual(['1a', '2b', '3c']);
        expect(wrapper.vm.activeStep).toBe('c');
        expect(isShown(wrapper, 'c')).toBe(true);
        expect(tabs(wrapper)[2].attributes('aria-selected')).toBe('true');
    });

    it('stays on the first step when an earlier one appears, and leaves a step that disappears', async () => {
        const wrapper = mountForm(
            FB.wizard()
                .submit({ url: '/items', method: 'post' })
                .addSteps(
                    FB.step('a').key('a').addFields(FB.inputText().key('extra').visible((v) => v.type === 'x')),
                    FB.step('b').key('b').addFields(FB.inputText().key('type').visible((v) => v.type !== 'gone')),
                    FB.step('c').key('c').addFields(FB.inputText().key('note')),
                )
                .build(),
        );
        expect(wrapper.vm.activeStep).toBe('b');

        wrapper.vm.setValue('type', 'x');
        await flushPromises();
        expect(wrapper.vm.activeStep).toBe('b');

        wrapper.vm.setValue('type', 'gone');
        await flushPromises();
        expect(wrapper.vm.activeStep).toBe('c');
        expect(isShown(wrapper, 'c')).toBe(true);
    });

    it('opens on the first step the loaded record shows', async () => {
        apiGet.mockResolvedValue({ type: 'company' });
        const wrapper = mountForm(
            FB.wizard()
                .submit({ url: '/items/1', method: 'put' })
                .dataUrl('/items/1/data')
                .addSteps(
                    FB.step().key('company').addFields(FB.inputText().key('vat').visible((v) => v.type === 'company')),
                    FB.step().key('general').addFields(FB.inputText().key('type')),
                )
                .build(),
        );
        await flushPromises();

        expect(wrapper.vm.activeStep).toBe('company');
    });

    it('keeps the step when the config is rebuilt', async () => {
        const build = () =>
            FB.wizard()
                .submit({ url: '/items', method: 'post' })
                .addSteps(
                    FB.step().addFields(FB.inputText().key('name')),
                    FB.step().addFields(FB.inputText().key('note')),
                )
                .build();
        const wrapper = mountForm(build());
        await press(wrapper, 'sk-button.next');
        await wrapper.setProps({ config: build() });

        expect(wrapper.vm.activeStep).toBe('__step_2');
    });

    it('exposes next and previous for a host with its own buttons', async () => {
        const wrapper = mountForm(wizard().hideActions().build());
        expect(wrapper.find('.sk-fb__actions').exists()).toBe(false);

        await wrapper.vm.next();
        expect(wrapper.vm.activeStep).toBe('details');
        wrapper.vm.previous();
        expect(wrapper.vm.activeStep).toBe('general');
        wrapper.vm.previous();
        expect(wrapper.vm.activeStep).toBe('general');
    });
});

describe('SkForm wizard — Enter and save', () => {
    it('Enter runs Next until the save button is on screen', async () => {
        const wrapper = mountForm(wizard().build());
        wrapper.vm.setValue('name', 'Ada');
        await flushPromises();
        // Browsers fire the submit event on Enter only through such a button.
        expect(button(wrapper, 'sk-button.next')!.attributes('type')).toBe('submit');

        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.vm.activeStep).toBe('details');
        expect(visits).not.toHaveBeenCalled();
    });

    it('Enter never saves on the last step when the save button is hidden', async () => {
        const wrapper = mountForm(wizard().validateSteps(false).hideSubmit().build());
        wrapper.vm.setValue('name', 'Ada');
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'sk-button.next');
        expect(wrapper.vm.activeStep).toBe('files');

        await wrapper.find('form').trigger('submit');
        await flushPromises();
        expect(visits).not.toHaveBeenCalled();
    });

    it('lets a host put its own submit button on the last step', async () => {
        const wrapper = mountForm(wizard().validateSteps(false).hideSubmit().build(), {
            actions: '<button type="submit">own</button>',
        });
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'own');

        expect(visits).toHaveBeenCalledTimes(1);
    });

    it('submit() saves the whole form from any step', async () => {
        const wrapper = mountForm(wizard().build());

        wrapper.vm.submit();
        await flushPromises();

        expect(visits).toHaveBeenCalledTimes(1);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('keeps every value, the File included, and saves once at the end', async () => {
        const wrapper = mountForm(wizard().build());
        const file = new File(['x'], 'a.png', { type: 'image/png' });
        wrapper.vm.setValue('name', 'Ada');
        await press(wrapper, 'sk-button.next');
        wrapper.vm.setValue('items', [{ price: 5 }]);
        await press(wrapper, 'sk-button.next');
        wrapper.vm.setValue('gallery', [file]);
        wrapper.vm.setValue('birthday', new Date(2024, 2, 10));
        await flushPromises();

        await press(wrapper, 'sk-button.previous');
        await press(wrapper, 'sk-button.previous');
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'sk-button.save');

        expect(visits).toHaveBeenCalledTimes(1);
        const [method, url, data] = visits.mock.calls[0];
        expect([method, url]).toEqual(['post', '/items']);
        expect(data).toMatchObject({ name: 'Ada', items: [{ price: 5 }], birthday: '2024-03-10' });
        expect(data.gallery[0]).toBeInstanceOf(File);
        expect(data.gallery[0].name).toBe('a.png');
        expect(wrapper.emitted('success')).toHaveLength(1);
    });

    it('opens the first step with an error when the save fails', async () => {
        const wrapper = mountForm(wizard().build());
        wrapper.vm.setValue('name', 'Ada');
        await press(wrapper, 'sk-button.next');
        await press(wrapper, 'sk-button.next');
        saveErrors = { 'gallery.0': 'Too big', 'items.0.price': 'Wrong price' };

        await press(wrapper, 'sk-button.save');

        expect(wrapper.vm.activeStep).toBe('details');
        expect(document.activeElement).toBe(panel(wrapper, 'details').element);
        // The later error is still there when the user gets to it.
        expect(panel(wrapper, 'files').find('.sk-fb__error').text()).toBe('Too big');
    });

    it('stays on the step after a successful save in edit mode', async () => {
        const wrapper = mountForm(wizard().submit({ url: '/items/1', method: 'put' }).build());
        await tabs(wrapper)[1].trigger('click');
        wrapper.vm.setValue('name', 'Ada');
        await flushPromises();
        await press(wrapper, 'sk-button.update');

        expect(visits).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.isDirty).toBe(false);
        expect(wrapper.vm.activeStep).toBe('details');
    });
});
