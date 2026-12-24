import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';

const routerVisit = vi.fn();
const items = ref<unknown[]>([]);

vi.mock('@inertiajs/vue3', () => ({
    // Behind a prefix-stripping proxy Laravel reports no base path.
    usePage: () => ({ url: '/users', props: { basePath: '' } }),
    router: { visit: routerVisit },
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key, getActiveLanguage: () => 'en' }));
vi.mock('@/composables/useNotifications', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/composables/useNotifications')>()),
    useNotifications: () => ({
        items,
        unreadCount: ref(0),
        loading: ref(false),
        loadError: ref(false),
        hasMore: ref(false),
        load: vi.fn(),
        loadMore: vi.fn(),
        markRead: vi.fn(),
        markAllRead: vi.fn(),
    }),
}));
vi.mock('primevue/popover', () => ({
    default: defineComponent({
        setup(_props, { slots, expose }) {
            expose({ hide: () => {}, toggle: () => {} });
            return () => h('div', slots.default?.());
        },
    }),
}));

const { default: SkNotificationPanel } = await import('../SkNotificationPanel.vue');

async function follow(url: string, extra: Record<string, unknown> = {}): Promise<void> {
    items.value = [{ id: '1', read_at: '2025-01-01', created_at: null, data: { title: 'Invoice', body: '', icon: 'pi', url, ...extra } }];
    const wrapper = mount(SkNotificationPanel, {
        global: { mocks: { $t: (key: string) => key }, stubs: { Button: true } },
    });
    await wrapper.findAll('button').find((button) => button.text().includes('Invoice'))!.trigger('click');
    await flushPromises();
    wrapper.unmount();
}

describe('SkNotificationPanel — deploy sub-path', () => {
    beforeEach(() => {
        routerVisit.mockClear();
        window.history.replaceState({}, '', '/panel/users');
    });

    it('adds the prefix a proxy stripped, once', async () => {
        await follow('/invoices/1?x=1#top');
        expect(routerVisit).toHaveBeenLastCalledWith('/panel/invoices/1?x=1#top');

        await follow(`${window.location.origin}/panel/invoices/1`);
        expect(routerVisit).toHaveBeenLastCalledWith('/panel/invoices/1');
    });
});

describe('SkNotificationPanel — file link', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('downloads the file instead of visiting the link', async () => {
        const assign = vi.fn();
        routerVisit.mockClear();
        vi.stubGlobal('location', { origin: 'https://app.test', pathname: '/users', assign });

        await follow('/datatable-exports/users/1', { download: true });

        expect(assign).toHaveBeenCalledExactlyOnceWith('/datatable-exports/users/1');
        expect(routerVisit).not.toHaveBeenCalled();
    });
});
