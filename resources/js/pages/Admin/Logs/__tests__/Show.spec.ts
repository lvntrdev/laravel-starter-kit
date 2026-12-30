import { flushPromises, mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import PrimeVue from 'primevue/config';
import Select from 'primevue/select';

const get = vi.fn().mockResolvedValue({ entries: [], next_cursor: null, eof: true });

vi.mock('@/layouts/AdminLayout.vue', () => ({ default: { template: '<main><slot /></main>' } }));
vi.mock('@/composables/useApi', () => ({ useApi: () => ({ get }) }));
vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@lvntr/components/utils/datetime', () => ({ formatDateTime: () => '', formatTime: () => '' }));

const { default: Show } = await import('../Show.vue');

it('keeps the log level, second precision and search filters when applying and resetting PrimeVue controls', async () => {
    vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
    const wrapper = mount(Show, {
        props: { file: {
            name: 'app-2026-12-30.log', path: 'logs/app-2026-12-30.log', size_bytes: 42,
            modified_at: '2026-12-30T10:00:00Z', channel_type: 'daily', is_active: true,
        } },
        global: {
            plugins: [PrimeVue],
            mocks: { $t: (key: string) => key },
            stubs: { SkCard: { template: '<div><slot /></div>' } },
        },
    });

    try {
        await flushPromises();
        const level = wrapper.getComponent(Select);
        expect(level.props('modelValue')).toBe('all');
        level.vm.$emit('update:modelValue', 'error');
        await wrapper.get('#log-start').setValue('08:15:10');
        await wrapper.get('#log-end').setValue('10:45:40');
        await wrapper.get('#log-keyword').setValue('örnek');
        await wrapper.get('#log-keyword').trigger('keyup', { key: 'Enter' });
        await flushPromises();

        const params = () => new URL(get.mock.calls.at(-1)![0], window.location.origin).searchParams;
        expect(params().getAll('levels[]')).toEqual(['error']);
        expect(params().get('from')).toBe(new Date('2026-12-30T08:15:10').toISOString());
        expect(params().get('to')).toBe(new Date('2026-12-30T10:45:40').toISOString());
        expect(params().get('keyword')).toBe('örnek');

        await wrapper.findAll('button').find((button) => button.text() === 'sk-log.reset')!.trigger('click');
        await flushPromises();
        expect(level.props('modelValue')).toBe('all');
        for (const key of ['levels[]', 'from', 'to', 'keyword']) expect(params().has(key)).toBe(false);
    } finally {
        wrapper.unmount();
        vi.unstubAllGlobals();
    }
});
