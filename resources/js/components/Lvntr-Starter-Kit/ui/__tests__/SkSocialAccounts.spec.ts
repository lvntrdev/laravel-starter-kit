// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import PrimeVue from 'primevue/config';

const get = vi.fn();
const post = vi.fn();
const destroy = vi.fn();
const confirmAction = vi.fn();
const fetchMock = vi.fn();
const assign = vi.fn();

const NAMES: Record<string, string> = {
    'sk-profile.linked_accounts_link_named': 'Link',
    'sk-profile.linked_accounts_unlink_named': 'Unlink',
};

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements?: Record<string, string>) =>
        NAMES[key] ? `${NAMES[key]} ${replacements?.provider}` : key,
}));
vi.mock('@/composables/useBasePath', () => ({
    withBasePath: (path: string) => (path.startsWith('/') ? `/panel${path}` : path),
}));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => ({ confirmAction }) }));
vi.mock('@/composables/useApi', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/composables/useApi')>()),
    useApi: () => ({ get, post, delete: destroy }),
}));
vi.mock('../../utils/datetime', () => ({ formatDate: (value: string) => value }));

const { ApiError } = await import('@/composables/useApi');
const { default: SkSocialAccounts } = await import('../SkSocialAccounts.vue');

const GOOGLE_URL = 'https://accounts.google.com/o/oauth2/auth?state=x';

const google = (overrides: Record<string, unknown> = {}) => ({
    provider: 'google',
    label: 'Google',
    icon: 'pi pi-google',
    linked: false,
    email: null,
    linked_at: null,
    last_used_at: null,
    ...overrides,
});

const linkedGoogle = google({ linked: true, email: 'ada@example.test', linked_at: '2026-12-01' });

const apiError = (status: number, message = `failed ${status}`) =>
    new ApiError(status, { success: false, status, message, data: null });

function answer(status: number, body?: unknown) {
    return new Response(body === undefined ? null : JSON.stringify(body), { status });
}

/** Fortify's status endpoint, then the answers of its confirm endpoint. */
function passwordConfirmed(confirmed: boolean, ...confirmAnswers: Response[]) {
    fetchMock.mockImplementation(async (_url: string, init: RequestInit) =>
        init.method === 'GET' ? answer(200, { confirmed }) : confirmAnswers.shift(),
    );
}

const DialogStub = defineComponent({
    props: { visible: Boolean },
    setup: (props, { slots }) => () => (props.visible ? h('div', { role: 'dialog' }, slots.default?.()) : null),
});

const PasswordStub = defineComponent({
    props: { modelValue: { type: String, default: '' } },
    emits: ['update:modelValue'],
    setup: (_props, { emit }) => () =>
        h('input', {
            type: 'password',
            onInput: (event: Event) => emit('update:modelValue', (event.target as HTMLInputElement).value),
        }),
});

let wrapper: VueWrapper;

async function mountAccounts() {
    wrapper = mount(SkSocialAccounts, {
        global: { plugins: [PrimeVue], stubs: { Dialog: DialogStub, Password: PasswordStub } },
    });
    await flushPromises();
}

const button = (name: string) => wrapper.find(`button[aria-label="${name}"]`);
const dialog = () => wrapper.find('[role="dialog"]');

async function press(name: string) {
    await button(name).trigger('click');
    await flushPromises();
}

async function submitPassword(value: string) {
    await dialog().find('input').setValue(value);
    await dialog().find('form').trigger('submit');
    await flushPromises();
}

describe('SkSocialAccounts', () => {
    beforeEach(() => {
        vi.resetAllMocks();
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('location', { origin: 'https://app.test', pathname: '/profile', assign });
        get.mockResolvedValue([google()]);
        post.mockResolvedValue({ url: GOOGLE_URL });
        destroy.mockResolvedValue(null);
        confirmAction.mockImplementation(({ onAccept }: { onAccept: () => void }) => onAccept());
        passwordConfirmed(true);
    });

    afterEach(() => {
        wrapper.unmount();
        vi.unstubAllGlobals();
    });

    it('leaves for the provider without asking a recently confirmed password again', async () => {
        await mountAccounts();
        await press('Link Google');

        expect(fetchMock.mock.calls[0][0]).toBe('/panel/user/confirmed-password-status');
        expect(post).toHaveBeenCalledWith('/auth/google/link');
        expect(assign).toHaveBeenCalledWith(GOOGLE_URL);
        expect(dialog().exists()).toBe(false);
    });

    it('locks the buttons while leaving and frees them when the browser restores the page', async () => {
        await mountAccounts();
        await press('Link Google');
        expect(button('Link Google').attributes('disabled')).toBeDefined();

        window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));
        await flushPromises();
        expect(button('Link Google').attributes('disabled')).toBeUndefined();
    });

    it('links only after the right password', async () => {
        passwordConfirmed(
            false,
            answer(422, { message: 'x', errors: { password: ['Wrong password.'] } }),
            answer(201),
        );
        await mountAccounts();
        await press('Link Google');
        expect(post).not.toHaveBeenCalled();

        await submitPassword('wrong');
        expect(dialog().text()).toContain('Wrong password.');
        expect(post).not.toHaveBeenCalled();

        await submitPassword('right');
        expect(JSON.parse(fetchMock.mock.lastCall?.[1].body)).toEqual({ password: 'right' });
        expect(dialog().exists()).toBe(false);
        expect(assign).toHaveBeenCalledWith(GOOGLE_URL);
    });

    it('asks for the password when the confirmation ran out before the request', async () => {
        post.mockRejectedValueOnce(apiError(423));
        await mountAccounts();
        await press('Link Google');

        expect(dialog().exists()).toBe(true);
        expect(assign).not.toHaveBeenCalled();
    });

    it('unlinks only after the user agrees, then shows the stored state', async () => {
        get.mockResolvedValueOnce([linkedGoogle]);
        confirmAction.mockImplementationOnce(() => undefined);
        await mountAccounts();
        expect(wrapper.text()).toContain('ada@example.test');

        await press('Unlink Google');
        expect(destroy).not.toHaveBeenCalled();

        await press('Unlink Google');
        expect(destroy).toHaveBeenCalledWith('/auth/google/link');
        expect(button('Link Google').exists()).toBe(true);
        expect(wrapper.text()).toContain('sk-profile.linked_accounts_unlinked');
    });

    it('reloads instead of claiming success when the link is already gone', async () => {
        get.mockResolvedValueOnce([linkedGoogle]);
        destroy.mockRejectedValueOnce(apiError(404));
        await mountAccounts();
        await press('Unlink Google');

        expect(button('Link Google').exists()).toBe(true);
        expect(wrapper.text()).toContain('sk-profile.linked_accounts_failed');
        expect(wrapper.text()).not.toContain('sk-profile.linked_accounts_unlinked');
    });

    it.each([
        [403, 'Not while impersonating.'],
        [419, 'sk-profile.linked_accounts_expired'],
        [429, 'sk-profile.linked_accounts_throttled'],
        [500, 'sk-profile.linked_accounts_failed'],
    ])('explains a %i answer', async (status, text) => {
        post.mockRejectedValueOnce(apiError(status, 'Not while impersonating.'));
        await mountAccounts();
        await press('Link Google');

        expect(wrapper.text()).toContain(text);
        expect(button('Link Google').attributes('disabled')).toBeUndefined();
    });

    it('offers a retry when the list cannot be loaded, and says when it is empty', async () => {
        get.mockReset().mockRejectedValueOnce(new Error('offline')).mockResolvedValue([]);
        await mountAccounts();
        expect(wrapper.text()).toContain('sk-profile.linked_accounts_load_error');

        await wrapper.find('button').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('sk-profile.linked_accounts_empty');
    });
});
