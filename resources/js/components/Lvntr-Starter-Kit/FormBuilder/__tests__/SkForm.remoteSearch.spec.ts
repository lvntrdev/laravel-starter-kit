import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import PrimeVue from 'primevue/config';
import MultiSelect from 'primevue/multiselect';
import Select from 'primevue/select';
import { FB } from '../core';
import type { FormBuilderConfig } from '../core';

/** `FB.select().remoteSearch()`: PrimeVue is mounted for real, only the network is faked. */

const apiGet = vi.fn<(url: string) => Promise<unknown>>();

vi.mock('@/composables/useApi', () => ({
    useApi: () => ({ get: apiGet, post: vi.fn(), put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({ confirmDelete: vi.fn(), confirm: vi.fn() }),
}));
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ open: vi.fn(), close: vi.fn() }) }));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useCan', () => ({ useCan: () => ({ can: () => true }) }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

if (!window.matchMedia) {
    window.matchMedia = ((query: string) => ({
        matches: false,
        media: query,
        addEventListener: () => {},
        removeEventListener: () => {},
    })) as unknown as typeof window.matchMedia;
}

const { default: SkForm } = await import('../SkForm.vue');

const SkCard = defineComponent({
    name: 'SkCard',
    setup: (_props, { slots }) => () => h('div', [slots.content?.()]),
});

let wrapper: VueWrapper | null = null;

function mountForm(config: FormBuilderConfig): VueWrapper {
    wrapper = mount(SkForm, {
        props: { config },
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key }, plugins: [PrimeVue], stubs: { SkCard } },
    });
    return wrapper;
}

/** Query string of the n-th request (negative counts from the end). */
const sent = (n: number): URLSearchParams => new URL(apiGet.mock.calls.at(n)![0], 'http://x').searchParams;

const listed = (): (string | undefined)[] =>
    [...document.querySelectorAll('[role="option"]')].map((el) => el.textContent?.trim());

async function open(w: VueWrapper): Promise<void> {
    await w.find('.p-select').trigger('click');
    await flushPromises();
}

async function type(text: string): Promise<void> {
    const input = document.querySelector<HTMLInputElement>('.p-select-filter')!;
    input.value = text;
    input.dispatchEvent(new Event('input'));
    await vi.advanceTimersByTimeAsync(300);
}

describe('FB.select().remoteSearch()', () => {
    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        apiGet.mockReset().mockResolvedValue([]);
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        document.body.innerHTML = '';
        vi.useRealTimers();
    });

    it('asks for nothing until opened, then lists what the server matched on another column', async () => {
        const w = mountForm(FB.form().addFields(FB.select().key('customer').remoteSearch('/c?active=1')).build());
        await flushPromises();
        expect(apiGet).not.toHaveBeenCalled();

        await open(w);
        expect(apiGet.mock.calls[0][0]).toBe('/c?active=1&q=&limit=20');

        // Matched by e-mail: the label does not contain the typed text.
        apiGet.mockResolvedValue([{ label: 'Ada', value: 1 }]);
        await type('lovelace@');

        expect(sent(-1).get('q')).toBe('lovelace@');
        expect(apiGet).toHaveBeenCalledTimes(2);
        expect(listed()).toEqual(['Ada']);
    });

    it('labels an existing value, keeps its type and leaves the selection visible while searching', async () => {
        apiGet.mockResolvedValue([{ label: 'Ada', value: 5 }]);
        const w = mountForm(
            FB.form()
                .submit({ url: '/x' })
                .initialData({ customer: '5' })
                .addFields(FB.select().key('customer').remoteSearch('/c'))
                .build(),
        );
        await flushPromises();

        expect(sent(0).getAll('ids[]')).toEqual(['5']);
        expect(w.find('.p-select-label').text()).toBe('Ada');
        expect(w.findComponent(Select).props('modelValue')).toBe('5');

        apiGet.mockResolvedValue([{ label: 'Bora', value: 6 }]);
        await open(w);
        expect(w.find('.p-select-label').text()).toBe('Ada');
        expect(listed()).toEqual(['Ada', 'Bora']);
    });

    it('drops a slow answer to an older search', async () => {
        const w = mountForm(FB.form().addFields(FB.select().key('customer').remoteSearch('/c')).build());
        await open(w);

        let answerOld!: (rows: unknown) => void;
        apiGet.mockReturnValueOnce(new Promise((resolve) => (answerOld = resolve)));
        await type('a');
        apiGet.mockResolvedValueOnce([{ label: 'New', value: 2 }]);
        await type('ab');
        answerOld([{ label: 'Old', value: 1 }]);
        await flushPromises();

        expect(listed()).toEqual(['New']);
    });

    it('drops an answer that arrives between a keystroke and its delayed search', async () => {
        const w = mountForm(FB.form().addFields(FB.select().key('customer').remoteSearch('/c')).build());
        await open(w);

        let answerOld!: (rows: unknown) => void;
        apiGet.mockReturnValueOnce(new Promise((resolve) => (answerOld = resolve)));
        await type('a');

        const input = document.querySelector<HTMLInputElement>('.p-select-filter')!;
        input.value = 'ab';
        input.dispatchEvent(new Event('input'));
        answerOld([{ label: 'Old', value: 1 }]);
        await flushPromises();

        expect(listed()).not.toContain('Old');
    });

    it('clears the value when the parent field is emptied', async () => {
        const w = mountForm(
            FB.form()
                .submit({ url: '/x' })
                .initialData({ country: 'TR', city: 34 })
                .addFields(
                    FB.inputText().key('country'),
                    FB.select()
                        .key('city')
                        .remoteSearch((values) => (values.country ? `/cities?country=${values.country}` : null)),
                )
                .build(),
        );
        await flushPromises();

        await w.find('input[type="text"]').setValue('');
        await flushPromises();

        expect(w.findComponent(Select).props('modelValue')).toBeNull();
    });

    it('clears the value when the parent field changes its URL and is disabled without one', async () => {
        const config = FB.form()
            .submit({ url: '/x' })
            .initialData({ country: 'TR', city: 34 })
            .addFields(
                FB.inputText().key('country'),
                FB.select()
                    .key('city')
                    .remoteSearch((values) => (values.country ? `/cities?country=${values.country}` : null)),
            )
            .build();
        const w = mountForm(config);
        await flushPromises();
        expect(w.findComponent(Select).props('modelValue')).toBe(34);

        await w.find('input[type="text"]').setValue('DE');
        await flushPromises();
        expect(w.findComponent(Select).props('modelValue')).toBeNull();

        await w.find('input[type="text"]').setValue('');
        await flushPromises();
        expect(w.findComponent(Select).props('disabled')).toBe(true);
    });

    it('labels every multiselect value and shows an unknown one as is', async () => {
        apiGet.mockResolvedValue([{ label: 'Ada', value: 1 }]);
        const w = mountForm(
            FB.form()
                .submit({ url: '/x' })
                .initialData({ people: [1, 99] })
                .addFields(FB.multiselect().key('people').remoteSearch('/p'))
                .build(),
        );
        await flushPromises();

        expect(sent(0).getAll('ids[]')).toEqual(['1', '99']);
        expect(w.findComponent(MultiSelect).text()).toContain('Ada');
        expect(w.findComponent(MultiSelect).text()).toContain('99');
    });

    it('is refused for other field types and inside a repeater', () => {
        expect(() => FB.radio().key('r').remoteSearch('/r')).toThrow(/remoteSearch/);
        expect(() => FB.repeater().key('rows').addFields(FB.select().key('c').remoteSearch('/c'))).toThrow(
            /remoteSearch/,
        );
    });
});
