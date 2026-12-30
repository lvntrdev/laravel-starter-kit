import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { shallowRef } from 'vue';
import AvatarUpload from '../AvatarUpload.vue';

const reload = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({ router: { reload } }));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => path }));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => ({ confirmDelete: (accept: () => void) => accept() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

const props = { uploadUrl: '/avatar', deleteUrl: '/avatar', initials: 'DY' };

afterEach(() => {
    document.body.replaceChildren();
    vi.unstubAllGlobals();
    reload.mockClear();
});

describe('AvatarUpload', () => {
    it('keeps the standard card outside the edit dialog', () => {
        const wrapper = mount(AvatarUpload, {
            props,
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { SkCard: { template: '<section><slot name="content" /></section>' }, Button: true },
            },
        });
        expect(wrapper.get('section').text()).toContain('sk-avatar.title');
        expect(wrapper.find('.sk-avatar-trigger').exists()).toBe(false);
        wrapper.unmount();
    });

    it('keeps the last saved photo on a failed replacement and restores initials on deletion', async () => {
        const title = document.createElement('header');
        document.body.append(title);
        const fetch = vi.fn()
            .mockResolvedValueOnce(Response.json({ data: { avatar_url: '/saved.jpg' } }))
            .mockResolvedValueOnce(Response.json({ errors: { avatar: ['Invalid file'] } }, { status: 422 }))
            .mockResolvedValueOnce(new Response(null, { status: 204 }));
        vi.stubGlobal('fetch', fetch);
        const revoke = vi.fn();
        vi.stubGlobal('URL', class extends URL {
            static createObjectURL = () => 'blob:preview';
            static revokeObjectURL = revoke;
        });
        const wrapper = mount(AvatarUpload, {
            props: { ...props, inDialogHeader: true },
            global: {
                mocks: { $t: (key: string) => key },
                provide: { 'sk-dialog-title-group': shallowRef(title) },
                stubs: { Button: true },
            },
        });
        const input = title.querySelector('input')!;
        Object.defineProperty(input, 'files', { value: [new File(['photo'], 'photo.jpg')] });
        const select = async () => {
            input.dispatchEvent(new Event('change'));
            await flushPromises();
        };

        expect(title.querySelector('.sk-avatar-trigger')?.textContent).toBe('DY');
        await select();
        expect(fetch).toHaveBeenCalled();
        expect(title.querySelector('img')?.getAttribute('src')).toBe('/saved.jpg');
        await select();
        expect(title.querySelector('img')?.getAttribute('src')).toBe('/saved.jpg');
        expect(title.querySelector('[role="alert"]')?.textContent).toBe('Invalid file');
        expect(revoke).toHaveBeenCalledTimes(2);
        title.querySelector<HTMLButtonElement>('.sk-avatar-remove')!.click();
        await flushPromises();
        expect(fetch).toHaveBeenLastCalledWith('/avatar', expect.objectContaining({ method: 'DELETE' }));
        expect(title.querySelector('.sk-avatar-trigger')?.textContent).toBe('DY');
        expect(reload).toHaveBeenCalledTimes(2);
        wrapper.unmount();
        expect(title.childElementCount).toBe(0);
    });
});
