// resources/js/composables/useCommandPalette.ts

/**
 * Open state of the admin command palette (Cmd/Ctrl+K).
 *
 * The state is module-level, so the layout that renders the palette, the topbar
 * trigger and the palette itself share one `isOpen`. It is only written from
 * client-side code (the keyboard listener, clicks), never during SSR.
 *
 * Only a caller passing `{ shortcut: true }` (the admin layout) installs the
 * keyboard shortcut, and the listener is ref-counted: exactly ONE `keydown`
 * listener exists however many layouts are mounted. The layout is rendered
 * inside each page, so on an Inertia visit the next page's layout can mount
 * before the previous one unmounts. Outside the admin layout Ctrl+K keeps its
 * browser meaning (address-bar search in some browsers).
 *
 * Usage:
 *   useCommandPalette({ shortcut: true });             // AdminLayout — installs Cmd/Ctrl+K
 *   const { openPalette } = useCommandPalette();       // any trigger button
 *   const { isOpen, closePalette } = useCommandPalette(); // the palette
 */

import type { Ref } from 'vue';
import { onMounted, onUnmounted, readonly, ref } from 'vue';

/** One palette entry. `label`/`group`/`keywords` are display text (already translated). */
export interface CommandItem {
    id: string;
    label: string;
    group: string;
    icon?: string;
    /** Inertia-visited on select when no `action` is given. */
    href?: string;
    action?: () => void;
    /** Extra search terms, matched like the label. */
    keywords?: string[];
}

export interface UseCommandPaletteOptions {
    /** Install the Cmd/Ctrl+K listener for as long as the calling component is mounted. */
    shortcut?: boolean;
}

export interface UseCommandPaletteReturn {
    isOpen: Readonly<Ref<boolean>>;
    openPalette: () => void;
    closePalette: () => void;
    togglePalette: () => void;
}

const isOpen = ref(false);
let shortcutUsers = 0;

function openPalette(): void {
    isOpen.value = true;
}

function closePalette(): void {
    isOpen.value = false;
}

function togglePalette(): void {
    isOpen.value = !isOpen.value;
}

function onKeydown(event: KeyboardEvent): void {
    // An IME candidate window owns the keystroke (keyCode 229 covers Safari).
    if (event.isComposing || event.keyCode === 229) return;
    if (event.repeat || event.defaultPrevented) return;
    if (!(event.metaKey || event.ctrlKey) || event.altKey || event.shiftKey) return;
    if (event.key?.toLowerCase() !== 'k') return;

    event.preventDefault();
    togglePalette();
}

export function useCommandPalette(options: UseCommandPaletteOptions = {}): UseCommandPaletteReturn {
    if (options.shortcut) {
        onMounted(() => {
            shortcutUsers++;
            if (shortcutUsers === 1) window.addEventListener('keydown', onKeydown);
        });

        onUnmounted(() => {
            shortcutUsers = Math.max(0, shortcutUsers - 1);
            if (shortcutUsers === 0) window.removeEventListener('keydown', onKeydown);
        });
    }

    return {
        isOpen: readonly(isOpen),
        openPalette,
        closePalette,
        togglePalette,
    };
}
