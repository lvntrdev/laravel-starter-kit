import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { reactive } from 'vue';

const page = reactive<{ props: Record<string, unknown> }>({ props: {} });

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

import TurnstileWidget from '../TurnstileWidget.vue';

type Win = Window & { grecaptcha?: unknown; turnstile?: unknown };

function setProps(provider?: 'turnstile' | 'recaptcha'): void {
    page.props = {
        turnstile: { enabled: true, site_key: 'site-key-123' },
        ...(provider ? { captchaProvider: provider } : {}),
    };
}

function mountWidget() {
    return mount(TurnstileWidget, { props: { modelValue: '' }, attachTo: document.body });
}

function mockGrecaptcha(widgetId = 0) {
    const grecaptcha = { render: vi.fn(() => widgetId), reset: vi.fn() };
    (window as Win).grecaptcha = grecaptcha;
    return grecaptcha;
}

afterEach(() => {
    delete (window as Win).grecaptcha;
    delete (window as Win).turnstile;
    document.head.innerHTML = '';
    document.body.innerHTML = '';
});

describe('TurnstileWidget', () => {
    it('renders Google reCAPTCHA with the shared site key when the provider is recaptcha', async () => {
        setProps('recaptcha');
        const grecaptcha = mockGrecaptcha();
        const wrapper = mountWidget();
        await flushPromises();

        expect(grecaptcha.render).toHaveBeenCalledTimes(1);
        const [el, params] = grecaptcha.render.mock.calls[0] as unknown as [HTMLElement, Record<string, unknown>];
        expect(el).toBeInstanceOf(HTMLElement);
        expect(params.sitekey).toBe('site-key-123');
        expect(typeof params['expired-callback']).toBe('function');
        expect(typeof params['error-callback']).toBe('function');
        wrapper.unmount();
    });

    it('emits the token from the reCAPTCHA callback', async () => {
        setProps('recaptcha');
        const grecaptcha = mockGrecaptcha();
        const wrapper = mountWidget();
        await flushPromises();

        const params = (grecaptcha.render.mock.calls[0] as unknown as [HTMLElement, Record<string, unknown>])[1];
        (params.callback as (token: string) => void)('g-token');
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['g-token']);
        wrapper.unmount();
    });

    it('resets the first reCAPTCHA widget even though its id is 0', async () => {
        setProps('recaptcha');
        const grecaptcha = mockGrecaptcha(0);
        const wrapper = mountWidget();
        await flushPromises();

        (wrapper.vm as unknown as { reset: () => void }).reset();
        expect(grecaptcha.reset).toHaveBeenCalledWith(0);
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['']);
        wrapper.unmount();
    });

    it('shows the load-failed message when the reCAPTCHA error callback fires', async () => {
        setProps('recaptcha');
        const grecaptcha = mockGrecaptcha();
        const wrapper = mountWidget();
        await flushPromises();

        const params = (grecaptcha.render.mock.calls[0] as unknown as [HTMLElement, Record<string, unknown>])[1];
        (params['error-callback'] as () => void)();
        await flushPromises();
        expect(wrapper.find('[role="alert"]').text()).toBe('sk-auth.turnstile.load_failed');
        wrapper.unmount();
    });

    it('uses the Turnstile renderer when the provider prop is absent', async () => {
        setProps();
        const grecaptcha = mockGrecaptcha();
        const turnstile = {
            render: vi.fn(() => 'ts-widget'),
            reset: vi.fn(),
            remove: vi.fn(),
            getResponse: vi.fn(),
        };
        (window as Win).turnstile = turnstile;
        const wrapper = mountWidget();
        await flushPromises();

        expect(turnstile.render).toHaveBeenCalledTimes(1);
        const params = (turnstile.render.mock.calls[0] as unknown as [HTMLElement, Record<string, unknown>])[1];
        expect(params.sitekey).toBe('site-key-123');
        expect(grecaptcha.render).not.toHaveBeenCalled();

        wrapper.unmount();
        expect(turnstile.remove).toHaveBeenCalledWith('ts-widget');
    });
});
