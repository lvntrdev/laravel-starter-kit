import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import ConfirmationService from 'primevue/confirmationservice';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const user = { id: 'self', first_name: 'Ada', last_name: 'Lovelace', email: 'ada@example.test' };
const page = reactive({ props: { auth: { user: { ...user } }, timezones: [], timezone: 'UTC' } });
const remember = vi.fn();
const get = vi.fn();
const put = vi.fn();

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    usePage: () => page,
}));

vi.mock('@inertiajs/core', async (importOriginal) => {
    const actual = await importOriginal<{ router: Record<string, unknown> }>();
    return { ...actual, router: { ...actual.router, on: () => () => {}, put, remember } };
});

vi.mock('@/composables/useApi', () => ({ useApi: () => ({ get }) }));
vi.mock('@/composables/useDefinition', () => ({ useDefinition: () => ({ load: vi.fn(), options: () => [] }) }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const { default: UserForm } = await import('@/pages/Admin/Users/components/UserForm.vue');
const { default: ProfileInfoTab } = await import('@/pages/Profile/components/ProfileInfoTab.vue');

const global = {
    plugins: [PrimeVue, ConfirmationService],
    mocks: { $t: (key: string) => key },
    stubs: { AvatarUpload: true, Select: true },
};

enableAutoUnmount(afterEach);
beforeEach(() => {
    page.props.auth.user = { ...user };
    get.mockReset().mockResolvedValue({ user });
    put.mockReset();
    remember.mockClear();
});

it('shows current password for a changed profile email and clears it when reverted or saved', async () => {
    const profile = mount(ProfileInfoTab, { global });
    const email = profile.get('#email');
    expect(profile.find('#current_password').exists()).toBe(false);

    await email.setValue('changed@example.test');
    const password = profile.get<HTMLInputElement>('#current_password');
    expect(password.attributes('autocomplete')).toBe('current-password');
    await password.setValue('synthetic-current-password');

    await email.setValue(user.email);
    expect(profile.find('#current_password').exists()).toBe(false);
    await email.setValue('changed@example.test');
    expect(profile.get<HTMLInputElement>('#current_password').element.value).toBe('');
    await profile.get('#current_password').setValue('synthetic-current-password');

    put.mockImplementation(async (_url, data, options) => {
        options.onStart({});
        page.props.auth.user.email = data.email;
        await options.onSuccess(page);
        options.onFinish({});
    });
    await profile.get('form').trigger('submit');
    await flushPromises();

    expect(put.mock.calls[0][1].current_password).toBe('synthetic-current-password');
    expect(remember).not.toHaveBeenCalled();
    await email.setValue('next@example.test');
    expect(profile.get<HTMLInputElement>('#current_password').element.value).toBe('');
});

it('shows current password for an admin editing their own credentials', async () => {
    const editor = mount(UserForm, { props: { userId: user.id, inDialog: true }, global });
    await flushPromises();
    expect(editor.find('#current_password').exists()).toBe(false);

    const toggle = editor.get('button[aria-expanded="false"]');
    await toggle.trigger('click');
    await editor.get('#password').setValue('synthetic-new-password');
    await editor.get('#current_password').setValue('synthetic-current-password');

    await toggle.trigger('click');
    expect(editor.find('#current_password').exists()).toBe(false);

    await editor.get('#email').setValue('changed@example.test');
    expect(editor.get<HTMLInputElement>('#current_password').element.value).toBe('');
});

it('keeps current password out of admin forms for another user or a new user', async () => {
    const editor = mount(UserForm, { props: { userId: 'other' }, global });
    const creator = mount(UserForm, { global });
    await flushPromises();

    for (const form of [editor, creator]) {
        await form.get('#email').setValue('changed@example.test');
        await form.get('#password').setValue('synthetic-new-password');
        expect(form.find('#current_password').exists()).toBe(false);
    }
});
