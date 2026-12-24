// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';

const page: { url: string; props: Record<string, unknown> } = { url: '/login', props: {} };

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements?: Record<string, string>) =>
        key === 'sk-auth.social_login.continue_with' ? `Continue with ${replacements?.provider}` : key,
}));

const { default: SkSocialLogin } = await import('../SkSocialLogin.vue');

const mountButtons = () => mount(SkSocialLogin, { global: { plugins: [PrimeVue] } });

describe('SkSocialLogin', () => {
    beforeEach(() => {
        page.props = {};
    });

    it('renders one plain link per provider, under the deploy sub-path', () => {
        page.props = {
            basePath: '/panel',
            socialLogin: {
                pending: null,
                providers: [
                    { key: 'google', label: 'Google', icon: 'pi pi-google', url: '/auth/google/redirect' },
                    { key: 'github', label: 'GitHub', icon: 'pi pi-github', url: 'https://app.test/auth/github/redirect' },
                ],
            },
        };

        const links = mountButtons().findAll('a');

        expect(links.map((link) => link.attributes('aria-label'))).toEqual([
            'Continue with Google',
            'Continue with GitHub',
        ]);
        expect(links.map((link) => link.attributes('href'))).toEqual([
            '/panel/auth/google/redirect',
            'https://app.test/auth/github/redirect',
        ]);
    });

    it.each([
        ['no provider is switched on', { socialLogin: { providers: [], pending: null } }],
        ['the server does not share the prop', {}],
    ])('renders nothing when %s', (_case, props) => {
        page.props = props;

        expect(mountButtons().html()).toBe('<!--v-if-->');
    });
});
