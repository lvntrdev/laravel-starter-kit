import { describe, it, expect, vi, beforeEach } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

/**
 * FileManagerPicker = the real FileManager in pick mode. Locks in the two
 * things pick mode changes: a file click picks (instead of previewing) and
 * files outside `accept` are not offered.
 */

const apiGet = vi.fn();
const dialogClose = vi.fn();

vi.mock('@/composables/useApi', () => ({
    useApi: () => ({ get: apiGet, post: vi.fn(), patch: vi.fn(), put: vi.fn(), delete: vi.fn() }),
}));
vi.mock('@/composables/useCsrf', () => ({ getXsrfToken: () => 'token' }));
vi.mock('@/composables/useBasePath', () => ({ withBasePath: (p: string) => p }));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ({ confirmDelete: vi.fn(), confirmAction: vi.fn() }),
}));
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ open: vi.fn(), close: dialogClose }) }));
vi.mock('@/composables/useImageLightbox', () => ({ useImageLightbox: () => ({ open: vi.fn() }) }));
vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props: {} }) }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('laravel-vue-i18n', () => ({ trans: (k: string) => k }));

const { default: FileManagerPicker } = await import('../../components/FileManagerPicker.vue');
const { default: FileGrid } = await import('../../components/FileGrid.vue');

function file(id: number, fileName: string, mime: string) {
    return {
        id,
        uuid: null,
        name: fileName.replace(/\.[^.]+$/, ''),
        file_name: fileName,
        mime_type: mime,
        size: 10,
        folder_id: null,
        url: `/preview/${id}`,
        created_at: null,
    };
}

describe('FileManagerPicker', () => {
    beforeEach(() => {
        dialogClose.mockReset();
        apiGet.mockImplementation(async (url: string) =>
            url.startsWith('/file-manager/tree')
                ? { tree: [{ id: 'f1', parent_id: null, name: 'Docs', children: [] }] }
                : {
                      folder: null,
                      folders: [{ id: 'f1', parent_id: null, name: 'Docs' }],
                      files: [file(1, 'photo.png', 'image/png'), file(2, 'report.pdf', 'application/pdf')],
                      stats: { file_count: 2, total_size: 20 },
                  },
        );
    });

    function mountPicker(onPick = vi.fn()) {
        const wrapper = mount(FileManagerPicker, {
            props: { context: 'global', accept: 'image/*', onPick },
            global: {
                mocks: { $t: (k: string) => k },
                stubs: { ContextMenu: true, Dialog: true, FilePreviewModal: true, FileDetailsDialog: true },
                directives: { tooltip: {} },
            },
            attachTo: document.body,
        });
        return { wrapper, onPick };
    }

    it('shows folders and only the files matching accept', async () => {
        const { wrapper } = mountPicker();
        await flushPromises();

        expect(wrapper.find('[data-fm-key="folder:f1"]').exists()).toBe(true);
        expect(wrapper.find('[data-fm-key="file:1"]').exists()).toBe(true);
        expect(wrapper.find('[data-fm-key="file:2"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('selects only the files it shows, so a bulk action cannot reach hidden ones', async () => {
        const { wrapper } = mountPicker();
        await flushPromises();

        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'a', ctrlKey: true }));
        await flushPromises();

        const isSelected = wrapper.getComponent(FileGrid).props('isSelected');
        expect(isSelected('folder', 'f1')).toBe(true);
        expect(isSelected('file', 1)).toBe(true);
        expect(isSelected('file', 2)).toBe(false);
        wrapper.unmount();
    });

    it('a file click hands the file to onPick and closes', async () => {
        const { wrapper, onPick } = mountPicker();
        await flushPromises();

        await wrapper.get('[data-fm-key="file:1"]').trigger('click');
        await flushPromises();

        expect(onPick).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }));
        expect(dialogClose).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });

    it('stays open when onPick returns false', async () => {
        const { wrapper } = mountPicker(vi.fn(() => false));
        await flushPromises();

        await wrapper.get('[data-fm-key="file:1"]').trigger('click');
        await flushPromises();

        expect(dialogClose).not.toHaveBeenCalled();
        wrapper.unmount();
    });
});
