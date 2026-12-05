import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import PrimeVue from 'primevue/config';
import { FB } from '../core';
import type { FormBuilderConfig, RepeaterFieldConfig } from '../core';

/**
 * FB.repeater() / FB.keyValue(): builder output, the unsupported-child guard,
 * and SkForm wiring (per-row values, `items.0.price` errors under row 0,
 * immutable add/remove, deep-equal default rebuilds).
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
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useCan', () => ({
    useCan: () => ({ can: () => true }),
}));
vi.mock('primevue/usetoast', () => ({
    useToast: () => ({ add: vi.fn() }),
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

if (!window.matchMedia) {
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

const { default: SkForm } = await import('../SkForm.vue');

const SkCardStub = defineComponent({
    name: 'SkCard',
    setup(_props, { slots }) {
        return () => h('div', [slots.content?.()]);
    },
});

const mounted: Array<{ unmount: () => void }> = [];
afterEach(() => {
    for (const w of mounted.splice(0)) w.unmount();
});

function mountForm(config: FormBuilderConfig, props: Record<string, unknown> = {}) {
    const wrapper = mount(SkForm, {
        props: { config, ...props },
        global: { mocks: { $t: (key: string) => key }, plugins: [PrimeVue], stubs: { SkCard: SkCardStub } },
    });
    mounted.push(wrapper);
    return wrapper;
}

function itemsRepeater() {
    return FB.repeater()
        .key('items')
        .min(1)
        .max(3)
        .sortable()
        .addFields(FB.inputText().key('name'), FB.inputNumber().key('price'));
}

describe('RepeaterBuilder', () => {
    it('builds a repeater config with children, limits and min empty rows as default', () => {
        const cfg = itemsRepeater().build();

        expect(cfg.type).toBe('repeater');
        expect(cfg.min).toBe(1);
        expect(cfg.max).toBe(3);
        expect(cfg.sortable).toBe(true);
        expect(cfg.fields.map((f) => f.key)).toEqual(['name', 'price']);
        expect(cfg.defaultValue).toEqual([{ name: null, price: null }]);
    });

    it('defaults to an empty array without min', () => {
        const cfg = FB.repeater().key('rows').addFields(FB.inputText().key('a')).build();
        expect(cfg.defaultValue).toEqual([]);
    });

    it('FB.keyValue() is a two-column repeater preset with key/value text children', () => {
        const cfg = FB.keyValue().key('meta').build() as RepeaterFieldConfig;

        expect(cfg.type).toBe('repeater');
        expect(cfg.cols).toBe(2);
        expect(cfg.fields.map((f) => [f.key, f.type])).toEqual([
            ['key', 'input-text'],
            ['value', 'input-text'],
        ]);
    });

    it.each([
        ['file upload', () => FB.fileUpload().key('f')],
        ['translatable', () => FB.translatableText().key('t')],
        ['editor', () => FB.editor().key('e')],
        ['section', () => FB.section('s')],
        ['slot', () => FB.slot().key('x')],
        ['nested repeater', () => FB.repeater().key('inner')],
    ])('rejects a %s child with a clear error', (_label, make) => {
        expect(() => FB.repeater().key('items').addFields(make())).toThrow(/FB\.repeater\(\).*unsupported type/);
    });

    it('rejects an optionsUrl select child', () => {
        expect(() => FB.repeater().key('items').addFields(FB.select().key('s').optionsUrl('/x'))).toThrow(
            /optionsUrl/,
        );
    });
});

describe('SkForm + repeater', () => {
    it('renders one row per value with unique per-row ids', () => {
        const config = FB.form()
            .initialData({ items: [{ name: 'A', price: 1 }, { name: 'B', price: 2 }] })
            .submit({ url: '/x', method: 'put' })
            .addFields(itemsRepeater())
            .build();
        const wrapper = mountForm(config);

        expect(wrapper.findAll('.sk-fb__repeater-row')).toHaveLength(2);
        const r0 = wrapper.find('input#items\\.0\\.name');
        const r1 = wrapper.find('input#items\\.1\\.name');
        expect((r0.element as HTMLInputElement).value).toBe('A');
        expect((r1.element as HTMLInputElement).value).toBe('B');
    });

    it('shows a Laravel 422 `items.0.price` error under row 0 only', () => {
        const config = FB.form().addFields(itemsRepeater()).build();
        const wrapper = mountForm(config, {
            modelValue: { items: [{ name: 'A', price: null }, { name: 'B', price: null }] },
            errors: { 'items.0.price': 'Price is required.' },
        });

        const rows = wrapper.findAll('.sk-fb__repeater-row');
        expect(rows[0].find('.sk-fb__error').text()).toBe('Price is required.');
        expect(rows[1].find('.sk-fb__error').exists()).toBe(false);
    });

    it('edits, adds and removes rows immutably as a whole new array', async () => {
        const initial = [{ name: 'A', price: 1 }];
        const config = FB.form().addFields(itemsRepeater()).build();
        const wrapper = mountForm(config, { modelValue: { items: initial } });

        await wrapper.find('input#items\\.0\\.name').setValue('Z');
        const afterEdit = wrapper.emitted('update:modelValue')!.at(-1)![0] as { items: unknown[] };
        expect(afterEdit.items).toEqual([{ name: 'Z', price: 1 }]);
        expect(afterEdit.items).not.toBe(initial);
        expect(initial[0].name).toBe('A');

        await wrapper.setProps({ modelValue: afterEdit });
        await wrapper.find('[data-action="add"]').trigger('click');
        const afterAdd = wrapper.emitted('update:modelValue')!.at(-1)![0] as { items: unknown[] };
        expect(afterAdd.items).toEqual([{ name: 'Z', price: 1 }, { name: null, price: null }]);

        await wrapper.setProps({ modelValue: afterAdd });
        await wrapper.findAll('[data-action="remove"]')[0].trigger('click');
        const afterRemove = wrapper.emitted('update:modelValue')!.at(-1)![0] as { items: unknown[] };
        expect(afterRemove.items).toEqual([{ name: null, price: null }]);
    });

    it('disables remove at min and add at max', async () => {
        const config = FB.form().addFields(itemsRepeater()).build();
        const wrapper = mountForm(config, { modelValue: { items: [{ name: 'A', price: 1 }] } });
        expect(wrapper.find('[data-action="remove"]').attributes('disabled')).toBeDefined();

        await wrapper.setProps({
            modelValue: { items: [{ name: 'A' }, { name: 'B' }, { name: 'C' }] },
        });
        expect(wrapper.find('[data-action="add"]').attributes('disabled')).toBeDefined();
    });

    it('a rebuilt config with identical rows does not reset in-progress state', async () => {
        const build = () =>
            FB.form()
                .initialData({ items: [{ name: 'A', price: 1 }] })
                .submit({ url: '/x', method: 'put' })
                .addFields(itemsRepeater())
                .build();
        const wrapper = mountForm(build());
        const vm = wrapper.vm as unknown as { setValue: (k: string, v: unknown) => void; currentValues: Record<string, unknown> };

        vm.setValue('items', [{ name: 'A', price: 1 }]);
        await wrapper.setProps({ config: build() });
        await flushPromises();

        expect(vm.currentValues.items).toEqual([{ name: 'A', price: 1 }]);
        expect((wrapper.vm as unknown as { isDirty: boolean }).isDirty).toBe(false);
    });

    it('a rebuilt config with identical rows keeps a dirty form dirty and its edits intact', async () => {
        const build = () =>
            FB.form()
                .initialData({ items: [{ name: 'A', price: 1 }] })
                .submit({ url: '/x', method: 'put' })
                .addFields(itemsRepeater())
                .build();
        const wrapper = mountForm(build());
        const vm = wrapper.vm as unknown as {
            setValue: (k: string, v: unknown) => void;
            currentValues: Record<string, unknown>;
            isDirty: boolean;
        };

        vm.setValue('items', [{ name: 'Edited', price: 1 }]);
        await flushPromises();
        expect(vm.isDirty).toBe(true);

        // Parent re-renders and hands over a freshly built config whose rows are deep-equal.
        await wrapper.setProps({ config: build() });
        await flushPromises();

        expect(vm.currentValues.items).toEqual([{ name: 'Edited', price: 1 }]);
        expect(vm.isDirty).toBe(true);
    });
});
