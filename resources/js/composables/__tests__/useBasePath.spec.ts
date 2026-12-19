// @vitest-environment jsdom

import { beforeEach, describe, expect, it, vi } from 'vitest';

const page: { url: string; props: Record<string, unknown> } = { url: '/', props: {} };

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
}));

const { withBasePath } = await import('../useBasePath');

describe('withBasePath', () => {
    beforeEach(() => {
        page.props = {};
    });

    it('uses the server-shared basePath on a sub-directory deploy (page.url includes the prefix)', () => {
        page.url = '/panel/users';
        page.props = { basePath: '/panel' };
        window.history.replaceState({}, '', '/panel/users');

        expect(withBasePath('/users/export')).toBe('/panel/users/export');
    });

    it('does not prefix a Wayfinder URL that already carries the sub-path', () => {
        page.url = '/panel/users';
        page.props = { basePath: '/panel' };

        expect(withBasePath('/panel/users/dt-api')).toBe('/panel/users/dt-api');
        expect(withBasePath('/panel')).toBe('/panel');
        expect(withBasePath('/panel?tab=a')).toBe('/panel?tab=a');
        expect(withBasePath('/panel-x/users')).toBe('/panel/panel-x/users');
    });

    it('leaves paths unchanged on a root deploy', () => {
        page.url = '/users';
        page.props = { basePath: '' };
        window.history.replaceState({}, '', '/users');

        expect(withBasePath('/users/export')).toBe('/users/export');
    });

    it('falls back to the location comparison when a proxy strips the prefix', () => {
        page.url = '/users';
        page.props = { basePath: '' };
        window.history.replaceState({}, '', '/panel/users');

        expect(withBasePath('/users/export')).toBe('/panel/users/export');
    });
});
