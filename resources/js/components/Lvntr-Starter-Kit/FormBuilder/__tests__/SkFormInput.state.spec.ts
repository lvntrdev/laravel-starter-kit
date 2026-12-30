import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import PrimeVue from 'primevue/config';
import { FB } from '../core';
import { controlId, describedById } from '../core/ids';
import type { FieldConfig, FormBuilderConfig } from '../core/types';

/**
 * Regression tests for SkFormInput's forced-disabled contract and the
 * wrapper-id / control-id / aria-describedby wiring `core/ids.ts` promises.
 *
 * Mount setup mirrors `FormBuilder.contract.spec.ts` (`mount(SkFormInput, ...)`
 * with the PrimeVue plugin, useConfirm/useDialog mocked so file-preview/media
 * composables never inject services this test host doesn't install).
 */

vi.mock('@/composables/useApi', () => ({
    useApi: () => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({ confirmDelete: vi.fn(), confirm: vi.fn() }),
}));
vi.mock('@/composables/useDialog', () => ({
    useDialog: () => ({ open: vi.fn(), close: vi.fn() }),
}));
vi.mock('primevue/usetoast', () => ({
    useToast: () => ({ add: vi.fn() }),
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

if (!window.matchMedia) {
    // jsdom lacks matchMedia; PrimeVue Select/DatePicker bind a media-query listener on mount.
    window.matchMedia = ((query: string) => ({
        matches: false,
        media: query,
        onchange: null,
        addListener: () => {},
        removeListener: () => {},
        addEventListener: () => {},
        removeEventListener: () => {},
        dispatchEvent: () => false,
    })) as unknown as typeof window.matchMedia;
}

const { default: SkFormInput } = await import('../SkFormInput.vue');
const { default: SkForm } = await import('../SkForm.vue');
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useCan', () => ({
    useCan: () => ({ can: () => true }),
}));

const globalOpts = { global: { mocks: { $t: (key: string) => key }, plugins: [PrimeVue] } };

/** SkCard stub that still renders `content`, mirroring SkForm.contract.spec.ts. */
const SkCardStub = defineComponent({
    name: 'SkCard',
    setup(_props, { slots }) {
        return () => h('div', slots.content?.());
    },
});

describe('SkFormInput — choice controls', () => {
    it('keeps the original option value when selecting a labelled icon', async () => {
        const options = [
            { label: 'List', value: 1, icon: 'pi pi-list' },
            { label: 'Table', value: 2 },
        ];
        const field = FB.selectButton().key('view').label('View').options(options).build();
        const wrapper = mount(SkFormInput, { props: { field, options, value: 2 }, ...globalOpts });
        const choices = wrapper.findAll('button');
        expect(choices.map((button) => button.text())).toEqual(['List', 'Table']);
        expect(choices[0].get('.pi-list').attributes('aria-hidden')).toBe('true');
        await choices[0].trigger('click');
        expect(wrapper.emitted('update')).toEqual([[1]]);
    });

    it.each([
        ['name', 'blue', 'blue'],
        ['name-tone', 'blue-500', 'blue-600'],
        ['hex', '#3b82f6', '#2563eb'],
    ] as const)('preserves %s output and configured tones', async (format, value, expected) => {
        const field = FB.colorSelector().key('accent').format(format).tones([500, 600]).build();
        const wrapper = mount(SkFormInput, { props: { field, value }, ...globalOpts });
        expect(wrapper.get('output').text()).toBe(value);
        const tones = wrapper.findAll('button[aria-pressed]');
        if (format === 'name') {
            expect(tones).toHaveLength(0);
            return;
        }
        expect(tones).toHaveLength(2);
        expect(tones[0].attributes('aria-pressed')).toBe('true');
        await tones[1].trigger('click');
        expect(wrapper.emitted('update')).toEqual([[expected]]);
        expect(wrapper.get('output').text()).toBe(expected);
        await wrapper.setProps({ disabled: true });
        expect(tones.every((tone) => tone.attributes('disabled') !== undefined)).toBe(true);
    });
});

describe('SkFormInput — forcedDisabled contract', () => {
    it('componentProps.disabled: false cannot unlock a field the `disabled` prop forces off', () => {
        const field = FB.inputNumber().key('qty').label('Qty').props({ disabled: false }).build();
        const wrapper = mount(SkFormInput, {
            props: { field, value: 1, disabled: true },
            ...globalOpts,
        });

        expect((wrapper.get('input').element as HTMLInputElement).disabled).toBe(true);
    });

    it('componentProps.disabled: true still disables even when the `disabled` prop is false', () => {
        const field = FB.inputNumber().key('qty').label('Qty').props({ disabled: true }).build();
        const wrapper = mount(SkFormInput, {
            props: { field, value: 1, disabled: false },
            ...globalOpts,
        });

        expect((wrapper.get('input').element as HTMLInputElement).disabled).toBe(true);
    });

    it('neither prop nor componentProps set disabled → field stays enabled', () => {
        const field = FB.inputNumber().key('qty').label('Qty').build();
        const wrapper = mount(SkFormInput, {
            props: { field, value: 1, disabled: false },
            ...globalOpts,
        });

        expect((wrapper.get('input').element as HTMLInputElement).disabled).toBe(false);
    });

    it('componentProps.disabled also locks the password generator and the file picker', () => {
        const password = mount(SkFormInput, {
            props: {
                field: FB.password().key('pw').label('Password').generator().props({ disabled: true }).build(),
                value: '',
            },
            ...globalOpts,
        });
        expect(password.get('.sk-fb__password-generator button').attributes('disabled')).toBeDefined();

        const upload = mount(SkFormInput, {
            props: { field: FB.fileUpload().key('doc').label('Doc').props({ disabled: true }).build(), value: null },
            ...globalOpts,
        });
        expect(upload.get('input[type="file"]').attributes('disabled')).toBeDefined();
    });
});

describe('SkFormInput / SkFormFieldRenderer — control-id contract', () => {
    /**
     * For every WRAPPER_CONTROL_TYPE the label targets `${key}__control`
     * (the focusable inner control via PrimeVue's `inputId`), while the
     * outer PrimeVue component keeps the plain field key as its own `id` —
     * both ids must be present and distinct.
     */
    const cases: Array<[string, () => FieldConfig]> = [
        ['input-number', () => FB.inputNumber().key('qty').label('Qty').build()],
        ['date-picker', () => FB.datePicker().key('when').label('When').build()],
        ['select', () => FB.select().key('role').label('Role').options([{ label: 'Admin', value: 'admin' }]).build()],
        [
            'multiselect',
            () => FB.multiselect().key('roles').label('Roles').options([{ label: 'Admin', value: 'admin' }]).build(),
        ],
        ['password', () => FB.password().key('pwd').label('Password').feedback().build()],
        ['toggle-switch', () => FB.toggleSwitch().key('active').label('Active').build()],
    ];

    it.each(cases)('%s: label[for] targets controlId, wrapper keeps the field key as its id', (_type, buildField) => {
        const field = buildField();
        const config: FormBuilderConfig = { ...FB.form().build(), fields: [field] };
        const wrapper = mount(SkForm, {
            props: { config },
            global: { mocks: { $t: (key: string) => key }, plugins: [PrimeVue], stubs: { SkCard: SkCardStub } },
        });

        const label = wrapper.find(`label[for="${controlId(field)}"]`);
        expect(label.exists()).toBe(true);
        expect(controlId(field)).toBe(`${field.key}__control`);
        expect(wrapper.find(`#${field.key}`).exists()).toBe(true);

        wrapper.unmount();
    });
});

describe('SkFormInput / SkFormFieldRenderer — aria-describedby contract', () => {
    it('a rendered validation error carries the id the control points at via aria-describedby', () => {
        const field = FB.inputText().key('email').label('Email').build();
        const config: FormBuilderConfig = { ...FB.form().build(), fields: [field] };
        const wrapper = mount(SkForm, {
            props: { config, modelValue: { email: '' }, errors: { email: 'Required' } },
            global: { mocks: { $t: (key: string) => key }, plugins: [PrimeVue], stubs: { SkCard: SkCardStub } },
        });

        const errorEl = wrapper.find(`#${describedById(field)}`);
        expect(errorEl.exists()).toBe(true);
        expect(errorEl.text()).toBe('Required');
        expect(wrapper.get('input#email').attributes('aria-describedby')).toBe(describedById(field));
    });

    it('a feedback password routes aria-describedby to the inner input, not the PrimeVue wrapper', () => {
        const field = FB.password().key('pwd').label('Password').feedback().build();
        const config: FormBuilderConfig = { ...FB.form().build(), fields: [field] };
        const wrapper = mount(SkForm, {
            props: { config, modelValue: { pwd: '' }, errors: { pwd: 'Required' } },
            global: { mocks: { $t: (key: string) => key }, plugins: [PrimeVue], stubs: { SkCard: SkCardStub } },
        });

        expect(wrapper.get(`input#${controlId(field)}`).attributes('aria-describedby')).toBe(describedById(field));
    });

    /**
     * Wrapper-rooted PrimeVue controls: aria-describedby and aria-required must sit
     * on the focusable element (the selector), and nowhere else — a copy left on the
     * wrapper `<div>` is the regression this guards.
     */
    const wrapped: Array<[string, () => FieldConfig, (field: FieldConfig) => string]> = [
        ['input-number', () => FB.inputNumber().key('qty').label('Qty').required().build(), (f) => `input#${controlId(f)}`],
        ['input-otp', () => FB.inputOtp().key('otp').label('Code').required().build(), () => 'input'],
        ['date-picker', () => FB.datePicker().key('when').label('When').required().build(), (f) => `input#${controlId(f)}`],
        [
            'select',
            () => FB.select().key('role').label('Role').required().options([{ label: 'Admin', value: 'admin' }]).build(),
            (f) => `#${controlId(f)}`,
        ],
        [
            'multiselect',
            () => FB.multiselect().key('roles').label('Roles').required().options([{ label: 'Admin', value: 'admin' }]).build(),
            (f) => `#${controlId(f)}`,
        ],
        ['checkbox', () => FB.checkbox().key('terms').label('Terms').required().build(), (f) => `input#${f.key}`],
        ['toggle-switch', () => FB.toggleSwitch().key('active').label('Active').required().build(), (f) => `input#${controlId(f)}`],
        ['password', () => FB.password().key('pwd').label('Password').feedback().required().build(), (f) => `input#${controlId(f)}`],
    ];

    it.each(wrapped)('%s: ARIA state lands on the focusable element only', (_type, buildField, focusSelector) => {
        const field = buildField();
        const config: FormBuilderConfig = { ...FB.form().build(), fields: [field] };
        const wrapper = mount(SkForm, {
            props: { config, modelValue: {}, errors: { [field.key]: 'Required' } },
            global: { mocks: { $t: (key: string) => key }, plugins: [PrimeVue], stubs: { SkCard: SkCardStub } },
        });

        const targets = wrapper.findAll(focusSelector(field));
        expect(targets.length).toBeGreaterThan(0);
        for (const target of targets) {
            expect(target.attributes('aria-describedby')).toBe(describedById(field));
            expect(target.attributes('aria-required')).toBe('true');
        }
        expect(wrapper.findAll('[aria-describedby]')).toHaveLength(targets.length);
        expect(wrapper.findAll('[aria-required]')).toHaveLength(targets.length);

        wrapper.unmount();
    });
});

describe('SkFormInput — typed date-time', () => {
    const type = async (field: { build: () => FieldConfig }, text: string): Promise<unknown> => {
        const wrapper = mount(SkFormInput, { props: { field: field.build(), value: null }, ...globalOpts });
        await wrapper.get('input').setValue(text);
        const updates = wrapper.emitted('update');
        wrapper.unmount();
        return updates?.at(-1)?.[0];
    };
    const picker = () => FB.datePicker().key('at').label('At');

    it('reaches the form in 24-hour mode', async () => {
        expect(await type(picker().showTime(), '25/12/2026 15:30')).toEqual(new Date(2026, 11, 25, 15, 30));
        expect(await type(picker().showTime().selectionMode('range'), '25/12/2026 09:00 - 26/12/2026 18:15')).toEqual([
            new Date(2026, 11, 25, 9, 0),
            new Date(2026, 11, 26, 18, 15),
        ]);
    });

    it('still needs AM or PM in 12-hour mode', async () => {
        expect(await type(picker().showTime().hourFormat('12'), '25/12/2026 03:30 PM')).toEqual(new Date(2026, 11, 25, 15, 30));
        expect(await type(picker().showTime().hourFormat('12'), '25/12/2026 03:30')).toBeUndefined();
    });

    it('takes neither an impossible time nor half a value', async () => {
        expect(await type(picker().showTime(), '25/12/2026 25:00')).toBeUndefined();
        expect(await type(picker().showTime(), '25/12/2026')).toBeUndefined();
    });

    it.each(['25/12/2026 15:300', '25/12/2026 15:30x', '25/12/2026 03:30 PM'])('does not cut %s to a time nobody typed', async (text) => {
        expect(await type(picker().showTime(), text)).toBeUndefined();
    });

    it('reads the time after a date format that has one of its own', async () => {
        expect(await type(picker().showTime().dateFormat("'UTC+02:00' dd/mm/yy"), 'UTC+02:00 25/12/2026 15:30')).toEqual(
            new Date(2026, 11, 25, 15, 30),
        );
    });

    it('leaves AM/PM of the open picker alone when it refuses the text', async () => {
        const field = picker().showTime().hourFormat('12').maxDate(new Date(2026, 11, 26, 18, 0)).build();
        const wrapper = mount(SkFormInput, { props: { field, value: new Date(2026, 11, 24, 10, 0) }, ...globalOpts });
        const state = wrapper.findComponent({ name: 'DatePicker' }).vm as unknown as { pm: boolean };
        await wrapper.get('input').setValue('26/12/2026 10:00 PM');
        expect(wrapper.emitted('update')).toBeUndefined();
        expect(state.pm).toBe(false);
        await wrapper.get('input').setValue('26/12/2026 05:00 PM');
        expect(wrapper.emitted('update')?.at(-1)?.[0]).toEqual(new Date(2026, 11, 26, 17, 0));
        expect(state.pm).toBe(true);
        wrapper.unmount();
    });

    it('keeps the time inside the bounds, not only the day', async () => {
        const bounded = () => picker().showTime().minDate(new Date(2026, 11, 25, 12, 0, 30)).maxDate(new Date(2026, 11, 26, 18, 0));
        expect(await type(bounded(), '25/12/2026 09:00')).toBeUndefined();
        expect(await type(bounded(), '26/12/2026 18:01')).toBeUndefined();
        expect(await type(bounded(), '25/12/2026 12:00')).toEqual(new Date(2026, 11, 25, 12, 0));
        expect(await type(bounded(), '26/12/2026 18:00')).toEqual(new Date(2026, 11, 26, 18, 0));
        expect(await type(bounded().selectionMode('range'), '25/12/2026 13:00 - 26/12/2026 19:00')).toBeUndefined();
    });
});
