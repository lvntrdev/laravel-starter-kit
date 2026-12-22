import { describe, it, expect, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import EditorInput from '../inputs/EditorInput.vue';

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));

/** Tools live partly in menus; each preset must still offer exactly its documented set. */
async function menus(props: Record<string, unknown>) {
    const wrapper = mount(EditorInput, {
        props: { modelValue: '<p>start</p>', ...props },
        global: { plugins: [PrimeVue], mocks: { $t: (key: string) => key } },
    });
    await flushPromises();
    const found: Record<string, { label: string; command: (event: object) => void }[]> = {};
    for (const menu of wrapper.findAllComponents({ name: 'EditorToolbarMenu' })) {
        found[(menu.props('label') as string).replace('sk-editor.', '')] = menu.props('items');
    }
    return { wrapper, found };
}

const labels = (items?: { label: string }[]) => items?.map((item) => item.label.replace('sk-editor.', ''));

describe('EditorInput toolbar menus', () => {
    it('offers no menus in minimal without links', async () => {
        expect((await menus({ toolbar: 'minimal' })).found).toEqual({});
    });

    it('offers alignment and the standard insert tools in standard', async () => {
        const { found } = await menus({ toolbar: 'standard' });

        expect(Object.keys(found)).toEqual(['align', 'insert']);
        expect(labels(found.insert)).toEqual(['table_insert', 'blockquote']);
    });

    it('offers every tool in full', async () => {
        const { found } = await menus({ toolbar: 'full', links: true });

        expect(Object.keys(found)).toEqual([
            'text_style',
            'font_family',
            'font_size',
            'more_format',
            'align',
            'line_height',
            'insert',
        ]);
        expect(labels(found.insert)).toEqual([
            'button',
            'table_insert',
            'blockquote',
            'code_block',
            'horizontal_rule',
            'youtube',
        ]);
    });

    it('applies a menu choice to the content', async () => {
        const { wrapper, found } = await menus({ toolbar: 'full' });
        found.text_style.find((item) => item.label === 'sk-editor.h3')!.command({});

        expect(wrapper.emitted('update:modelValue')?.at(-1)?.[0]).toContain('<h3>start</h3>');
    });
});
