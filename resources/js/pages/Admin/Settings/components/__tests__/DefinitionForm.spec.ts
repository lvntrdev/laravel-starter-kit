import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { Select } from 'primevue';
import PrimeVue from 'primevue/config';

/** Color and icon are picked from a list, and a stored value outside the list survives an edit. */

const put = vi.fn();

vi.mock('@/composables/useApi', () => ({ useApi: () => ({ put, post: vi.fn(), get: vi.fn() }) }));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('@/composables/useCan', () => ({ useCan: () => ({ can: () => true, hasRole: () => true }) }));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => ({ confirmAction: vi.fn() }) }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

// Vitest hands out an empty string for a stylesheet, `?raw` included.
vi.mock('primeicons/primeicons.css?raw', async () => {
    const { readFileSync } = await import('node:fs');
    const { createRequire } = await import('node:module');

    return { default: readFileSync(createRequire(import.meta.url).resolve('primeicons/primeicons.css'), 'utf8') };
});

const { default: DefinitionForm } = await import('../DefinitionForm.vue');

window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
})) as unknown as typeof window.matchMedia;

let wrapper: VueWrapper;

async function mountForm(severity: string | null, icon: string | null): Promise<void> {
    wrapper = mount(DefinitionForm, {
        attachTo: document.body,
        props: {
            languages: { en: 'English' },
            dictionaryKey: 'currency',
            entry: { id: 7, value: 'TRY', labels: { en: 'Lira' }, severity, icon, is_active: true },
        },
        global: { plugins: [PrimeVue], mocks: { $t: (key: string) => key } },
    });
    await flushPromises();
}

async function pick(controlId: string, label: string): Promise<void> {
    const select = wrapper.findAllComponents(Select).find((s) => s.find(`#${controlId}`).exists())!;
    await select.trigger('click');
    await flushPromises();
    const option = [...document.querySelectorAll('[role="option"]')].find((el) => el.getAttribute('aria-label') === label)!;
    option.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    await flushPromises();
}

async function save(): Promise<Record<string, unknown>> {
    await wrapper.findAll('button').find((b) => b.text() === 'sk-button.update')!.trigger('click');
    await flushPromises();

    return put.mock.calls[0]![1];
}

describe('DefinitionForm', () => {
    beforeEach(() => put.mockReset().mockResolvedValue({}));
    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
    });

    it('sends the picked color and icon', async () => {
        await mountForm(null, null);
        await pick('severity__control', 'sk-definitions.colors.yellow');
        await pick('icon__control', 'tag');

        expect(await save()).toMatchObject({ severity: 'yellow', icon: 'pi pi-tag' });
    });

    it('can remove a stored color and icon without the mouse-only clear icon', async () => {
        await mountForm('yellow', 'pi pi-tag');
        await pick('severity__control', 'sk-definitions.fields.none');
        await pick('icon__control', 'sk-definitions.fields.none');

        expect(await save()).toMatchObject({ severity: null, icon: null });
    });

    it('names both pickers after their field label', async () => {
        await mountForm(null, null);

        for (const key of ['severity', 'icon']) {
            const label = wrapper.find(`#${wrapper.find(`#${key}__control`).attributes('aria-labelledby')}`);
            expect(label.text()).toContain(`sk-definitions.fields.${key}`);
        }
    });

    it('offers a glyph that only the stylesheet has', async () => {
        await mountForm(null, null);
        await pick('icon__control', 'folder-plus');

        expect(await save()).toMatchObject({ icon: 'pi pi-folder-plus' });
    });

    it('keeps a stored color and icon that the lists do not offer', async () => {
        await mountForm('green,soft', 'fa-solid fa-coins');

        expect(wrapper.find('#severity__control').text()).toBe('green,soft');
        expect(wrapper.find('#icon__control i').classes()).toContain('fa-coins');
        expect(await save()).toMatchObject({ severity: 'green,soft', icon: 'fa-solid fa-coins' });
    });
});
