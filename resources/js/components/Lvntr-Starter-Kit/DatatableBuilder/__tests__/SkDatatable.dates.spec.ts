import { afterAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { DB } from '../core';

// West of UTC on purpose: `new Date('2025-01-15')` is the 14th here, so a UTC
// parse shows up as a shifted day. It would pass unnoticed in UTC or east of it.
const originalTz = process.env.TZ;
process.env.TZ = 'America/New_York';

const requested: string[] = [];
const apiGet = vi.fn((url: string) => {
    requested.push(decodeURIComponent(url));
    return Promise.resolve({ data: [], total: 0, per_page: 10, current_page: 1, last_page: 1, from: 0, to: 0 });
});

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

const BLOB_KEY = 'dt:/api/dates/dt-api';

function mountTable() {
    const config = DB.table()
        .route('/api/dates/dt-api')
        .addFilters(DB.filter().key('day').type('date'), DB.filter().key('created').type('daterange'))
        .build();

    return shallowMount(SkDatatable, { props: { config }, global: { mocks: { $t: (k: string) => k } } });
}

function seedBlob(filters: Record<string, unknown>): void {
    sessionStorage.setItem(
        BLOB_KEY,
        JSON.stringify({ search: '', sortKey: '', sortOrder: 'asc', page: 1, perPage: 10, filters }),
    );
    sessionStorage.setItem(`${BLOB_KEY}:reload`, '1');
}

beforeEach(() => {
    requested.length = 0;
    sessionStorage.clear();
    localStorage.clear();
    window.history.replaceState({}, '', '/panel/dates');
});

afterAll(() => {
    if (originalTz === undefined) delete process.env.TZ;
    else process.env.TZ = originalTz;
});

describe('SkDatatable — date filters are local calendar days', () => {
    it('runs west of UTC', () => {
        expect(new Date(2025, 0, 15).getTimezoneOffset()).toBe(300);
    });

    it('sends and stores a picked date as Y-m-d', async () => {
        vi.useFakeTimers();
        const wrapper = mountTable();
        await vi.runAllTimersAsync();

        (wrapper.vm as unknown as { activeFilters: Record<string, unknown> }).activeFilters.day = new Date(2025, 0, 15);
        await vi.runAllTimersAsync();
        vi.useRealTimers();

        expect(requested.at(-1)).toContain('filter[day]=2025-01-15');
        expect(decodeURIComponent(window.location.search)).toContain('filter[day]=2025-01-15');
        expect(JSON.parse(sessionStorage.getItem(BLOB_KEY)!).filters.day).toBe('2025-01-15');
    });

    it('restores date and daterange from the URL without shifting the day', async () => {
        window.history.replaceState(
            {},
            '',
            '/panel/dates?filter[day]=2025-01-15&filter[created_from]=2025-01-10&filter[created_to]=2025-01-12',
        );
        const wrapper = mountTable();
        await flushPromises();

        const { day } = (wrapper.vm as unknown as { activeFilters: { day: Date } }).activeFilters;
        expect(day).toBeInstanceOf(Date);
        expect(day.getDate()).toBe(15);
        expect(requested[0]).toContain('filter[created_from]=2025-01-10');
        expect(requested[0]).toContain('filter[created_to]=2025-01-12');
    });

    it('restores the session blob, including the ISO instants an older version stored', async () => {
        const iso = (day: number) => new Date(2025, 0, day).toISOString();
        seedBlob({ day: iso(15), created: ['2025-01-10', iso(12)] });

        mountTable();
        await flushPromises();

        expect(requested[0]).toContain('filter[day]=2025-01-15');
        expect(requested[0]).toContain('filter[created_from]=2025-01-10');
        expect(requested[0]).toContain('filter[created_to]=2025-01-12');
    });
});
