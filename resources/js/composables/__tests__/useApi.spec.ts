// @vitest-environment jsdom

import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ url: '/admin/files' }),
}));

const { useApi } = await import('../useApi');

describe('useApi — application base path', () => {
    const fetchMock = vi.fn();

    beforeEach(() => {
        fetchMock.mockReset();
        fetchMock.mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({ success: true, status: 200, message: '', data: {} }),
        });
        vi.stubGlobal('fetch', fetchMock);
        window.history.replaceState({}, '', '/admin/admin/files');
    });

    it('prefixes app-root-relative URLs once and leaves already-prefixed and non-app URLs unchanged', async () => {
        const api = useApi({ toast: false });

        await api.get('/file-manager/tree');
        // What Wayfinder generates when APP_URL carries the sub-path.
        await api.get('/admin/users/1/data');
        await api.get('https://cdn.example.test/file-manager/tree');
        await api.get('//cdn.example.test/file-manager/tree');
        await api.get('file-manager/tree');

        expect(fetchMock.mock.calls.map(([url]) => url)).toEqual([
            '/admin/file-manager/tree',
            '/admin/users/1/data',
            'https://cdn.example.test/file-manager/tree',
            '//cdn.example.test/file-manager/tree',
            'file-manager/tree',
        ]);
    });
});

describe('useApi — request body', () => {
    const fetchMock = vi.fn();

    beforeEach(() => {
        fetchMock.mockReset().mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({ success: true, status: 200, message: '', data: {} }),
        });
        vi.stubGlobal('fetch', fetchMock);
    });

    it('sends FormData as is and leaves the Content-Type to the browser', async () => {
        const body = new FormData();
        body.append('file', new File(['a'], 'a.csv'));

        await useApi({ toast: false }).post('/upload', body);

        const [, options] = fetchMock.mock.calls[0];
        expect(options.body).toBe(body);
        expect(options.headers).not.toHaveProperty('Content-Type');
        expect(options.headers.Accept).toBe('application/json');
    });

    it('still sends any other payload as JSON', async () => {
        await useApi({ toast: false }).post('/users', { name: 'Ali' });

        const [, options] = fetchMock.mock.calls[0];
        expect(options.body).toBe('{"name":"Ali"}');
        expect(options.headers['Content-Type']).toBe('application/json');
    });
});

describe('useApi — a followed redirect', () => {
    beforeEach(() => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: true,
                status: 200,
                redirected: true,
                json: async () => ({ success: true, status: 200, message: '', data: { page: 'dashboard' } }),
            }),
        );
    });

    it('is a success by default and a failure with rejectRedirects', async () => {
        await expect(useApi({ toast: false }).patch('/users/1')).resolves.toEqual({ page: 'dashboard' });
        await expect(useApi({ toast: false, rejectRedirects: true }).patch('/users/1')).rejects.toMatchObject({
            name: 'ApiError',
            status: 200,
        });
    });
});
