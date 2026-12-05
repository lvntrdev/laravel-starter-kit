import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';
import PrimeVue from 'primevue/config';

const unreadCount = ref(0);
const panelLoaded = vi.fn();
const panelToggle = vi.fn();

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, params?: Record<string, unknown>) =>
        params ? `${key}:${Object.values(params).join(',')}` : key,
}));
vi.mock('@/composables/useNotifications', () => ({
    useNotifications: () => ({ unreadCount }),
}));
// The real panel pulls in popover/list internals; the bell only needs its lifecycle.
vi.mock('../SkNotificationPanel.vue', () => {
    panelLoaded();
    return {
        __esModule: true,
        default: defineComponent({
            name: 'SkNotificationPanelStub',
            emits: ['show', 'hide'],
            setup(_props, { expose }) {
                expose({ toggle: panelToggle });
                return () => h('div', { 'data-test': 'panel' });
            },
        }),
    };
});

import SkNotificationBell from '../SkNotificationBell.vue';

function mountBell() {
    return mount(SkNotificationBell, { global: { plugins: [PrimeVue] }, attachTo: document.body });
}

beforeEach(() => {
    unreadCount.value = 0;
    panelLoaded.mockClear();
    panelToggle.mockClear();
});

describe('SkNotificationBell', () => {
    it('hides the badge at 0 and shows the count above 0', async () => {
        const wrapper = mountBell();
        expect(wrapper.find('.p-badge').exists()).toBe(false);

        unreadCount.value = 7;
        await flushPromises();
        expect(wrapper.find('.p-badge').text()).toBe('7');
        wrapper.unmount();
    });

    it('caps the badge at 99+', async () => {
        unreadCount.value = 99;
        const wrapper = mountBell();
        expect(wrapper.find('.p-badge').text()).toBe('99');

        unreadCount.value = 100;
        await flushPromises();
        expect(wrapper.find('.p-badge').text()).toBe('99+');
        wrapper.unmount();
    });

    it('carries the unread count in the accessible name', async () => {
        unreadCount.value = 3;
        const wrapper = mountBell();
        expect(wrapper.find('button').attributes('aria-label')).toContain('3');
        wrapper.unmount();
    });

    it('does not load or mount the panel before the first click, then opens it', async () => {
        const wrapper = mountBell();
        await flushPromises();
        expect(panelLoaded).not.toHaveBeenCalled();
        expect(wrapper.find('[data-test="panel"]').exists()).toBe(false);

        await wrapper.find('button').trigger('click');
        await flushPromises();

        expect(panelLoaded).toHaveBeenCalledTimes(1);
        expect(wrapper.find('[data-test="panel"]').exists()).toBe(true);
        expect(panelToggle).toHaveBeenCalledTimes(1);

        // Second click toggles the already-mounted panel; no second load.
        await wrapper.find('button').trigger('click');
        expect(panelToggle).toHaveBeenCalledTimes(2);
        expect(panelLoaded).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });
});
