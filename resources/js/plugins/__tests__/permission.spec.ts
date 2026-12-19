import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createSSRApp, h, nextTick, reactive, resolveDirective, withDirectives } from 'vue';
import { renderToString } from 'vue/server-renderer';

const page = reactive({ props: { auth: { permissions: [] as string[], role_names: [] as string[] } } });

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const { PermissionPlugin } = await import('../permission');

function app() {
    return createSSRApp({
        render: () =>
            h('div', { 'data-permissions': page.props.auth.permissions.length }, [
                withDirectives(h('button', { id: 'can' }, 'Delete'), [[resolveDirective('can')!, 'users.delete']]),
                withDirectives(h('button', { id: 'role' }, 'Admin'), [[resolveDirective('role')!, 'admin']]),
            ]),
    }).use(PermissionPlugin);
}

beforeEach(() => {
    page.props.auth.permissions = [];
    page.props.auth.role_names = [];
});

describe('v-can / v-role — SSR', () => {
    it('hides denied elements and leaves allowed ones visible', async () => {
        expect(await renderToString(app())).toMatch(/id="can" hidden.*id="role" hidden/);

        page.props.auth.permissions = ['users.delete'];
        page.props.auth.role_names = ['admin'];
        expect(await renderToString(app())).not.toContain('hidden');
    });

    it('hydration removes the denied element, and a later grant brings it back visible', async () => {
        const host = document.createElement('div');
        host.innerHTML = await renderToString(app());
        const instance = app();
        instance.mount(host);
        expect(host.querySelector('#can')).toBeNull();

        page.props.auth.permissions = ['users.delete'];
        await nextTick();
        expect(host.querySelector('#can')).not.toBeNull();
        expect(host.querySelector('#can')!.hasAttribute('hidden')).toBe(false);
        instance.unmount();
    });
});
