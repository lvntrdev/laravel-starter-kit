import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { describe, expect, it, vi } from 'vitest';

/** One modal for three kinds of secret: each kind keeps its own texts. */

vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const { default: OneTimeSecretModal } = await import('../OneTimeSecretModal.vue');

const mountModal = (props: { type?: 'secret' | 'token' | 'webhook' }) =>
    mount(OneTimeSecretModal, {
        props: { secret: 'the-secret', ...props },
        global: { plugins: [PrimeVue], mocks: { $t: (key: string) => key } },
    });

describe('OneTimeSecretModal', () => {
    it.each([
        [{}, 'sk-api-clients.secret_modal'],
        [{ type: 'secret' as const }, 'sk-api-clients.secret_modal'],
        [{ type: 'token' as const }, 'sk-api-tokens.token_modal'],
        [{ type: 'webhook' as const }, 'sk-webhooks.secret_modal'],
    ])('takes the texts of %o from %s', (props, prefix) => {
        const wrapper = mountModal(props);

        expect(wrapper.find('code').text()).toBe('the-secret');
        expect(wrapper.find('p').text()).toBe(`${prefix}.description`);
        expect(wrapper.findAll('button').map((button) => button.attributes('aria-label')).sort()).toEqual([
            `${prefix}.confirm`,
            `${prefix}.copy`,
            `${prefix}.copy`,
        ]);
    });
});
