import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { h } from 'vue';

/** The failed jobs tab with the real table and the real dialog; only the server is faked. */

const get = vi.fn();
const post = vi.fn();
const del = vi.fn();
const toastAdd = vi.fn();
const asked: Array<{ message: string; accept: () => unknown }> = [];

vi.mock('@/composables/useApi', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/composables/useApi')>()),
    useApi: () => ({ get, post, put: vi.fn(), delete: del }),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({
        confirmAction: ({ message, onAccept }: { message: string; onAccept: () => unknown }) =>
            asked.push({ message, accept: onAccept }),
    }),
}));
vi.mock('@/composables/useDefinition', () => ({
    useDefinition: () => ({ load: vi.fn(), options: () => [], find: () => undefined }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: toastAdd }) }));

const trans = (key: string, replacements: Record<string, string> = {}) =>
    [key, ...Object.values(replacements)].join(' ');
vi.mock('laravel-vue-i18n', () => ({ trans, getActiveLanguage: () => 'en' }));

const { default: FailedJobsTab } = await import('../FailedJobsTab.vue');
const { default: AppDialog } = await import('@lvntr/components/ui/AppDialog.vue');

window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    addEventListener: () => {},
    removeEventListener: () => {},
})) as unknown as typeof window.matchMedia;

const job = {
    id: 12,
    name: 'App\\Jobs\\SendInvoice',
    connection: 'database',
    queue: 'mail',
    failed_at: '2026-12-23T04:00:00Z',
    error: 'RuntimeException: <b>boom</b>',
    can_retry: true,
};
const stuck = { ...job, id: 9, name: 'App\\Jobs\\Sync', connection: 'sync', can_retry: false };
const EXCEPTION = 'RuntimeException: <img src="x" onerror="alert(1)">\n#0 {main}';

let summary: Record<string, unknown>;
let wrapper: VueWrapper;

async function mountTab(): Promise<void> {
    wrapper = mount(
        { render: () => h('div', [h(FailedJobsTab), h(AppDialog)]) },
        { attachTo: document.body, global: { plugins: [PrimeVue], mocks: { $t: trans } } },
    );
    await flushPromises();
}

const buttons = (name: string) =>
    [...document.querySelectorAll<HTMLButtonElement>('button')].filter(
        (el) => (el.getAttribute('aria-label') ?? el.textContent)?.trim() === name,
    );

async function click(name: string, nth = 0): Promise<void> {
    buttons(name)[nth].click();
    await flushPromises();
}

async function accept(): Promise<void> {
    void asked.at(-1)!.accept();
    await flushPromises();
}

const requests = (path: string) => get.mock.calls.filter(([url]) => (url as string).includes(path)).length;

describe('FailedJobsTab', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.resetAllMocks();
        asked.length = 0;
        sessionStorage.clear();
        localStorage.clear();
        window.history.replaceState({}, '', '/settings?tab=failed_jobs');
        summary = { unavailable_reason: null, total: 2, up_to: 12, queues: ['default', 'mail'] };
        get.mockImplementation(async (url: string) => {
            if (url.endsWith('/summary')) return summary;
            if (url.includes('/dt')) {
                return { data: [job, stuck], total: 2, per_page: 10, current_page: 1, last_page: 1, from: 1, to: 2 };
            }
            return { ...job, exception: EXCEPTION };
        });
        post.mockResolvedValue(null);
        del.mockResolvedValue(null);
    });

    afterEach(() => {
        wrapper.unmount();
        vi.runAllTimers();
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('shows the reason instead of a table that would only fail', async () => {
        summary = { unavailable_reason: 'The driver is "file".', total: 0, up_to: 0, queues: [] };
        await mountTab();

        expect(wrapper.text()).toContain('The driver is "file".');
        expect(requests('/dt')).toBe(0);
        expect(buttons('sk-failed-jobs.delete_all')).toHaveLength(0);
    });

    it('offers a reload when the summary cannot be loaded', async () => {
        get.mockRejectedValueOnce(new Error('offline'));
        await mountTab();
        expect(wrapper.text()).toContain('sk-message.network_error');

        await click('sk-button.refresh');
        expect(wrapper.text()).toContain(job.name);
    });

    it('disables the retry of a job that cannot be retried and says why', async () => {
        await mountTab();
        const [retryable, blocked] = buttons('sk-failed-jobs.retry');

        expect(retryable.disabled).toBe(false);
        expect(retryable.getAttribute('aria-describedby')).toBeNull();
        expect(blocked.disabled).toBe(true);
        const reason = document.getElementById(blocked.getAttribute('aria-describedby')!)!;
        expect(reason.textContent!.trim()).toBe('sk-failed-jobs.retry_unavailable');

        // Hovering, which a disabled button does not notice itself.
        blocked.parentElement!.dispatchEvent(new MouseEvent('mouseenter'));
        vi.advanceTimersByTime(10);
        expect(document.querySelector('[role="tooltip"]')!.textContent).toBe('sk-failed-jobs.retry_unavailable');
    });

    it('retries and deletes one job after a question, then refreshes the table and the summary', async () => {
        await mountTab();
        await click('sk-failed-jobs.retry');
        expect(asked.at(-1)!.message).toBe(`sk-failed-jobs.confirm.retry ${job.name}`);
        expect(post).not.toHaveBeenCalled();

        await accept();
        expect(post).toHaveBeenCalledExactlyOnceWith('/settings/failed-jobs/12/retry');
        expect([requests('/dt'), requests('/summary')]).toEqual([2, 2]);

        await click('sk-failed-jobs.delete', 1);
        expect(asked.at(-1)!.message).toBe(`sk-failed-jobs.confirm.delete ${stuck.name}`);
        expect(del).not.toHaveBeenCalled();

        await accept();
        expect(del).toHaveBeenCalledExactlyOnceWith('/settings/failed-jobs/9');
        expect([requests('/dt'), requests('/summary')]).toEqual([3, 3]);
    });

    it('refreshes after a refused retry too, and reports no success', async () => {
        post.mockRejectedValueOnce(new Error('gone'));
        await mountTab();
        await click('sk-failed-jobs.retry');
        await accept();

        expect(requests('/dt')).toBe(2);
        expect(toastAdd).not.toHaveBeenCalled();
        expect(buttons('sk-failed-jobs.retry')[0].disabled).toBe(false);
    });

    it('retries all up to the job behind the count it asked with, and shows what stayed', async () => {
        post.mockResolvedValue({ retried: 500, skipped: 1, remaining: 7, stopped_by: 'Redis is down.' });
        await mountTab();
        await click('sk-failed-jobs.retry_all');
        expect(asked.at(-1)!.message).toBe('sk-failed-jobs.confirm.retry_all 2');

        // Another job fails while the question is open.
        summary = { ...summary, total: 3, up_to: 13 };
        await click('sk-button.refresh');
        await accept();

        expect(post).toHaveBeenCalledExactlyOnceWith('/settings/failed-jobs/retry-all', { up_to: 12 });
        expect(wrapper.text()).toContain('sk-failed-jobs.messages.retried_all 500');
        expect(wrapper.text()).toContain('sk-failed-jobs.messages.skipped 1');
        expect(wrapper.text()).toContain('sk-failed-jobs.messages.remaining 7');
        expect(wrapper.text()).toContain('Redis is down.');
    });

    it('deletes all up to the job behind the count it asked with', async () => {
        del.mockResolvedValue({ deleted: 2 });
        await mountTab();
        await click('sk-failed-jobs.delete_all');
        expect(asked.at(-1)!.message).toBe('sk-failed-jobs.confirm.delete_all 2');
        expect(del).not.toHaveBeenCalled();

        summary = { ...summary, total: 0, up_to: 0 };
        await accept();
        expect(del).toHaveBeenCalledExactlyOnceWith('/settings/failed-jobs', { up_to: 12 });
        expect(toastAdd).toHaveBeenCalledWith(
            expect.objectContaining({ detail: 'sk-failed-jobs.messages.flushed 2' }),
        );
        // Nothing left to act on.
        expect(buttons('sk-failed-jobs.delete_all')[0].disabled).toBe(true);
        expect(buttons('sk-failed-jobs.retry_all')[0].disabled).toBe(true);
    });

    it('shows the exception as text, never as markup', async () => {
        await mountTab();
        await click('sk-failed-jobs.show_detail');

        const dialog = document.querySelector('[role="dialog"]')!;
        expect(dialog.querySelector('pre')!.textContent).toBe(EXCEPTION);
        expect(dialog.querySelector('img')).toBeNull();
        // The first line of it reaches the table.
        expect(document.querySelector('td b')).toBeNull();
        expect(wrapper.text()).toContain(job.error);
    });

    it('filters by a queue of the summary', async () => {
        await mountTab();
        vi.advanceTimersByTime(500);
        document.querySelector<HTMLButtonElement>('.sk-dt-pillwrap button')!.click();
        await flushPromises();
        await click('mail');
        vi.advanceTimersByTime(500);
        await flushPromises();

        expect(get.mock.calls.map(([url]) => url).filter((url) => url.includes('/dt')).at(-1)).toContain(
            `${encodeURIComponent('filter[queue]')}=mail`,
        );
    });
});
