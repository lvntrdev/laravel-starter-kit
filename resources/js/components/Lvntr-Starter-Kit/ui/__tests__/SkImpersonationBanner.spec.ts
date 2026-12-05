import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { reactive } from 'vue';
import PrimeVue from 'primevue/config';

const page = reactive<{ props: Record<string, unknown> }>({ props: {} });
const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    router: { post: (...args: unknown[]) => post(...args) },
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, params?: Record<string, unknown>) =>
        params ? `${key}:${Object.values(params).join(',')}` : key,
}));

import SkImpersonationBanner from '../SkImpersonationBanner.vue';

function setProps(active: boolean): void {
    page.props = {
        auth: { user: { id: '2', full_name: 'Jane Target' } },
        impersonation: {
            enabled: true,
            can_start: false,
            active,
            impersonator: active ? { id: '1', name: 'Ada Admin' } : null,
            started_at: null,
        },
    };
}

function mountBanner() {
    return mount(SkImpersonationBanner, { global: { plugins: [PrimeVue] }, attachTo: document.body });
}

beforeEach(() => {
    post.mockClear();
});

afterEach(() => {
    document.body.innerHTML = '';
});

describe('SkImpersonationBanner', () => {
    it('renders nothing when the session is not impersonating', () => {
        setProps(false);
        const wrapper = mountBanner();
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('renders nothing when the shared prop is absent', () => {
        page.props = { auth: { user: null } };
        const wrapper = mountBanner();
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('shows the target and the impersonator names while active', () => {
        setProps(true);
        const wrapper = mountBanner();
        expect(wrapper.find('[role="alert"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="impersonation-message"]').text()).toContain('Jane Target');
        expect(wrapper.find('[data-test="impersonation-leave"]').text()).toContain('Ada Admin');
        wrapper.unmount();
    });

    it('posts to the leave URL once, even on a double click', async () => {
        setProps(true);
        const wrapper = mountBanner();
        const button = wrapper.find('[data-test="impersonation-leave"]');
        await button.trigger('click');
        await button.trigger('click');
        await flushPromises();

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/impersonation/leave');
        wrapper.unmount();
    });

    it('removes the height variable on unmount', () => {
        setProps(true);
        document.documentElement.style.setProperty('--sk-impersonation-h', '40px');
        const wrapper = mountBanner();
        wrapper.unmount();
        expect(document.documentElement.style.getPropertyValue('--sk-impersonation-h')).toBe('');
    });
});
