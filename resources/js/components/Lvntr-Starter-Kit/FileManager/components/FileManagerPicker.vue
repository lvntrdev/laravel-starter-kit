<script setup lang="ts">
    import { computed, ref } from 'vue';
    import ProgressSpinner from 'primevue/progressspinner';
    import { useDialog } from '@/composables/useDialog';
    import FileManager from '../FileManager.vue';
    import type { FileItem } from '../types';

    /**
     * The full File Manager (folders, new folder, upload, move, rename, search,
     * favorites, trash) in pick mode: a file click hands the file to `onPick`
     * (awaited) and closes — unless `onPick` returns `false`. Used by the editor's
     * image button and by `FB.fileUpload().fileManager()`. Hosts that render it in
     * their own `<Dialog>` pass `onClose`; without it the global `useDialog`
     * dialog is closed (legacy `EditorImagePicker` usage).
     */
    interface Props {
        context: string;
        contextId?: string | number | null;
        /** Folder opened first — null/omitted opens the root. */
        folderId?: string | null;
        /** `<input accept>` syntax (`image/*`, `.pdf`, `application/pdf`); unset = every file. */
        accept?: string | null;
        /** @deprecated Use `accept`. Exact MIME list, kept for `EditorImagePicker` callers. */
        acceptedMimes?: string[];
        /** Return `false` to keep the picker open (e.g. the file was rejected). */
        onPick: (file: FileItem) => void | boolean | Promise<void | boolean>;
        onClose?: () => void;
    }

    const props = withDefaults(defineProps<Props>(), {
        contextId: null,
        folderId: null,
        accept: null,
        acceptedMimes: undefined,
        onClose: undefined,
    });

    const dialog = useDialog();
    const picking = ref(false);

    const acceptRules = computed<string[] | undefined>(() => {
        const pattern = props.accept ?? props.acceptedMimes?.join(',');
        return pattern ? pattern.split(',').map((rule) => rule.trim()).filter(Boolean) : undefined;
    });

    async function pick(file: FileItem): Promise<void> {
        if (picking.value) return;
        picking.value = true;
        try {
            if ((await props.onPick(file)) === false) return;
            (props.onClose ?? dialog.close)();
        } finally {
            picking.value = false;
        }
    }
</script>

<template>
    <div class="relative flex h-[min(75vh,680px)] min-h-[360px] flex-col">
        <FileManager
            :context="context"
            :context-id="contextId != null ? String(contextId) : null"
            :initial-folder-id="folderId"
            :accepted-mimes="acceptRules"
            pick-mode
            @pick="pick"
        />
        <div
            v-if="picking"
            class="absolute inset-0 z-10 flex items-center justify-center rounded-lg bg-surface-0/70 dark:bg-surface-900/70"
        >
            <ProgressSpinner style="width: 2rem; height: 2rem" stroke-width="4" />
        </div>
    </div>
</template>
