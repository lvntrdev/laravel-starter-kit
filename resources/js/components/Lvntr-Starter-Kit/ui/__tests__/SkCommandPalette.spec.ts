import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import type { CommandItem } from '@/composables/useCommandPalette';

const visit = vi.fn();

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit: (...args: unknown[]) => visit(...args) } }));

import SkCommandPalette from '../SkCommandPalette.vue';
import { useCommandPalette } from '@/composables/useCommandPalette';

const action = vi.fn();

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
});

afterEach(() => {
    palette.closePalette();
    for (const w of mounted.splice(0)) w.unmount();
    document.body.innerHTML = '';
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

    it('Escape closes the palette', async () => {
        await openPalette();
        await key('Escape');
        expect(palette.isOpen.value).toBe(false);
    });

    it('shows the empty state and Enter does nothing when nothing matches', async () => {
        await openPalette();
        await type('zzzz');

        expect(options()).toHaveLength(0);
        expect(document.body.textContent).toContain('sk-command-palette.empty');

        await key('Enter');
        expect(visit).not.toHaveBeenCalled();
        expect(action).not.toHaveBeenCalled();
        expect(palette.isOpen.value).toBe(true);
    });
});
