import { expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { ref } from 'vue';
import PrimeVue from 'primevue/config';

const load = vi.fn();

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key, getActiveLanguage: () => 'en' }));
vi.mock('@/composables/useNotifications', () => ({
    openNotificationUrl: vi.fn(),
    useNotifications: () => ({
        items: ref([]),
        unreadCount: ref(1),
        loading: ref(false),
        loadError: ref(false),
        hasMore: ref(false),
        load,
        loadMore: vi.fn(),
        markRead: vi.fn(),
        markAllRead: vi.fn(),
    }),
}));

import SkNotificationBell from '../SkNotificationBell.vue';

// Real panel and real Popover: SkNotificationBell.spec.ts stubs both, so it
// cannot see whether the popover actually opens.
it('opens and loads the list on the very first click', async () => {
    // Browser APIs Popover uses once it opens; jsdom has neither.
    vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    const wrapper = mount(SkNotificationBell, {
        global: { plugins: [PrimeVue], stubs: { transition: false } },
        attachTo: document.body,
    });

    await wrapper.find('button').trigger('click');
    await vi.waitFor(() => expect(document.querySelector('.p-popover')).not.toBeNull(), {
        // The panel is loaded on demand, which is slow on a busy machine.
        timeout: 4000,
    });
    await flushPromises();

    expect(load).toHaveBeenCalledExactlyOnceWith(1);
    expect(wrapper.find('button').attributes('aria-expanded')).toBe('true');
    wrapper.unmount();
    vi.unstubAllGlobals();
});
