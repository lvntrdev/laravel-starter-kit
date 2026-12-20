import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import ProgressBar from 'primevue/progressbar';
import Select from 'primevue/select';

const get = vi.fn();
const post = vi.fn();
const confirmAction = vi.fn((options: { onAccept: () => void }) => options.onAccept());

vi.mock('@/composables/useApi', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/composables/useApi')>()),
    useApi: () => ({ get, post }),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({ confirmAction }),
}));
vi.mock('@lvntr/components/utils/datetime', () => ({
    formatDateTime: (value: string) => `fmt:${value}`,
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, params?: Record<string, string>) => (params ? `${key}:${JSON.stringify(params)}` : key),
}));

import { ApiError } from '@/composables/useApi';
import StorageMigrationCard from '../StorageMigrationCard.vue';

// jsdom has no matchMedia; PrimeVue Select binds an orientation listener on mount.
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

type Run = Record<string, unknown>;

const run = (overrides: Run = {}): Run => ({
    id: 1,
    mode: 'migrate',
    from_disk: 'local',
    to_disk: 'do',
    status: 'completed',
    total: 10,
    processed: 10,
    migrated: 8,
    skipped: 1,
    missing: 1,
    mismatched: 0,
    failed: 0,
    remaining_on_source: 10,
    report: [{ media_id: 7, status: 'missing_source', key: '7/a.jpg', message: null }],
    error: null,
    started_at: '2026-12-13T10:00:00Z',
    finished_at: '2026-12-13T10:05:00Z',
    ...overrides,
});

const payload = (overrides: Record<string, unknown> = {}) => ({
    active: null,
    last: null,
    last_verify: null,
    disks: [
        { value: 'local', configured: true },
        { value: 'do', configured: true },
        { value: 's3', configured: true },
        { value: 'hetzner', configured: true },
        { value: 'r2', configured: false },
    ],
    queue_sync: false,
    rclone: true,
    ...overrides,
});

function mountCard(currentDisk = 'local') {
    return mount(StorageMigrationCard, {
        props: { currentDisk },
        global: { plugins: [PrimeVue] },
    });
}

const selects = (wrapper: ReturnType<typeof mountCard>) => wrapper.findAllComponents(Select);
const option = (select: ReturnType<typeof selects>[number], value: string) =>
    (select.props('options') as { value: string; disabled: boolean }[]).find((o) => o.value === value);

describe('StorageMigrationCard', () => {
    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        get.mockReset();
        post.mockReset();
        confirmAction.mockClear();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('names the copy engine: rclone for a bucket target, the built-in copy otherwise', async () => {
        get.mockResolvedValue(payload());
        const wrapper = mountCard('do');
        await flushPromises();
        const hint = () => wrapper.find('[data-test="engine-hint"]').text();

        expect(hint()).toBe('sk-storage.ui.rclone_ready');

        selects(wrapper)[1].vm.$emit('update:modelValue', 'local');
        await flushPromises();
        expect(hint()).toBe('sk-storage.ui.rclone_local_target');

        get.mockResolvedValue(payload({ rclone: false }));
        const without = mountCard();
        await flushPromises();
        expect(without.find('[data-test="engine-hint"]').text()).toBe('sk-storage.ui.rclone_missing');
    });

    it('renders the idle state and the last run report from the status payload', async () => {
        get.mockResolvedValue(payload({ last: run() }));
        const wrapper = mountCard();
        await flushPromises();

        expect(get).toHaveBeenCalledWith('/settings/storage-migration/status');
        expect(wrapper.find('[data-test="idle"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="active"]').exists()).toBe(false);
        expect(selects(wrapper)[0].props('modelValue')).toBe('local');

        const result = wrapper.find('[data-test="result-last"]');
        expect(result.text()).toContain('sk-storage.run_status.completed');
        expect(result.text()).toContain('sk-storage.ui.counter.remaining_on_source');
        expect(result.text()).toContain('fmt:2026-12-13T10:05:00Z');
        expect(result.findAll('tbody tr')).toHaveLength(1);
        expect(result.text()).toContain('sk-storage.status.missing_source');
        expect(wrapper.text()).toContain('sk-storage.ui.never_verified');

        // Nothing is running: no poll is armed.
        await vi.advanceTimersByTimeAsync(10_000);
        expect(get).toHaveBeenCalledTimes(1);
    });

    it('disables unconfigured disks and the source disk in the target list', async () => {
        get.mockResolvedValue(payload());
        const wrapper = mountCard();
        await flushPromises();

        const [from, to] = selects(wrapper);
        expect(option(from, 'r2')?.disabled).toBe(true);
        expect(option(from, 'do')?.disabled).toBe(false);
        expect(option(to, 'r2')?.disabled).toBe(true);
        expect(option(to, 'local')?.disabled).toBe(true);
        expect(option(to, 'do')?.disabled).toBe(false);
        expect(wrapper.find('[data-test="unconfigured-hint"]').exists()).toBe(true);

        // No target yet: neither action is possible.
        expect(wrapper.find('[data-test="start"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-test="verify"]').attributes('disabled')).toBeDefined();
    });

    it('shows progress and counters for an active run', async () => {
        get.mockResolvedValue(payload({ active: run({ status: 'running', total: 50, processed: 20, report: [] }) }));
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="active"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="idle"]').exists()).toBe(false);
        expect(wrapper.findComponent(ProgressBar).props('value')).toBe(40);
        expect(wrapper.findComponent(ProgressBar).props('mode')).toBe('determinate');
        expect(wrapper.find('[data-test="progress"]').text()).toBe(
            'sk-storage.ui.progress:{"processed":"20","total":"50"}',
        );
        expect(wrapper.text()).toContain('sk-storage.ui.counter.migrated');
        expect(wrapper.find('[data-test="start"]').exists()).toBe(false);
    });

    it('polls every 3s while a run is active and stops once it finishes', async () => {
        get.mockResolvedValueOnce(payload({ active: run({ status: 'running', processed: 3 }) }))
            .mockResolvedValueOnce(payload({ active: run({ status: 'running', processed: 6 }) }))
            .mockResolvedValue(payload({ last: run() }));
        const wrapper = mountCard();
        await flushPromises();
        expect(get).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(3000);
        expect(get).toHaveBeenCalledTimes(2);

        await vi.advanceTimersByTimeAsync(3000);
        expect(get).toHaveBeenCalledTimes(3);
        expect(wrapper.find('[data-test="active"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="result-last"]').exists()).toBe(true);

        await vi.advanceTimersByTimeAsync(15_000);
        expect(get).toHaveBeenCalledTimes(3);
    });

    it('stops polling when unmounted', async () => {
        get.mockResolvedValue(payload({ active: run({ status: 'running' }) }));
        const wrapper = mountCard();
        await flushPromises();

        wrapper.unmount();
        await vi.advanceTimersByTimeAsync(15_000);
        expect(get).toHaveBeenCalledTimes(1);
    });

    it('disables both actions and points to the CLI when the queue is sync', async () => {
        get.mockResolvedValue(payload({ queue_sync: true }));
        const wrapper = mountCard();
        await flushPromises();

        await selects(wrapper)[1].vm.$emit('update:modelValue', 'do');
        await flushPromises();

        expect(wrapper.find('[data-test="start"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-test="verify"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-test="queue-sync-hint"]').text()).toContain('php artisan sk:storage-migrate');
    });

    it('starts after confirmation, emits started and begins polling the new run', async () => {
        get.mockResolvedValueOnce(payload()).mockResolvedValue(payload({ last: run() }));
        post.mockResolvedValue({ run: run({ status: 'pending', total: 0, processed: 0, report: [] }) });
        const wrapper = mountCard();
        await flushPromises();

        await selects(wrapper)[1].vm.$emit('update:modelValue', 'do');
        await wrapper.find('[data-test="start"]').trigger('click');
        await flushPromises();

        expect(confirmAction).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith('/settings/storage-migration/start', { from: 'local', to: 'do' });
        expect(wrapper.emitted('started')).toHaveLength(1);
        expect(wrapper.find('[data-test="progress"]').text()).toBe('sk-storage.ui.waiting');
        expect(wrapper.findComponent(ProgressBar).props('mode')).toBe('indeterminate');

        await vi.advanceTimersByTimeAsync(3000);
        expect(get).toHaveBeenCalledTimes(2);
    });

    it('preselects the last migration pair so its target can be verified right away', async () => {
        get.mockResolvedValue(payload({ last: run() }));
        post.mockResolvedValue({ run: run({ mode: 'verify', from_disk: null, status: 'pending', report: [] }) });
        const wrapper = mountCard('do');
        await flushPromises();

        expect(selects(wrapper)[0].props('modelValue')).toBe('local');
        expect(selects(wrapper)[1].props('modelValue')).toBe('do');

        await wrapper.find('[data-test="verify"]').trigger('click');
        await flushPromises();

        expect(post).toHaveBeenCalledWith('/settings/storage-migration/verify', { disk: 'do' });
        expect(wrapper.emitted('started')).toBeUndefined();
        expect(wrapper.find('[data-test="active"]').text()).toContain('sk-storage.ui.active_verify');
    });

    it('shows the translated engine reason on a 422', async () => {
        get.mockResolvedValue(payload());
        post.mockRejectedValue(
            new ApiError(422, {
                success: false,
                status: 422,
                message: 'Unprocessable',
                data: null,
                errors: { reason: 'visibility_mismatch' } as unknown as Record<string, string[]>,
            }),
        );
        const wrapper = mountCard();
        await flushPromises();

        await selects(wrapper)[1].vm.$emit('update:modelValue', 'do');
        await wrapper.find('[data-test="verify"]').trigger('click');
        await flushPromises();

        expect(post).toHaveBeenCalledWith('/settings/storage-migration/verify', { disk: 'do' });
        expect(wrapper.find('[data-test="action-error"]').text()).toBe('sk-storage.reason.visibility_mismatch');
    });

    it('re-reads the disks through the exposed load() after the storage settings are saved', async () => {
        get.mockResolvedValueOnce(payload()).mockResolvedValueOnce(
            payload({ disks: payload().disks.map((disk) => ({ ...disk, configured: true })) }),
        );
        const wrapper = mountCard();
        await flushPromises();
        expect(option(selects(wrapper)[1], 'r2')?.disabled).toBe(true);

        await (wrapper.vm as unknown as { load: () => Promise<void> }).load();
        await flushPromises();

        expect(get).toHaveBeenCalledTimes(2);
        expect(option(selects(wrapper)[1], 'r2')?.disabled).toBe(false);
        // The user's selection survives the refresh.
        expect(selects(wrapper)[0].props('modelValue')).toBe('local');
    });
});
