import type { ComputedRef, InjectionKey } from 'vue';
import type { RenderCtx } from '../SkFormFieldRenderer.vue';

/**
 * SkForm provides its root render context so an input nested under
 * SkFormInput (which has no ctx of its own) — the repeater — can derive a
 * per-row ctx and render its children through SkFormFieldRenderer.
 */
export const SK_FORM_RENDER_CTX: InjectionKey<ComputedRef<RenderCtx>> = Symbol('SkFormRenderCtx');

export const colsClassMap: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'grid-cols-1 md:grid-cols-2',
    3: 'grid-cols-1 md:grid-cols-3',
    4: 'grid-cols-1 md:grid-cols-2 lg:grid-cols-4',
    5: 'grid-cols-1 md:grid-cols-5',
    6: 'grid-cols-1 md:grid-cols-6',
    7: 'grid-cols-1 md:grid-cols-7',
    8: 'grid-cols-1 md:grid-cols-8',
    9: 'grid-cols-1 md:grid-cols-9',
    10: 'grid-cols-1 md:grid-cols-10',
    11: 'grid-cols-1 md:grid-cols-11',
    12: 'grid-cols-1 md:grid-cols-12',
};

// Statik — Tailwind 4 JIT dinamik `col-span-${n}` purge eder. Bu map purge-safe.
export const colSpanClassMap: Record<number, string> = {
    1: 'md:col-span-1',   2: 'md:col-span-2',   3: 'md:col-span-3',
    4: 'md:col-span-4',   5: 'md:col-span-5',   6: 'md:col-span-6',
    7: 'md:col-span-7',   8: 'md:col-span-8',   9: 'md:col-span-9',
    10: 'md:col-span-10', 11: 'md:col-span-11', 12: 'md:col-span-12',
};
