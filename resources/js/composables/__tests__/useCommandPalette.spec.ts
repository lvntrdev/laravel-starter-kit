// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';

type Mod = typeof import('../useCommandPalette');
let useCommandPalette: Mod['useCommandPalette'];

function host(options: { shortcut?: boolean } = { shortcut: true }) {
    let api!: ReturnType<Mod['useCommandPalette']>;
    const wrapper = mount(
        defineComponent({
            setup() {
                api = useCommandPalette(options);
                return () => h('div');
            },
        }),
    );
    return { wrapper, api };
}

function press(init: KeyboardEventInit): KeyboardEvent {
    const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init });
    window.dispatchEvent(event);
    return event;
}

beforeEach(async () => {
    vi.resetModules();
    ({ useCommandPalette } = await import('../useCommandPalette'));
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('useCommandPalette', () => {
    it('toggles on Meta+K and Ctrl+K', () => {
        const { wrapper, api } = host();

        const first = press({ key: 'k', metaKey: true });
        expect(api.isOpen.value).toBe(true);
        expect(first.defaultPrevented).toBe(true);

        press({ key: 'k', ctrlKey: true });
        expect(api.isOpen.value).toBe(false);

        press({ key: 'K', ctrlKey: true });
        expect(api.isOpen.value).toBe(true);
        wrapper.unmount();
    });

    it('ignores a plain K and modified combos', () => {
        const { wrapper, api } = host();

        const plain = press({ key: 'k' });
        press({ key: 'k', ctrlKey: true, shiftKey: true });
        press({ key: 'k', ctrlKey: true, altKey: true });
        press({ key: 'j', ctrlKey: true });

        expect(api.isOpen.value).toBe(false);
        expect(plain.defaultPrevented).toBe(false);
        wrapper.unmount();
    });

    it('does not install the shortcut without { shortcut: true }', () => {
        const { wrapper, api } = host({});
        press({ key: 'k', metaKey: true });
        expect(api.isOpen.value).toBe(false);
        wrapper.unmount();
    });

    it('registers one keydown listener however many layouts mount, and removes it at the last unmount', () => {
        const add = vi.spyOn(window, 'addEventListener');
        const remove = vi.spyOn(window, 'removeEventListener');
        const keydownAdds = () => add.mock.calls.filter(([type]) => type === 'keydown').length;
        const keydownRemoves = () => remove.mock.calls.filter(([type]) => type === 'keydown').length;

        const a = host();
        const b = host();
        expect(keydownAdds()).toBe(1);

        // One keypress toggles once, not once per mounted layout.
        press({ key: 'k', metaKey: true });
        expect(a.api.isOpen.value).toBe(true);

        a.wrapper.unmount();
        expect(keydownRemoves()).toBe(0);
        b.wrapper.unmount();
        expect(keydownRemoves()).toBe(1);
    });

    it('open / close / toggle helpers drive the shared state', () => {
        const { wrapper, api } = host({});
        api.openPalette();
        expect(api.isOpen.value).toBe(true);
        api.closePalette();
        expect(api.isOpen.value).toBe(false);
        api.togglePalette();
        expect(api.isOpen.value).toBe(true);
        wrapper.unmount();
    });
});
