<script setup lang="ts">
    /**
     * SkSystemBanner
     *
     * The announcement from Settings > Announcement (`systemBanner` shared prop,
     * vendor-side). Sits in the normal flow under the admin header. Renders
     * nothing when there is no announcement to show.
     *
     * Closing it is remembered in this browser, per user, for this version of
     * the announcement only. The layout mounts again on every page, so this is a
     * labelled region and not a live one: it would be read out each time.
     */
    import { usePage } from '@inertiajs/vue3';
    import { trans } from 'laravel-vue-i18n';
    import { computed, onMounted, ref, watch } from 'vue';

    defineOptions({ name: 'SkSystemBanner' });

    interface SystemBannerProp {
        version: string;
        message: string;
        severity: 'info' | 'warn' | 'danger';
        dismissible: boolean;
    }

    const STYLES: Record<SystemBannerProp['severity'], { icon: string; bar: string }> = {
        info: {
            icon: 'pi pi-info-circle',
            bar: 'border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-900 dark:bg-blue-950 dark:text-blue-200',
        },
        warn: {
            icon: 'pi pi-exclamation-triangle',
            bar: 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200',
        },
        danger: {
            icon: 'pi pi-exclamation-circle',
            bar: 'border-red-200 bg-red-50 text-red-900 dark:border-red-900 dark:bg-red-950 dark:text-red-200',
        },
    };

    const page = usePage();

    const banner = computed(() => page.props.systemBanner as SystemBannerProp | null | undefined);
    const style = computed(() => STYLES[banner.value?.severity ?? 'info'] ?? STYLES.info);

    // On a shared computer each user closes it for themselves only.
    const storageKey = computed(() => {
        const userId = (page.props.auth as { user?: { id?: string | number } | null } | undefined)?.user?.id ?? '';
        return `sk-system-banner-closed:${userId}`;
    });

    // The server cannot know what this browser closed, so a closable banner waits
    // for the mount; a fixed one is part of the server-rendered page.
    const mounted = ref(false);
    const closed = ref<string | null>(null);

    function readClosed(): void {
        closed.value = null;
        try {
            closed.value = window.localStorage.getItem(storageKey.value);
        } catch {
            // Storage is blocked: show the banner.
        }
    }

    onMounted(() => {
        readClosed();
        mounted.value = true;
    });
    // Impersonation can change the user without a new mount.
    watch(storageKey, readClosed);

    const visible = computed(() => {
        if (!banner.value) return false;
        return !banner.value.dismissible || (mounted.value && closed.value !== banner.value.version);
    });

    function close(): void {
        const version = banner.value?.version ?? null;
        closed.value = version;
        if (version === null) return;
        try {
            window.localStorage.setItem(storageKey.value, version);
        } catch {
            // Storage is blocked: closed until the next page.
        }
    }
</script>

<template>
  <section
    v-if="visible && banner"
    :aria-label="trans('sk-setting.system_banner.region_label')"
    class="flex shrink-0 items-start gap-3 border-b px-6 py-2.5 text-sm"
    :class="style.bar"
    data-test="system-banner"
  >
    <i
      :class="style.icon"
      class="mt-0.5 shrink-0"
      aria-hidden="true"
    />
    <p class="max-h-32 min-w-0 flex-1 overflow-y-auto font-medium break-words whitespace-pre-line">{{ banner.message }}</p>
    <button
      v-if="banner.dismissible"
      type="button"
      class="-my-1 -mr-2 grid size-7 shrink-0 cursor-pointer place-items-center rounded hover:bg-black/5 focus-visible:outline-2 focus-visible:outline-current dark:hover:bg-white/10"
      :aria-label="trans('sk-setting.system_banner.dismiss')"
      data-test="system-banner-close"
      @click="close"
    >
      <i
        class="pi pi-times text-xs"
        aria-hidden="true"
      />
    </button>
  </section>
</template>
