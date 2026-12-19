<script setup lang="ts">
    /**
     * SkImpersonationBanner
     *
     * Fixed top bar shown while the session is impersonating another user
     * (`impersonation` shared prop, vendor-side). Renders nothing otherwise.
     * Its rendered height is published as `--sk-impersonation-h` on <html> so
     * the hosting layout can push its shell below the bar; the variable is
     * removed again when the bar leaves the DOM.
     *
     * Raw markup rather than PrimeVue Message: a full-bleed, viewport-fixed app
     * bar is not what Message's rounded inline box expresses.
     */
    import { router, usePage } from '@inertiajs/vue3';
    import { trans } from 'laravel-vue-i18n';
    import Button from 'primevue/button';
    import { computed, onBeforeUnmount, ref, watch } from 'vue';
    import { withBasePath } from '@/composables/useBasePath';

    defineOptions({ name: 'SkImpersonationBanner' });

    interface ImpersonationProp {
        active?: boolean;
        impersonator?: { id: string | number; name: string } | null;
    }

    // Vendor route `impersonation.leave` (src/routes/impersonation.php); library
    // code never imports the app's Wayfinder output.
    const LEAVE_URL = '/impersonation/leave';
    const HEIGHT_VAR = '--sk-impersonation-h';

    const page = usePage();

    const state = computed(() => page.props.impersonation as ImpersonationProp | undefined);
    const active = computed(() => state.value?.active === true);
    const targetName = computed(
        () => (page.props.auth as { user?: { full_name?: string } | null } | undefined)?.user?.full_name ?? '',
    );
    const impersonatorName = computed(() => state.value?.impersonator?.name ?? '');

    const message = computed(() =>
        trans('sk-impersonation.banner', { name: targetName.value, impersonator: impersonatorName.value }),
    );

    // "Return to my account (Ada Admin)" — names whose account the button restores.
    const leaveLabel = computed(() => {
        const label = trans('sk-impersonation.leave');
        return impersonatorName.value ? `${label} (${impersonatorName.value})` : label;
    });

    const leaving = ref(false);

    function leave(): void {
        if (leaving.value) return;
        leaving.value = true;
        router.post(withBasePath(LEAVE_URL), {}, { onFinish: () => (leaving.value = false) });
    }

    // ── Height publishing ──
    const barRef = ref<HTMLElement | null>(null);
    let observer: ResizeObserver | null = null;

    function publish(el: HTMLElement): void {
        const height = el.offsetHeight;
        if (height > 0) document.documentElement.style.setProperty(HEIGHT_VAR, `${height}px`);
    }

    function release(): void {
        observer?.disconnect();
        observer = null;
        if (typeof document !== 'undefined') document.documentElement.style.removeProperty(HEIGHT_VAR);
    }

    // Template refs are assigned after render, so this never runs during SSR.
    // The bar wraps on narrow screens; the observer keeps the offset in step.
    watch(barRef, (el) => {
        release();
        if (!el) return;
        publish(el);
        if (typeof ResizeObserver !== 'undefined') {
            observer = new ResizeObserver(() => publish(el));
            observer.observe(el);
        }
    });

    onBeforeUnmount(release);
</script>

<template>
  <div
    v-if="active"
    ref="barRef"
    role="alert"
    class="fixed inset-x-0 top-0 z-50 flex min-h-10 flex-wrap items-center justify-center gap-x-4 gap-y-1 border-b border-amber-200 bg-amber-50 px-4 py-1.5 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200"
  >
    <span class="flex items-center gap-2 font-medium">
      <i
        class="pi pi-eye"
        aria-hidden="true"
      />
      <span data-test="impersonation-message">{{ message }}</span>
    </span>
    <Button
      size="small"
      severity="warn"
      icon="pi pi-sign-out"
      :label="leaveLabel"
      :loading="leaving"
      data-test="impersonation-leave"
      @click="leave"
    />
  </div>
</template>
