import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { h, nextTick, reactive } from 'vue';
import { settingsCommandConfig, settingsTabConfig } from '../../settingsTabs';

const page = reactive({
    url: '/settings',
    props: { auth: { permissions: ['settings.update'], role_names: ['system_admin'] } },
});
const visit = vi.fn();
const replace = vi.fn();
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    router: { visit, replace },
}));

const { default: SettingsNavigation } = await import('../SettingsNavigation.vue');
let wrapper: VueWrapper;
function render(tab: string) {
    page.url = '/settings?tab=' + tab;
    wrapper = mount(SettingsNavigation, {
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
        slots: Object.fromEntries(settingsTabConfig.tabs.map(({ key }) => [key, () => 'panel:' + key])),
    });
}
const sidebar = () => wrapper.findAll('.sk-vtab');
const strip = () => wrapper.findAll('[aria-orientation="horizontal"] [role="tab"]');

afterEach(() => {
    wrapper?.unmount();
    page.props.auth = { permissions: ['settings.update'], role_names: ['system_admin'] };
    visit.mockReset();
    replace.mockReset();
});

describe('Settings navigation', () => {
    it('keeps the original flat settings list available to older layouts', () => {
        expect(settingsTabConfig.tabs).toHaveLength(16);
        for (const tab of settingsTabConfig.tabs) {
            expect(tab.iconColor).toBeTruthy();
            expect(tab.description).toBeTruthy();
        }
    });

    it('groups the palette destinations into seven categories and selects a deep link', () => {
        render('appearance');
        expect(sidebar()).toHaveLength(7);
        expect(sidebar()[0].attributes('aria-selected')).toBe('true');
        expect(strip()).toHaveLength(4);
        expect(strip()[1].attributes('aria-selected')).toBe('true');
        expect(wrapper.text()).toContain('panel:appearance');
        expect(wrapper.text()).not.toContain('panel:general');
        expect(visit).not.toHaveBeenCalled();
        expect(replace).not.toHaveBeenCalled();
    });

    it.each(['general', 'appearance', 'system_banner', 'storage', 'content_languages', 'api_clients', 'backups'])(
        'places the heading, tab strip and content in one card for %s',
        (key) => {
            render(key);
            const nav = wrapper.get('[aria-orientation="horizontal"]').element;
            const card = nav.closest('.sk-card:not(.sk-card--transparent)');
            expect(card).not.toBeNull();
            const head = card!.querySelector(':scope > .sk-card__head');
            expect(head?.querySelector('.sk-card__title')?.textContent).toBeTruthy();
            expect(head?.querySelector('.sk-card__subtitle')?.textContent).toBeTruthy();
            expect(head?.nextElementSibling?.firstElementChild).toBe(nav);
            expect(nav.nextElementSibling?.getAttribute('role')).toBe('tabpanel');
            expect(nav.nextElementSibling?.textContent).toContain('panel:' + key);
        },
    );

    it('opens content languages in Application and definitions as a standalone screen', async () => {
        render('content_languages');
        expect(sidebar()[0].attributes('aria-selected')).toBe('true');
        expect(strip()[3].text()).toBe('sk-setting.tabs.content_languages');
        expect(strip()[3].attributes('aria-selected')).toBe('true');
        const definitions = sidebar().find((tab) => tab.text().includes('sk-setting.groups.definitions'))!;
        await definitions.trigger('click');
        expect(visit).toHaveBeenCalledWith('/settings?tab=definitions', expect.anything());
        page.url = '/settings?tab=definitions';
        await nextTick();
        expect(definitions.attributes('aria-selected')).toBe('true');
        expect(strip()).toHaveLength(0);
        expect(wrapper.text()).toContain('panel:definitions');
        expect(wrapper.text()).not.toContain('panel:content_languages');
        for (const key of ['content_languages', 'definitions']) {
            expect(settingsCommandConfig.tabs.filter((tab) => tab.key === key)).toHaveLength(1);
        }
    });

    it('uses the original URL keys and waits for navigation before replacing a dirty form', async () => {
        render('file_manager');
        expect(sidebar()[3].attributes('aria-selected')).toBe('true');
        await strip()[0].trigger('click');
        expect(visit).toHaveBeenCalledWith('/settings?tab=storage', expect.objectContaining({ preserveState: true }));
        expect(wrapper.text()).toContain('panel:file_manager');
        await sidebar()[6].trigger('click');
        expect(visit).toHaveBeenCalledWith('/settings?tab=system_health', expect.anything());
        page.url = '/settings?tab=failed_jobs';
        await nextTick();
        expect(sidebar()[6].attributes('aria-selected')).toBe('true');
        expect(strip()[3].attributes('aria-selected')).toBe('true');
        expect(wrapper.text()).toContain('panel:failed_jobs');
    });

    it('removes restricted leaves and empty groups, including on a live role change', async () => {
        render('webhooks');
        expect(wrapper.text()).toContain('panel:webhooks');
        page.props.auth = { permissions: [], role_names: [] };
        await nextTick();
        expect(sidebar()).toHaveLength(5);
        expect(strip().map((tab) => tab.text())).toEqual(['sk-setting.tabs.general', 'sk-setting.tabs.content_languages']);
        expect(wrapper.text()).toContain('panel:general');
        page.url = '/settings?tab=appearance';
        await nextTick();
        expect(wrapper.text()).not.toContain('panel:appearance');
        expect(wrapper.text()).not.toContain('panel:webhooks');
    });

    it('opens each security destination in the shared security form from the palette', async () => {
        render('auth');
        for (const key of ['auth', 'password', 'turnstile', 'social_login']) {
            expect(settingsCommandConfig.tabs.map((tab) => tab.key)).toContain(key);
            page.url = '/settings?tab=' + key;
            await nextTick();
            expect(sidebar()[1].attributes('aria-selected')).toBe('true');
            expect(wrapper.text()).toContain('panel:auth');
            expect(strip()).toHaveLength(0);
        }
    });

    it('keeps the security form mounted and preserves the rest of the URL on section changes', async () => {
        page.url = '/settings?tab=password&lang=tr#policy';
        wrapper = mount(SettingsNavigation, {
            global: { mocks: { $t: (key: string) => key } },
            slots: {
                auth: ({ section, select }: { section: string; select: (key: string) => void }) =>
                    h('button', { id: 'section', onClick: () => select('auth') }, section),
            },
        });
        const control = wrapper.get('#section');
        expect(control.text()).toBe('password');
        await control.trigger('click');
        expect(replace).toHaveBeenCalledWith({
            url: '/settings?tab=auth&lang=tr#policy',
            preserveState: true,
            preserveScroll: true,
        });
        expect(visit).not.toHaveBeenCalled();
        page.url = '/settings?tab=auth&lang=tr#policy';
        await nextTick();
        expect(wrapper.get('#section').element).toBe(control.element);
        expect(control.text()).toBe('auth');
    });

    it('supports keyboard navigation and does not create a redundant mail strip', async () => {
        render('api_clients');
        const tabs = strip();
        await tabs[0].trigger('keydown', { key: 'End' });
        expect(document.activeElement).toBe(tabs[2].element);
        expect(visit).not.toHaveBeenCalled();
        page.url = '/settings?tab=mail';
        await nextTick();
        expect(strip()).toHaveLength(0);
        expect(wrapper.text()).toContain('panel:mail');
    });
});
