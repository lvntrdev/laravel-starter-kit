import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';

/** Settings the server takes only from a system_admin are locked for everyone else. */

const role = { name: 'system_admin' };

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => ({ url: '/settings', props: {} }),
}));
vi.mock('@/composables/useCan', () => ({
    useCan: () => ({ can: () => true, hasRole: (name: string) => name === role.name }),
}));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => ({ confirmAction: vi.fn() }) }));
vi.mock('@/composables/useApi', () => ({ useApi: () => ({ get: vi.fn() }) }));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const { default: MailTab } = await import('../MailTab.vue');
const { default: SecurityTab } = await import('../SecurityTab.vue');

window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
})) as unknown as typeof window.matchMedia;

let wrapper: VueWrapper;

const global = { plugins: [PrimeVue], mocks: { $t: (key: string) => key } };

async function mountMail(): Promise<void> {
    wrapper = mount(MailTab, { props: { settings: { mailer: 'smtp', host: 'smtp.test' } as never }, global });
    await flushPromises();
}

async function mountSecurity(twoFactor: boolean): Promise<void> {
    wrapper = mount(SecurityTab, {
        props: {
            authSettings: { two_factor: twoFactor, registration: true } as never,
            turnstileSettings: { enabled: false, provider: 'turnstile' } as never,
            socialLoginSettings: { supported: true, microsoft_tenant: null, providers: [] } as never,
        },
        global,
    });
    await flushPromises();
}

const disabledSwitches = () => wrapper.findAll('input[role="switch"]').filter((input) => input.element.hasAttribute('disabled'));

afterEach(() => {
    wrapper.unmount();
    role.name = 'system_admin';
});

describe('settings for system_admin only', () => {
    it('locks the mail form but not the test mail', async () => {
        role.name = 'admin';
        await mountMail();

        expect(wrapper.text()).toContain('sk-setting.mail.system_admin_only');
        const [mail, testMail] = wrapper.findAllComponents({ name: 'SkForm' });
        expect((mail.element as HTMLElement).closest('[inert="true"]')).not.toBeNull();
        expect(mail.findAll('button[type="submit"]')).toHaveLength(0);
        expect((testMail.element as HTMLElement).closest('[inert="true"]')).toBeNull();
    });

    it('leaves the mail form open to a system_admin', async () => {
        await mountMail();

        expect(wrapper.text()).not.toContain('sk-setting.mail.system_admin_only');
        expect(wrapper.find('[inert="true"]').exists()).toBe(false);
    });

    it.each([
        ['admin', true, 1],
        ['admin', false, 0],
        ['system_admin', true, 0],
    ])('two-factor switch for %s while it is on=%s', async (name, on, locked) => {
        role.name = name;
        await mountSecurity(on);

        expect(disabledSwitches()).toHaveLength(locked);
    });
});
