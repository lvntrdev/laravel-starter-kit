import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';

import { ref } from 'vue';
import RepeaterInput from '../inputs/RepeaterInput.vue';
import { SK_FORM_RENDER_CTX } from '../core/renderContext';
import type { RenderCtx } from '../SkFormFieldRenderer.vue';
import { FB } from '../core';
import type { RepeaterFieldConfig } from '../core';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('@/composables/useApi', () => ({
    useApi: () => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({ confirmDelete: vi.fn(), confirm: vi.fn() }),
}));
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ open: vi.fn(), close: vi.fn() }) }));
vi.mock('@/composables/useCan', () => ({ useCan: () => ({ can: () => true }) }));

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

type Row = Record<string, unknown>;

const mounted: Array<{ unmount: () => void }> = [];
afterEach(() => {
    for (const w of mounted.splice(0)) w.unmount();
});

function field(opts: { min?: number; max?: number; sortable?: boolean } = {}): RepeaterFieldConfig {
    const b = FB.repeater().key('items').addFields(FB.inputText().key('name'), FB.inputText().key('note'));
    if (opts.min !== undefined) b.min(opts.min);
    if (opts.max !== undefined) b.max(opts.max);
    if (opts.sortable) b.sortable();
    return b.build() as RepeaterFieldConfig;
}

function mountInput(cfg: RepeaterFieldConfig, rows: Row[], extra: Record<string, unknown> = {}) {
    const wrapper = mount(RepeaterInput, {
        props: { field: cfg, modelValue: rows, ...extra },
        global: {
            plugins: [PrimeVue],
            mocks: { $t: (key: string) => key },
            directives: { tooltip: {} },
        },
    });
    mounted.push(wrapper);
    return wrapper;
}

const lastUpdate = (w: ReturnType<typeof mountInput>) => w.emitted('update')!.at(-1)![0] as Row[];

const ROWS: Row[] = [
    { name: 'A', note: 'a' },
    { name: 'B', note: 'b' },
    { name: 'C', note: 'c' },
];

describe('RepeaterInput', () => {
    it('add emits a new array with an empty row and leaves the prop untouched', async () => {
        const rows: Row[] = [{ name: 'A', note: 'a' }];
        const w = mountInput(field(), rows);

        await w.find('[data-action="add"]').trigger('click');

        const next = lastUpdate(w);
        expect(next).toEqual([{ name: 'A', note: 'a' }, { name: null, note: null }]);
        expect(next).not.toBe(rows);
        expect(rows).toHaveLength(1);
    });

    it('disables add at max and emits nothing', async () => {
        const w = mountInput(field({ max: 3 }), ROWS);
        const add = w.find('[data-action="add"]');

        expect(add.attributes('disabled')).toBeDefined();
        await add.trigger('click');
        expect(w.emitted('update')).toBeUndefined();
    });

    it('disables remove at min and emits nothing', async () => {
        const w = mountInput(field({ min: 1 }), [ROWS[0]]);
        const remove = w.find('[data-action="remove"]');

        expect(remove.attributes('disabled')).toBeDefined();
        await remove.trigger('click');
        expect(w.emitted('update')).toBeUndefined();
    });

    it('remove drops only the clicked row', async () => {
        const w = mountInput(field(), ROWS);
        await w.findAll('[data-action="remove"]')[1].trigger('click');
        expect(lastUpdate(w).map((r) => r.name)).toEqual(['A', 'C']);
    });

    it('move down / move up reorder the rows and the edge buttons are disabled', async () => {
        const w = mountInput(field({ sortable: true }), ROWS);
        const down = () => w.findAll('[data-move="1"]');
        const up = () => w.findAll('[data-move="-1"]');

        expect(up()[0].attributes('disabled')).toBeDefined();
        expect(down()[2].attributes('disabled')).toBeDefined();

        await down()[0].trigger('click');
        expect(lastUpdate(w).map((r) => r.name)).toEqual(['B', 'A', 'C']);

        await up()[2].trigger('click');
        expect(lastUpdate(w).map((r) => r.name)).toEqual(['A', 'C', 'B']);
    });

    it('has no move buttons unless sortable', () => {
        const w = mountInput(field(), ROWS);
        expect(w.find('[data-move]').exists()).toBe(false);
    });

    it('a child input update writes only its own row', async () => {
        const w = mountInput(field(), ROWS);

        await w.find('input#items\\.1\\.name').setValue('B2');

        const next = lastUpdate(w);
        expect(next).toEqual([ROWS[0], { name: 'B2', note: 'b' }, ROWS[2]]);
        // Untouched rows keep their identity.
        expect(next[0]).toBe(ROWS[0]);
        expect(next[2]).toBe(ROWS[2]);
        expect(ROWS[1].name).toBe('B');
    });

    it('disabled blocks add, remove and reorder', () => {
        const w = mountInput(field({ sortable: true }), ROWS, { disabled: true });

        expect(w.find('[data-action="add"]').attributes('disabled')).toBeDefined();
        for (const b of w.findAll('[data-action="remove"], [data-move]')) {
            expect(b.attributes('disabled')).toBeDefined();
        }
    });

    it('routes a row error to that row only', () => {
        const w = mountInput(field(), ROWS.slice(0, 2), { errors: [{}, { name: 'Bad name' }] });
        const rows = w.findAll('.sk-fb__repeater-row');

        expect(rows[0].find('.sk-fb__error').exists()).toBe(false);
        expect(rows[1].find('.sk-fb__error').text()).toBe('Bad name');
    });

    it('keeps an error on its row after the row moves, and drops it when the row is removed', async () => {
        const errors = [{}, { name: 'Bad name' }];
        const w = mountInput(field({ sortable: true }), ROWS.slice(0, 2), { errors });

        // Move row 1 ("B", the one with the error) up to index 0; the parent echoes the new order.
        await w.findAll('.sk-fb__repeater-row')[1].find('[data-move="-1"]').trigger('click');
        await w.setProps({ modelValue: lastUpdate(w), errors: [{}, { name: 'Bad name' }] });

        let rows = w.findAll('.sk-fb__repeater-row');
        expect(rows[0].find('.sk-fb__error').text()).toBe('Bad name');
        expect(rows[1].find('.sk-fb__error').exists()).toBe(false);

        await rows[0].find('[data-action="remove"]').trigger('click');
        await w.setProps({ modelValue: lastUpdate(w), errors: [{}, { name: 'Bad name' }] });

        rows = w.findAll('.sk-fb__repeater-row');
        expect(rows).toHaveLength(1);
        expect(rows[0].find('.sk-fb__error').exists()).toBe(false);
    });

    it('freezes row order while the form is submitting and re-maps errors when it ends', async () => {
        const rootCtx = (processing: boolean): RenderCtx => ({
            config: { layout: 'vertical', cols: 1, fields: [] },
            getValue: () => undefined,
            setValue: () => {},
            getOptions: () => [],
            isVisible: () => true,
            isDisabled: () => false,
            isLoading: () => false,
            optionError: () => false,
            hasInlineLabel: () => false,
            hasInlineFieldLabel: () => false,
            isControlRight: () => false,
            isTranslatableField: () => false,
            displayLabel: (f) => f.label ?? f.key,
            translatableErrorsFor: () => undefined,
            activeErrors: {},
            colsClassMap: {},
            colSpanClassMap: {},
            currentValues: {},
            processing,
        });
        const ctx = ref(rootCtx(true));
        const wrapper = mount(RepeaterInput, {
            props: { field: field({ sortable: true }), modelValue: ROWS.slice(0, 2) },
            global: {
                plugins: [PrimeVue],
                mocks: { $t: (key: string) => key },
                directives: { tooltip: {} },
                provide: { [SK_FORM_RENDER_CTX as symbol]: ctx },
            },
        });
        mounted.push(wrapper);

        expect(wrapper.find('[data-move="-1"]:not(:disabled)').exists()).toBe(false);
        expect(wrapper.find('[data-action="remove"]:not(:disabled)').exists()).toBe(false);

        ctx.value = rootCtx(false);
        await wrapper.setProps({ errors: [{ name: 'Bad name' }] });

        expect(wrapper.findAll('.sk-fb__repeater-row')[0].find('.sk-fb__error').text()).toBe('Bad name');
        expect(wrapper.find('[data-move="1"]:not(:disabled)').exists()).toBe(true);
    });
});
