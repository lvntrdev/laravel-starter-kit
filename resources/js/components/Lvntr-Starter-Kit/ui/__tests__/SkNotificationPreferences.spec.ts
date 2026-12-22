import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';

const get = vi.fn();
const put = vi.fn();

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@/composables/useApi', () => ({ useApi: () => ({ get, put }) }));
vi.mock('primevue/toggleswitch', () => ({
    default: defineComponent({
        props: { modelValue: Boolean, disabled: Boolean },
        emits: ['update:modelValue'],
        setup: (props, { emit }) => () =>
            h('input', {
                type: 'checkbox',
                checked: props.modelValue,
                disabled: props.disabled,
                onChange: () => emit('update:modelValue', !props.modelValue),
            }),
    }),
}));

const { default: SkNotificationPreferences } = await import('../SkNotificationPreferences.vue');

async function mountMatrix() {
    const wrapper = mount(SkNotificationPreferences, { global: { stubs: { Button: true } } });
    await flushPromises();
    return wrapper;
}

const checked = (wrapper: Awaited<ReturnType<typeof mountMatrix>>, index: number) =>
    (wrapper.findAll('input')[index].element as HTMLInputElement).checked;

describe('SkNotificationPreferences', () => {
    beforeEach(() => {
        get.mockReset().mockResolvedValue([
            { key: 'orders', label: 'Orders', description: null, channels: { database: true, mail: false } },
            { key: 'reports', label: 'Reports', description: null, channels: { mail: true } },
        ]);
        put.mockReset().mockResolvedValue([]);
    });

    it('offers a switch only for the channels a type registers, and saves just the one changed', async () => {
        const wrapper = await mountMatrix();
        expect(wrapper.findAll('input')).toHaveLength(3);

        await wrapper.findAll('input')[1].trigger('change');
        await flushPromises();

        expect(put).toHaveBeenCalledWith('/notifications/preferences', { preferences: { orders: { mail: true } } });
        expect(checked(wrapper, 1)).toBe(true);
    });

    it('puts the switch back when saving fails', async () => {
        put.mockRejectedValueOnce(new Error('500'));
        const wrapper = await mountMatrix();

        await wrapper.findAll('input')[0].trigger('change');
        await flushPromises();

        expect(checked(wrapper, 0)).toBe(true);
    });
});
