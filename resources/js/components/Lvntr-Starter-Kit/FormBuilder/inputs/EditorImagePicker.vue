<script setup lang="ts">
    import FileManagerPicker from '../../FileManager/components/FileManagerPicker.vue';
    import type { FileItem } from '../../FileManager/types';

    /** @deprecated Use `FileManagerPicker`. Keeps the old import path and the images-only default. */
    interface Props {
        context: string;
        contextId?: string | number | null;
        folderId?: string | null;
        acceptedMimes?: string[];
        onPick: (file: FileItem) => void;
    }

    withDefaults(defineProps<Props>(), {
        contextId: null,
        folderId: null,
        acceptedMimes: () => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
    });
</script>

<template>
    <FileManagerPicker
        :context="context"
        :context-id="contextId"
        :folder-id="folderId"
        :accepted-mimes="acceptedMimes"
        :on-pick="onPick"
    />
</template>
