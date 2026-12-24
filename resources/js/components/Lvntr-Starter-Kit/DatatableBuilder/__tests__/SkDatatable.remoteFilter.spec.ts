import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { DB } from '../core';

const apiGet = vi.fn<(url: string) => Promise<unknown>>();

vi.mock('@/composables/useApi', () => ({
    useApi: () => ({ get: apiGet, post: vi.fn(), put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useRefreshBus', () => ({
    useRefreshBus: () => ({ on: vi.fn(), off: vi.fn(), emit: vi.fn() }),
}));

const { default: SkDatatable } = await import('../SkDatatable.vue');

describe('DB.filter().remoteSearch()', () => {
    beforeEach(() => {
        sessionStorage.clear();
        localStorage.clear();
        apiGet.mockReset().mockImplementation(async (url) =>
            url.startsWith('/customers')
                ? [{ label: 'Ada', value: 5 }]
                : { data: [], total: 0, per_page: 10, current_page: 1, last_page: 1, from: 0, to: 0 },
        );
    });

    it('never loads the whole list and labels only the active value', async () => {
        const filter = DB.filter().key('customer').label('Customer').remoteSearch('/customers');
        const wrapper = shallowMount(SkDatatable, {
            props: { config: DB.table().route('/orders/dt').addFilters(filter).build() },
            global: { mocks: { $t: (key: string) => key } },
        });
        await flushPromises();
        const lookups = (): string[] => apiGet.mock.calls.map(([url]) => url).filter((u) => u.startsWith('/customers'));
        expect(lookups()).toEqual([]);

        const vm = wrapper.vm as unknown as {
            activeFilters: Record<string, unknown>;
            filterDisplayValue: (filter: unknown) => string;
        };
        // A URL restore yields a string while the server answers with a number.
        vm.activeFilters.customer = '5';
        await flushPromises();

        expect(lookups()).toEqual(['/customers?ids%5B%5D=5']);
        expect(vm.filterDisplayValue(filter.build())).toBe('Ada');
    });
});
