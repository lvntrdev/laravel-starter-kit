import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';

/** The social login sub-tab, driven through SecurityTab's footer as in the page. */

const put = vi.fn();
const page: { url: string; props: Record<string, unknown> } = { url: '/settings', props: {} };

vi.mock('@inertiajs/core', async (importOriginal) => {
    const actual = await importOriginal<Record<string, unknown>>();

    return {
        ...actual,
        router: { ...(actual.router as Record<string, unknown>), put, on: () => () => {} },
    };
});
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => page,
}));
vi.mock('@/composables/useCan', () => ({ useCan: () => ({ can: () => true, hasRole: () => true }) }));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => ({ confirmAction: vi.fn() }) }));
vi.mock('@/composables/useApi', () => ({ useApi: () => ({ get: vi.fn() }) }));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const { default: SecurityTab } = await import('../SecurityTab.vue');

window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
})) as unknown as typeof window.matchMedia;

const provider = (key: string, label: string, stored: Record<string, unknown> = {}) => ({
    key,
    label,
    enabled: false,
    client_id: null,
    client_secret_is_set: false,
    callback_url: `https://app.test/auth/${key}/callback`,
    ...stored,
});

const settings = {
    supported: true,
    microsoft_tenant: null,
    providers: [
        provider('google', 'Google', { enabled: true, client_id: 'google-id', client_secret_is_set: true }),
        provider('github', 'GitHub', { client_id: 'github-id', client_secret_is_set: true }),
        provider('microsoft', 'Microsoft'),
    ],
};

let wrapper: VueWrapper;

async function mountTab(socialLoginSettings: typeof settings = settings) {
    wrapper = mount(SecurityTab, {
        props: {
            authSettings: {} as never,
            turnstileSettings: { enabled: false, provider: 'turnstile' } as never,
            socialLoginSettings,
        },
        global: { plugins: [PrimeVue], mocks: { $t: (key: string) => key } },
    });
    await wrapper.findAll('[role="tab"]')[3].trigger('click');
    await flushPromises();
}

const saveButton = () => wrapper.find('button[aria-label="sk-button.update"]');

/** The server accepted the last save. */
async function succeed(): Promise<void> {
    const { onSuccess, onFinish } = put.mock.calls[0][2];
    await onSuccess?.({ props: {} });
    onFinish?.({});
    await flushPromises();
}

describe('SocialLoginForm', () => {
    beforeEach(() => {
        put.mockReset();
        put.mockImplementation((_url, _data, options) => options.onStart?.({}));
        page.props = {};
    });

    afterEach(() => wrapper.unmount());

    it('opens only the fields of a provider that is switched on', async () => {
        await mountTab();

        expect((wrapper.find('#google_callback_url').element as HTMLInputElement).value).toBe(
            'https://app.test/auth/google/callback',
        );
        expect(wrapper.find('#google_client_secret').attributes('placeholder')).toBe('••••••••');
        expect(wrapper.find('#github_client_id').exists()).toBe(false);
        expect(wrapper.find('#microsoft_tenant').exists()).toBe(false);
    });

    it('saves every provider from the card footer, hidden ones included', async () => {
        await mountTab();
        expect(saveButton().attributes('disabled')).toBeDefined();

        await wrapper.find('#google_client_id').setValue('new-id');
        await flushPromises();
        await saveButton().trigger('click');

        expect(put.mock.calls[0][0]).toBe('/settings/social-login');
        expect(put.mock.calls[0][1]).toEqual({
            google_enabled: true,
            google_client_id: 'new-id',
            google_client_secret: '',
            github_enabled: false,
            github_client_id: 'github-id',
            github_client_secret: '',
            microsoft_enabled: false,
            microsoft_client_id: '',
            microsoft_client_secret: '',
            microsoft_tenant: '',
        });
    });

    it('empties a saved secret, so the next save does not send it again', async () => {
        await mountTab();
        await wrapper.find('#google_client_secret').setValue('typed-secret');
        await flushPromises();
        await saveButton().trigger('click');
        expect(put.mock.calls[0][1].google_client_secret).toBe('typed-secret');

        await succeed();

        expect((wrapper.find('#google_client_secret').element as HTMLInputElement).value).toBe('');
        expect(saveButton().attributes('disabled')).toBeDefined();
    });

    it('keeps what was typed while the save was running', async () => {
        await mountTab();
        await wrapper.find('#google_client_id').setValue('first');
        await wrapper.find('#google_client_secret').setValue('typed-secret');
        await flushPromises();
        await saveButton().trigger('click');
        await wrapper.find('#google_client_id').setValue('second');

        await succeed();

        expect((wrapper.find('#google_client_id').element as HTMLInputElement).value).toBe('second');
        // The secret itself was saved, so the next save must not repeat it.
        expect((wrapper.find('#google_client_secret').element as HTMLInputElement).value).toBe('');
    });

    it('opens a switched-off provider whose field the server refused', async () => {
        page.props = { errors: { microsoft_tenant: 'Invalid tenant.' } };
        await mountTab();

        expect(wrapper.find('#microsoft_tenant').exists()).toBe(true);
        expect(wrapper.find('#github_client_id').exists()).toBe(false);
    });

    it('shows only the install command while the package is missing', async () => {
        await mountTab({ ...settings, supported: false });

        expect(wrapper.text()).toContain('composer require laravel/socialite');
        expect(wrapper.find('#google_enabled').exists()).toBe(false);
        expect(saveButton().attributes('disabled')).toBeDefined();
    });
});
