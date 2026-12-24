import { useApi } from '@/composables/useApi';
import { computed, reactive, ref } from 'vue';
import type { SavedView } from './savedViews';

/** The stored part of a view: everything but its name. */
export type ViewSnapshot = Omit<SavedView, 'name'>;

/** One view kept in the account, the user's own or shared by someone else. */
export interface ServerView {
    id: number;
    name: string;
    is_shared: boolean;
    is_own: boolean;
    can_delete: boolean;
    view: Partial<ViewSnapshot>;
}

/** Every `/datatable-views/{key}` endpoint answers with this list. */
interface ServerViewsAnswer {
    can_share: boolean;
    default_id: number | null;
    views: ServerView[];
}

/**
 * Views of one table kept in the user's account (`DB.table().savedViews({ server: key })`).
 * Call it in setup. `load()` and the writes never reject.
 */
export function useServerViews(key: string) {
    const api = useApi();
    const quietApi = useApi({ toast: false });
    const baseUrl = `/datatable-views/${encodeURIComponent(key)}`;

    const status = ref<'loading' | 'ready' | 'failed'>('loading');
    /** A write is running: its answer replaces the list, so the next one waits. */
    const busy = ref(false);
    const views = ref<ServerView[]>([]);
    const defaultId = ref<number | null>(null);
    const canShare = ref(false);
    const defaultView = computed(() => views.value.find((v) => v.id === defaultId.value));

    function accept(answer: ServerViewsAnswer): void {
        views.value = answer.views;
        defaultId.value = answer.default_id;
        canShare.value = answer.can_share;
    }

    /** A failure shows no toast: the table works without its views. */
    async function load(): Promise<void> {
        try {
            accept(await quietApi.get<ServerViewsAnswer>(baseUrl));
            status.value = 'ready';
        } catch {
            status.value = 'failed';
        }
    }

    /** True once the server has accepted the change; useApi has already shown a failure. */
    async function write(send: () => Promise<ServerViewsAnswer>): Promise<boolean> {
        if (busy.value) return false;
        busy.value = true;
        try {
            accept(await send());
            return true;
        } catch {
            return false;
        } finally {
            busy.value = false;
        }
    }

    return reactive({
        status,
        busy,
        views,
        defaultId,
        canShare,
        defaultView,
        load,
        save: (name: string, view: ViewSnapshot) => write(() => api.post(baseUrl, { name, view })),
        setDefault: (id: number | null) => write(() => api.put(`${baseUrl}/default`, { view_id: id })),
        share: (id: number, shared: boolean) => write(() => api.patch(`${baseUrl}/${id}`, { is_shared: shared })),
        remove: (id: number) => write(() => api.delete(`${baseUrl}/${id}`)),
    });
}
