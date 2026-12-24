import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/** The backups tab with the real table and the real password dialog; only the server is faked. */

const get = vi.fn();
const post = vi.fn();
const del = vi.fn();
const toastAdd = vi.fn();
const fetchMock = vi.fn();
const assign = vi.fn();
const asked: Array<{ message: string; accept: () => unknown }> = [];

vi.mock('@/composables/useApi', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/composables/useApi')>()),
    useApi: () => ({ get, post, delete: del }),
}));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (path: string) => `/panel${path}` }));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({
        confirmAction: ({ message, onAccept }: { message: string; onAccept: () => unknown }) =>
            asked.push({ message, accept: onAccept }),
    }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));

const trans = (key: string, replacements: Record<string, string> = {}) =>
    [key, ...Object.values(replacements)].join(' ');
vi.mock('laravel-vue-i18n', () => ({ trans, getActiveLanguage: () => 'en' }));

const { ApiError } = await import('@/composables/useApi');
const { default: BackupsTab } = await import('../BackupsTab.vue');

window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
})) as unknown as typeof window.matchMedia;

const newest = {
    id: 'a'.repeat(64),
    disk: 'local',
    name: '2026-12-23-04-00-00.zip',
    size: 5 * 1024 * 1024,
    created_at: '2026-12-23T04:00:00Z',
    is_newest: true,
    can_download: true,
};
const older = { ...newest, id: 'b'.repeat(64), name: '2026-12-22-04-00-00.zip', is_newest: false };

const backupRun = (status: string, error: string | null = null) => ({
    status,
    requested_at: '2026-12-23T04:00:00Z',
    finished_at: ['succeeded', 'failed'].includes(status) ? '2026-12-23T04:01:00Z' : null,
    error,
});

const index = (overrides: Record<string, unknown> = {}) => ({
    installed: true,
    can_start: true,
    start_blocked_reason: null,
    run: null,
    archives: [newest, older],
    disk_errors: [],
    ...overrides,
});

const apiError = (status: number, message = `failed ${status}`) =>
    new ApiError(status, { success: false, status, message, data: null });

let wrapper: VueWrapper;

async function mountTab(): Promise<void> {
    wrapper = mount(BackupsTab, {
        attachTo: document.body,
        global: { plugins: [PrimeVue], mocks: { $t: trans } },
    });
    await flushPromises();
}

const button = (name: string) =>
    [...document.querySelectorAll<HTMLButtonElement>('button')].find(
        (el) => (el.getAttribute('aria-label') ?? el.textContent)?.trim() === name,
    );

async function click(name: string): Promise<void> {
    button(name)!.click();
    await flushPromises();
}

async function accept(): Promise<void> {
    void asked.at(-1)!.accept();
    await flushPromises();
}

const passwordDialog = () => document.querySelector('[role="dialog"]');

async function submitPassword(): Promise<void> {
    const input = passwordDialog()!.querySelector('input')!;
    input.value = 'secret';
    input.dispatchEvent(new Event('input'));
    passwordDialog()!.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    await flushPromises();
}

async function wait(ms: number): Promise<void> {
    vi.advanceTimersByTime(ms);
    await flushPromises();
}

describe('BackupsTab', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.resetAllMocks();
        asked.length = 0;
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('location', { origin: 'https://app.test', pathname: '/settings', assign });
        get.mockResolvedValue(index());
        del.mockResolvedValue(null);
        // The password was not confirmed lately; any password is right.
        fetchMock.mockImplementation(async (_url: string, init: RequestInit) =>
            init.method === 'GET'
                ? new Response(JSON.stringify({ confirmed: false }), { status: 200 })
                : new Response(null, { status: 201 }),
        );
    });

    afterEach(() => {
        wrapper.unmount();
        vi.runOnlyPendingTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('lists the archives and marks the newest', async () => {
        await mountTab();

        const rows = [...document.querySelectorAll('tbody tr')].map((row) => row.textContent);
        expect(rows).toHaveLength(2);
        expect(rows[0]).toContain(newest.name);
        expect(rows[0]).toContain('5.0 MB');
        expect(rows[0]).toContain('sk-backups.newest');
        expect(rows[1]).not.toContain('sk-backups.newest');
    });

    it('polls every five seconds while a backup is active, and stops when it ends', async () => {
        get.mockResolvedValueOnce(index({ run: backupRun('queued'), can_start: false }))
            .mockResolvedValueOnce(index({ run: backupRun('running'), can_start: false }))
            .mockResolvedValue(index({ run: backupRun('succeeded') }));
        await mountTab();
        expect(button('sk-backups.start')!.disabled).toBe(true);

        await wait(4999);
        expect(get).toHaveBeenCalledTimes(1);
        await wait(1);
        expect(wrapper.text()).toContain('sk-backups.status.running');

        await wait(5000);
        expect(wrapper.text()).toContain('sk-backups.status.succeeded');
        expect(button('sk-backups.start')!.disabled).toBe(false);

        await wait(60000);
        expect(get).toHaveBeenCalledTimes(3);
    });

    it('keeps polling after a poll that failed', async () => {
        get.mockResolvedValueOnce(index({ run: backupRun('running') })).mockRejectedValueOnce(new Error('offline'));
        await mountTab();
        await wait(5000);
        expect(wrapper.text()).toContain('sk-backups.status.running');

        await wait(5000);
        expect(get).toHaveBeenCalledTimes(3);
        expect(toastAdd).not.toHaveBeenCalled();
    });

    it('stops polling when it is left, also with a request on its way', async () => {
        get.mockResolvedValue(index({ run: backupRun('running') }));
        await mountTab();
        vi.advanceTimersByTime(5000);
        expect(get).toHaveBeenCalledTimes(2);

        wrapper.unmount();
        await wait(60000);
        expect(get).toHaveBeenCalledTimes(2);
    });

    it('starts a backup and follows it', async () => {
        await mountTab();
        post.mockResolvedValue({ run: backupRun('queued') });
        get.mockResolvedValue(index({ run: backupRun('queued'), can_start: false }));

        await click('sk-backups.start');
        expect(post).toHaveBeenCalledWith('/settings/backups');
        expect(wrapper.text()).toContain('sk-backups.status.queued');

        const before = get.mock.calls.length;
        await wait(5000);
        expect(get).toHaveBeenCalledTimes(before + 1);
    });

    it('downloads only after the question and the password, as a plain navigation', async () => {
        await mountTab();
        await click(`sk-backups.download: ${newest.name}`);
        expect(asked.at(-1)!.message).toBe('sk-backups.confirm.download');
        expect(fetchMock).not.toHaveBeenCalled();

        await accept();
        expect(passwordDialog()!.textContent).toContain('sk-profile.confirm_password_title');
        expect(assign).not.toHaveBeenCalled();

        await submitPassword();
        expect(assign).toHaveBeenCalledExactlyOnceWith(`/panel/settings/backups/${newest.id}/download`);
        expect(get).toHaveBeenCalledTimes(1);
    });

    it('does nothing when the password dialog is closed', async () => {
        await mountTab();
        await click(`sk-backups.delete: ${older.name}`);
        await accept();
        await click('sk-button.cancel');

        expect(del).not.toHaveBeenCalled();
        expect(toastAdd).not.toHaveBeenCalled();
        expect(get).toHaveBeenCalledTimes(1);
    });

    it('names the archive before it deletes it, and warns about the newest', async () => {
        await mountTab();
        await click(`sk-backups.delete: ${older.name}`);
        expect(asked.at(-1)!.message).toBe(`sk-backups.confirm.delete ${older.name} local`);

        await click(`sk-backups.delete: ${newest.name}`);
        expect(asked.at(-1)!.message).toBe(
            `sk-backups.confirm.delete ${newest.name} local sk-backups.confirm.delete_newest`,
        );

        await accept();
        expect(del).not.toHaveBeenCalled();
        await submitPassword();
        expect(del).toHaveBeenCalledExactlyOnceWith(`/settings/backups/${newest.id}`);
        expect(get).toHaveBeenCalledTimes(2);
    });

    it('asks again when the confirmation ran out before the request', async () => {
        fetchMock.mockImplementation(async (_url: string, init: RequestInit) =>
            init.method === 'GET'
                ? new Response(JSON.stringify({ confirmed: true }), { status: 200 })
                : new Response(null, { status: 201 }),
        );
        del.mockRejectedValueOnce(apiError(423));
        await mountTab();
        await click(`sk-backups.delete: ${older.name}`);
        await accept();
        expect(toastAdd).not.toHaveBeenCalled();

        await submitPassword();
        expect(del).toHaveBeenCalledTimes(2);
        expect(toastAdd).toHaveBeenCalledWith(expect.objectContaining({ severity: 'success' }));
    });

    it('shows why a delete was refused and reloads the list', async () => {
        del.mockRejectedValueOnce(apiError(404, 'No longer there.'));
        await mountTab();
        await click(`sk-backups.delete: ${older.name}`);
        await accept();
        await submitPassword();

        expect(toastAdd).toHaveBeenCalledWith(
            expect.objectContaining({ severity: 'error', detail: 'No longer there.' }),
        );
        expect(get).toHaveBeenCalledTimes(2);
    });

    it('does not ask for a delete while a backup is active', async () => {
        get.mockResolvedValue(index({ run: backupRun('running') }));
        await mountTab();
        await click(`sk-backups.delete: ${older.name}`);

        expect(asked).toHaveLength(0);
        expect(toastAdd).toHaveBeenCalledWith(
            expect.objectContaining({ detail: 'sk-backups.errors.delete_while_active' }),
        );
    });

    it('does not download an archive that may be incomplete, and asks the server again', async () => {
        get.mockResolvedValueOnce(index({ archives: [{ ...newest, can_download: false }, older] }));
        await mountTab();

        await click(`sk-backups.download: ${newest.name}`);
        expect(asked).toHaveLength(0);
        expect(toastAdd).toHaveBeenCalledWith(
            expect.objectContaining({ detail: 'sk-backups.errors.download_while_written' }),
        );

        // The reload says that it is complete now.
        await click(`sk-backups.download: ${newest.name}`);
        expect(asked).toHaveLength(1);
    });

    it('says what to install when the package is missing', async () => {
        get.mockResolvedValue(
            index({ installed: false, can_start: false, start_blocked_reason: 'missing', archives: [] }),
        );
        await mountTab();

        expect(wrapper.text()).toContain('sk-backups.not_installed.title');
        expect(wrapper.text()).toContain('composer require spatie/laravel-backup');
        expect(button('sk-backups.start')).toBeUndefined();
    });

    it('shows why no backup can start, disk errors, and what went wrong last time', async () => {
        get.mockResolvedValue(
            index({
                can_start: false,
                start_blocked_reason: 'Use a real queue.',
                run: backupRun('failed', 'mysqldump <b>missing</b>'),
                archives: [],
                disk_errors: [{ disk: 's3', message: 'Access denied' }],
            }),
        );
        await mountTab();

        expect(button('sk-backups.start')!.disabled).toBe(true);
        expect(wrapper.text()).toContain('Use a real queue.');
        expect(wrapper.text()).toContain('s3: Access denied');
        expect(wrapper.text()).toContain('mysqldump <b>missing</b>');
        // The unreadable disk may hold archives.
        expect(wrapper.text()).not.toContain('sk-backups.empty');
    });

    it('offers a reload when the first request fails', async () => {
        get.mockRejectedValueOnce(apiError(500, 'Server error.'));
        await mountTab();
        expect(wrapper.text()).toContain('Server error.');

        await click('sk-button.refresh');
        expect(wrapper.text()).toContain(newest.name);
    });
});
