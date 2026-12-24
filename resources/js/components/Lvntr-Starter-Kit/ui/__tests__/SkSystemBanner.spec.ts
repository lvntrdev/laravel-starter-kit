import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick, reactive } from 'vue';

const page = reactive<{ props: Record<string, unknown> }>({ props: {} });

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

import SkSystemBanner from '../SkSystemBanner.vue';

let wrapper: VueWrapper | undefined;

function setProps(banner: Record<string, unknown> | null, userId = '1'): void {
    page.props = {
        auth: { user: { id: userId } },
        systemBanner: banner && { version: 'v1', message: 'Maintenance at 02:00', severity: 'warn', dismissible: true, ...banner },
    };
}

/** A new mount per call, as the layout does on every page. */
async function openPage(): Promise<VueWrapper> {
    wrapper?.unmount();
    wrapper = mount(SkSystemBanner);
    await nextTick();
    return wrapper;
}

const shown = () => wrapper!.find('[data-test="system-banner"]').exists();

beforeEach(() => window.localStorage.clear());
afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    vi.restoreAllMocks();
});

describe('SkSystemBanner', () => {
    it('renders nothing without an announcement', async () => {
        setProps(null);
        await openPage();
        expect(shown()).toBe(false);

        page.props = {};
        await openPage();
        expect(shown()).toBe(false);
    });

    it('shows markup in the message as text', async () => {
        setProps({ message: '<img src=x onerror=alert(1)>' });
        await openPage();
        expect(wrapper!.find('img').exists()).toBe(false);
        expect(wrapper!.text()).toContain('<img src=x onerror=alert(1)>');
    });

    it('has no close button when it is fixed, even if it was closed before', async () => {
        window.localStorage.setItem('sk-system-banner-closed:1', 'v1');
        setProps({ dismissible: false });
        await openPage();
        expect(shown()).toBe(true);
        expect(wrapper!.find('[data-test="system-banner-close"]').exists()).toBe(false);
    });

    it('stays closed on the next page until the announcement changes', async () => {
        setProps({});
        await openPage();
        await wrapper!.find('[data-test="system-banner-close"]').trigger('click');
        expect(shown()).toBe(false);

        await openPage();
        expect(shown()).toBe(false);

        setProps({ version: 'v2' });
        await openPage();
        expect(shown()).toBe(true);
    });

    it('is not closed for another user of the same browser', async () => {
        setProps({});
        await openPage();
        await wrapper!.find('[data-test="system-banner-close"]').trigger('click');

        setProps({}, '2');
        await openPage();
        expect(shown()).toBe(true);

        // Closing it as the second user must not bring it back for the first.
        await wrapper!.find('[data-test="system-banner-close"]').trigger('click');
        setProps({});
        await openPage();
        expect(shown()).toBe(false);
    });

    it('follows a change of user without a new mount', async () => {
        window.localStorage.setItem('sk-system-banner-closed:1', 'v1');
        setProps({});
        await openPage();
        expect(shown()).toBe(false);

        setProps({}, '2');
        await nextTick();
        expect(shown()).toBe(true);

        setProps({});
        await nextTick();
        expect(shown()).toBe(false);
    });

    it('still shows and closes when storage is blocked', async () => {
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('blocked');
        });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('blocked');
        });
        setProps({});
        await openPage();
        expect(shown()).toBe(true);
        await wrapper!.find('[data-test="system-banner-close"]').trigger('click');
        expect(shown()).toBe(false);
    });
});
