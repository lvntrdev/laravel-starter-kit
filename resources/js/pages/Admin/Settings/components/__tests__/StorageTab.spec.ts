import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent } from 'vue';
import PrimeVue from 'primevue/config';

/**
 * Leave guard of the storage tab: every provider SkForm stays mounted, so a
 * hidden dirty form must not prompt (and cancel) a sibling's save or a disk
 * activation — both PUT the storage endpoint and keep the page. Navigating
 * elsewhere still prompts, once.
 */

type BeforeHandler = (event: { detail: { visit: { url: URL; method: string } } }) => boolean | void;

const beforeHandlers: BeforeHandler[] = [];

vi.mock('@inertiajs/core', async (importOriginal) => {
    const actual = await importOriginal<Record<string, unknown>>();
    const visit = async () => {};

    return {
        ...actual,
        router: {
            ...(actual.router as Record<string, unknown>),
            get: visit,
            post: visit,
            put: visit,
            patch: visit,
            delete: visit,
            reload: visit,
            on: (name: string, handler: BeforeHandler) => {
                if (name !== 'before') return () => {};
                beforeHandlers.push(handler);
                return () => beforeHandlers.splice(beforeHandlers.indexOf(handler), 1);
            },
        },
    };
});
const role = { name: 'system_admin' };
const confirmRun = vi.fn(async (task: () => unknown) => {
    await task();
    return true;
});

vi.mock('@/composables/useCan', () => ({
    useCan: () => ({ can: () => false, hasRole: (name: string) => name === role.name }),
}));
vi.mock('@/composables/useApi', () => ({
    ApiError: class ApiError extends Error {},
    useApi: () => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('@lvntr/components/ui/SkPasswordConfirm.vue', () => ({
    default: defineComponent({
        setup(_, { expose }) {
            expose({ run: confirmRun });
            return () => null;
        },
    }),
}));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('primevue/usetoast', () => ({
    useToast: () => ({ add: vi.fn() }),
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

const { default: StorageTab } = await import('../StorageTab.vue');
const { default: adminSettings } = await import('@/routes/settings');

// jsdom has no matchMedia; PrimeVue components bind media listeners on mount.
window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    onchange: null,
    addEventListener: () => {},
    removeEventListener: () => {},
    addListener: () => {},
    removeListener: () => {},
    dispatchEvent: () => false,
})) as unknown as typeof window.matchMedia;

const settings = {
    media_disk: 'local',
    ...Object.fromEntries(
        ['spaces', 'aws', 'hetzner', 'r2'].flatMap((prefix) => [
            [`${prefix}_key`, null],
            [`${prefix}_secret`, null],
            [`${prefix}_secret_is_set`, false],
            [`${prefix}_region`, null],
            [`${prefix}_bucket`, null],
            [`${prefix}_endpoint`, null],
            [`${prefix}_url`, null],
        ]),
    ),
};

function fire(url: string, method: string): boolean {
    const event = { detail: { visit: { url: new URL(url, window.location.origin), method } } };

    return beforeHandlers.map((handler) => handler(event)).every((result) => result !== false);
}

const confirm = vi.fn(() => false);
let wrapper: ReturnType<typeof mount> | undefined;

beforeEach(() => {
    role.name = 'system_admin';
    confirmRun.mockClear();
    confirm.mockClear();
    window.confirm = confirm;
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
});

async function mountTab(overrides: Record<string, unknown> = {}) {
    wrapper = mount(StorageTab, {
        props: { settings: { ...settings, ...overrides } as never },
        global: {
            plugins: [PrimeVue],
            mocks: { $t: (key: string) => key },
            stubs: { SkFormInput: true, StorageMigrationCard: defineComponent({ template: '<div />' }) },
        },
    });
    await flushPromises();
}

async function mountWithDirtyHiddenForm() {
    await mountTab();

    // The R2 form is not the visible provider tab (DO is first).
    const forms = wrapper!.findAllComponents({ name: 'SkForm' });
    const r2 = forms.find((form) => 'r2_bucket' in ((form.vm as unknown as { currentValues: Record<string, unknown> }).currentValues ?? {}));
    (r2!.vm as unknown as { setValue: (key: string, value: unknown) => void }).setValue('r2_bucket', 'typed-but-unsaved');
    await flushPromises();

    expect((r2!.vm as unknown as { isDirty: boolean }).isDirty).toBe(true);
}

it('uses the shared choice cards without activating a disk when switching modes', async () => {
    await mountTab();

    const choices = wrapper!.get('.sk-fb .sk-fb__choices[aria-labelledby="storage-mode-label"]');
    const buttons = choices.findAll('button');
    expect(buttons).toHaveLength(2);
    expect(choices.findAll('.p-togglebutton-label')).toHaveLength(2);
    expect(buttons[0].attributes('aria-pressed')).toBe('true');

    await buttons[1].trigger('click');
    expect(buttons[0].attributes('aria-pressed')).toBe('false');
    expect(buttons[1].attributes('aria-pressed')).toBe('true');
    await buttons[1].trigger('click');
    expect(buttons[1].attributes('aria-pressed')).toBe('true');
    expect(confirmRun).not.toHaveBeenCalled();
});

describe('StorageTab — leave guard', () => {
    it('lets a provider save or an activation through while another provider form is dirty', async () => {
        await mountWithDirtyHiddenForm();

        expect(fire(adminSettings.update.storage.url(), 'put')).toBe(true);
        expect(confirm).not.toHaveBeenCalled();
    });

    it('prompts once when leaving the page with a dirty provider form, and cancels on decline', async () => {
        await mountWithDirtyHiddenForm();

        expect(fire('/admin/users', 'get')).toBe(false);
        expect(confirm).toHaveBeenCalledTimes(1);
    });

    it('does not prompt when no provider form is dirty', async () => {
        await mountTab();

        expect(fire('/admin/users', 'get')).toBe(true);
        expect(confirm).not.toHaveBeenCalled();
    });
});

describe('StorageTab — activation button', () => {
    const full = (prefix: string, fields: string[]) => ({
        [`${prefix}_secret_is_set`]: true,
        ...Object.fromEntries(fields.map((field) => [`${prefix}_${field}`, 'x'])),
    });
    // Same lists as StorageDisks::requiredFields().
    const required: Array<[string, string, string[]]> = [
        ['do', 'spaces', ['bucket', 'key', 'region', 'endpoint']],
        ['hetzner', 'hetzner', ['bucket', 'key', 'region', 'endpoint']],
        ['r2', 'r2', ['bucket', 'key', 'endpoint']],
        ['s3', 'aws', ['bucket', 'key', 'region']],
    ];

    it.each(required)('%s can be activated only with every field the server requires', async (disk, prefix, fields) => {
        const complete = full(prefix, fields);
        await mountTab(complete);
        const button = () => wrapper!.get(`#storage-provider-panel-${disk} .sk-fb__secrow-control button`);

        // Flip to cloud mode: the provider panels are not rendered for a local disk.
        (wrapper!.vm as unknown as { mode: string }).mode = 'cloud';
        await flushPromises();
        expect(button().attributes('disabled')).toBeUndefined();

        for (const missing of [...fields.map((field) => ({ [`${prefix}_${field}`]: null })), { [`${prefix}_secret_is_set`]: false }]) {
            await wrapper!.setProps({ settings: { ...settings, ...complete, ...missing } as never });
            expect(button().attributes('disabled')).toBeDefined();
        }
    });
});

describe('StorageTab — who may change a provider', () => {
    const saveButton = () => wrapper!.findAll('button').find((button) => button.text() === 'sk-button.update');

    async function openCloud(): Promise<void> {
        (wrapper!.vm as unknown as { mode: string }).mode = 'cloud';
        await flushPromises();
    }

    it('saves a provider only through the password confirmation', async () => {
        await mountTab();
        await openCloud();
        const form = wrapper!.findComponent({ name: 'SkForm' }).vm as unknown as {
            setValue: (key: string, value: unknown) => void;
        };
        form.setValue('spaces_bucket', 'files');
        await flushPromises();

        await saveButton()!.trigger('click');

        expect(confirmRun).toHaveBeenCalledTimes(1);
    });

    it('locks the provider forms for anyone but a system administrator', async () => {
        role.name = 'admin';
        await mountTab();
        await openCloud();

        expect(saveButton()).toBeUndefined();
        expect(wrapper!.text()).toContain('sk-setting.storage.system_admin_only');
        for (const form of wrapper!.findAllComponents({ name: 'SkForm' })) {
            expect((form.element as HTMLElement).closest('[inert="true"]')).not.toBeNull();
        }
    });
});
