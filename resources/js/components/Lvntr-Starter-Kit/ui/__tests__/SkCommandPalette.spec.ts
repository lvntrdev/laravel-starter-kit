import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import type { CommandItem } from '@/composables/useCommandPalette';

const visit = vi.fn();

const { basePath } = vi.hoisted(() => ({ basePath: { value: '' } }));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => `${basePath.value}${path}` }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit: (...args: unknown[]) => visit(...args) } }));

import SkCommandPalette from '../SkCommandPalette.vue';
import { useCommandPalette } from '@/composables/useCommandPalette';

const action = vi.fn();

/** Answers GET /admin/search; a test replaces it to control the reply. */
const search = vi.fn<(url: string) => Promise<unknown>>();
const reply = (data: unknown) => Promise.resolve({ ok: true, status: 200, json: async () => ({ success: true, data }) });
const usersFound = (title: string) => [
    { key: 'users', label: 'Pages', items: [{ title, subtitle: 'a@b.co', url: '/users/7/edit', icon: 'pi pi-user' }] },
];

function items(): CommandItem[] {
    return [
        { id: 'users', label: 'Users', group: 'Pages', href: '/admin/users' },
        { id: 'roles', label: 'Roles', group: 'Pages', href: '/admin/roles' },
        { id: 'city', label: 'İstanbul Office', group: 'Settings', keywords: ['şube'], action },
    ];
}

const palette = useCommandPalette();
const mounted: Array<{ unmount: () => void }> = [];

async function openPalette(list: CommandItem[] = items()) {
    const wrapper = mount(SkCommandPalette, {
        props: { items: list },
        global: { plugins: [PrimeVue] },
        attachTo: document.body,
    });
    mounted.push(wrapper);
    palette.openPalette();
    await flushPromises();
    return wrapper;
}

// PrimeVue Dialog teleports to <body>; query the document, not the wrapper.
const input = () => document.body.querySelector('input[role="combobox"]') as HTMLInputElement;
const options = () => Array.from(document.body.querySelectorAll('[role="option"]')) as HTMLElement[];
const labels = () => options().map((o) => o.textContent?.trim());
const selected = () => options().findIndex((o) => o.getAttribute('aria-selected') === 'true');

async function type(value: string) {
    input().value = value;
    input().dispatchEvent(new Event('input', { bubbles: true }));
    await flushPromises();
}

async function key(k: string) {
    input().dispatchEvent(new KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true }));
    await flushPromises();
}

beforeEach(() => {
    visit.mockClear();
    action.mockClear();
    search.mockReset().mockImplementation(() => reply([]));
    vi.stubGlobal('fetch', search);
});

afterEach(() => {
    palette.closePalette();
    for (const w of mounted.splice(0)) w.unmount();
    document.body.innerHTML = '';
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('SkCommandPalette', () => {
    it('lists every item grouped, first option highlighted', async () => {
        await openPalette();
        expect(options()).toHaveLength(3);
        expect(selected()).toBe(0);
        expect(document.body.textContent).toContain('Pages');
        expect(document.body.textContent).toContain('Settings');
    });

    it('filters case- and diacritic-insensitively (İstanbul <-> istanbul)', async () => {
        await openPalette();

        await type('istanbul');
        expect(labels()).toEqual(['İstanbul Office']);

        await type('İSTANBUL');
        expect(labels()).toEqual(['İstanbul Office']);

        await type('sube');
        expect(labels()).toEqual(['İstanbul Office']);

        await type('rol');
        expect(labels()).toEqual(['Roles']);
    });

    it('ArrowDown / ArrowUp wrap around', async () => {
        await openPalette();

        await key('ArrowUp');
        expect(selected()).toBe(2);
        await key('ArrowDown');
        expect(selected()).toBe(0);
        await key('ArrowDown');
        expect(selected()).toBe(1);
    });

    it('Enter runs the action of the highlighted item and closes', async () => {
        await openPalette();
        await type('istanbul');
        await key('Enter');

        expect(action).toHaveBeenCalledTimes(1);
        expect(visit).not.toHaveBeenCalled();
        expect(palette.isOpen.value).toBe(false);
    });

    it('Enter visits the href when the item has no action', async () => {
        await openPalette();
        await key('ArrowDown');
        await key('Enter');

        expect(visit).toHaveBeenCalledWith('/admin/roles');
        expect(action).not.toHaveBeenCalled();
        expect(palette.isOpen.value).toBe(false);
    });

    it('visits inside the sub-path the app is deployed under', async () => {
        basePath.value = '/panel';
        await openPalette();
        await key('Enter');
        basePath.value = '';

        expect(visit).toHaveBeenCalledWith('/panel/admin/users');
    });

    it('Escape closes the palette', async () => {
        await openPalette();
        await key('Escape');
        expect(palette.isOpen.value).toBe(false);
    });

    it('shows the empty state and Enter does nothing when nothing matches', async () => {
        await openPalette();
        vi.useFakeTimers();
        await type('zzzz');
        expect(document.body.textContent).toContain('sk-command-palette.searching');
        await vi.advanceTimersByTimeAsync(300);

        expect(options()).toHaveLength(0);
        expect(document.body.textContent).toContain('sk-command-palette.empty');

        await key('Enter');
        expect(visit).not.toHaveBeenCalled();
        expect(action).not.toHaveBeenCalled();
        expect(palette.isOpen.value).toBe(true);
    });

    it('adds records from the backend after the local matches and opens them', async () => {
        await openPalette();
        vi.useFakeTimers();
        search.mockImplementation(() => reply(usersFound('Ayşe Roll')));

        await type('r');
        await vi.advanceTimersByTimeAsync(300);
        expect(search).not.toHaveBeenCalled();

        await type('ro');
        await type('rol');
        await vi.advanceTimersByTimeAsync(300);

        // One request for the final text; the record group keeps its own block
        // although a local group has the same heading.
        expect(search).toHaveBeenCalledTimes(1);
        expect(search.mock.calls[0][0]).toBe('/admin/search?q=rol');
        expect(options()).toHaveLength(2);
        expect(options()[1].textContent).toContain('Ayşe Roll');
        expect(options()[1].textContent).toContain('a@b.co');

        await key('ArrowDown');
        await key('Enter');
        expect(visit).toHaveBeenCalledWith('/users/7/edit');
    });

    it('drops an answer that belongs to an older text', async () => {
        await openPalette();
        vi.useFakeTimers();
        let answerFirst: (value: unknown) => void = () => {};
        search.mockImplementationOnce(() => new Promise((resolve) => (answerFirst = resolve)));

        await type('old');
        await vi.advanceTimersByTimeAsync(300);
        await type('zzzz');
        answerFirst(await reply(usersFound('Old Hit')));
        await vi.advanceTimersByTimeAsync(300);

        expect(document.body.textContent).not.toContain('Old Hit');
        expect(options()).toHaveLength(0);
    });

    it('keeps the local results when the record search fails', async () => {
        await openPalette();
        vi.useFakeTimers();
        search.mockImplementation(() => Promise.reject(new Error('offline')));

        await type('rol');
        await vi.advanceTimersByTimeAsync(300);

        expect(labels()).toEqual(['Roles']);
    });
});
