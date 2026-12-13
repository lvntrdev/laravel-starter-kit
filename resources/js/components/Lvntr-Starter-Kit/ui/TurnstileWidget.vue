<script setup lang="ts">
    import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
    import { usePage } from '@inertiajs/vue3';
    import { trans } from 'laravel-vue-i18n';

    interface Props {
        modelValue: string;
    }

    const props = defineProps<Props>();
    const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

    type CaptchaProvider = 'turnstile' | 'recaptcha';

    /**
     * Google reCAPTCHA v2 (explicit render) — typed locally on purpose: a global
     * declaration would have to live in the consumer-owned `env.d.ts`, which stays
     * stale on existing installs.
     */
    interface Grecaptcha {
        render: (container: string | HTMLElement, parameters: Record<string, unknown>) => number;
        reset: (widgetId?: number) => void;
    }

    const page = usePage<{
        turnstile?: { enabled: boolean; site_key: string | null };
        captchaProvider?: CaptchaProvider;
    }>();
    // Site key + enabled flag stay on `turnstile`; an absent provider prop means
    // a server that predates provider selection → Turnstile.
    const provider = computed<CaptchaProvider>(() =>
        page.props.captchaProvider === 'recaptcha' ? 'recaptcha' : 'turnstile',
    );
    const container = ref<HTMLDivElement | null>(null);
    // reCAPTCHA widget ids are numeric and start at 0 → always compare with `!== null`.
    const widgetId = ref<string | number | null>(null);
    const loadFailed = ref(false);

    const SCRIPT_ID = 'cf-turnstile-script';
    const SCRIPT_SRC = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

    const RECAPTCHA_SCRIPT_ID = 'google-recaptcha-script';
    const RECAPTCHA_SCRIPT_SRC = 'https://www.google.com/recaptcha/api.js?render=explicit';
    const RECAPTCHA_READY_TIMEOUT_MS = 10_000;
    const RECAPTCHA_POLL_MS = 100;

    let pollTimer: number | null = null;
    let unmounted = false;

    function getGrecaptcha(): Grecaptcha | undefined {
        return (window as unknown as { grecaptcha?: Grecaptcha }).grecaptcha;
    }

    function loadScript(): Promise<void> {
        return new Promise((resolve, reject) => {
            if (window.turnstile) {
                resolve();
                return;
            }
            const existing = document.getElementById(SCRIPT_ID) as HTMLScriptElement | null;
            if (existing) {
                existing.addEventListener('load', () => resolve(), { once: true });
                existing.addEventListener('error', () => reject(new Error('script-load-failed')), { once: true });
                return;
            }
            const s = document.createElement('script');
            s.id = SCRIPT_ID;
            s.src = SCRIPT_SRC;
            s.async = true;
            s.defer = true;
            s.onload = () => resolve();
            s.onerror = () => reject(new Error('script-load-failed'));
            document.head.appendChild(s);
        });
    }

    /**
     * `api.js` is only a bootstrap loader: neither its `load` event nor the
     * presence of `window.grecaptcha` means `render` is callable. Readiness is
     * polled (bounded) instead of using the `onload=` global callback, so a
     * second mount (Inertia navigation login → register, script tag already in
     * the DOM) resolves too. A blocked script (ad blocker, CSP) or a timeout
     * rejects → the caller shows the load-failed message.
     */
    function loadRecaptcha(): Promise<Grecaptcha> {
        return new Promise((resolve, reject) => {
            let failed = false;
            const markFailed = () => {
                failed = true;
            };

            const existing = document.getElementById(RECAPTCHA_SCRIPT_ID) as HTMLScriptElement | null;
            if (existing) {
                existing.addEventListener('error', markFailed, { once: true });
            } else if (typeof getGrecaptcha()?.render !== 'function') {
                const s = document.createElement('script');
                s.id = RECAPTCHA_SCRIPT_ID;
                s.src = RECAPTCHA_SCRIPT_SRC;
                s.async = true;
                s.defer = true;
                s.onerror = () => {
                    markFailed();
                    // Drop the dead tag so a later mount retries the download.
                    s.remove();
                };
                document.head.appendChild(s);
            }

            const startedAt = Date.now();
            const tick = () => {
                pollTimer = null;
                const g = getGrecaptcha();
                if (g && typeof g.render === 'function') {
                    resolve(g);
                    return;
                }
                if (failed || Date.now() - startedAt >= RECAPTCHA_READY_TIMEOUT_MS) {
                    reject(new Error('script-load-failed'));
                    return;
                }
                if (!unmounted) {
                    pollTimer = window.setTimeout(tick, RECAPTCHA_POLL_MS);
                }
            };
            tick();
        });
    }

    function onToken(token: string) {
        loadFailed.value = false;
        emit('update:modelValue', token);
    }

    function onError() {
        loadFailed.value = true;
        emit('update:modelValue', '');
    }

    function onExpired() {
        emit('update:modelValue', '');
    }

    async function renderTurnstile(el: HTMLElement, siteKey: string) {
        try {
            await loadScript();
        } catch {
            loadFailed.value = true;
            emit('update:modelValue', '');
            return;
        }

        if (!window.turnstile) {
            loadFailed.value = true;
            return;
        }

        try {
            widgetId.value = window.turnstile.render(el, {
                sitekey: siteKey,
                callback: onToken,
                'error-callback': onError,
                'expired-callback': onExpired,
            });
        } catch {
            loadFailed.value = true;
        }
    }

    async function renderRecaptcha(el: HTMLElement, siteKey: string) {
        let grecaptcha: Grecaptcha;
        try {
            grecaptcha = await loadRecaptcha();
        } catch {
            loadFailed.value = true;
            emit('update:modelValue', '');
            return;
        }

        if (unmounted) {
            return;
        }

        try {
            widgetId.value = grecaptcha.render(el, {
                sitekey: siteKey,
                callback: onToken,
                'expired-callback': onExpired,
                'error-callback': onError,
            });
        } catch {
            loadFailed.value = true;
        }
    }

    async function render() {
        const ts = page.props.turnstile;
        if (!container.value || !ts?.enabled || !ts.site_key) {
            return;
        }

        if (provider.value === 'recaptcha') {
            await renderRecaptcha(container.value, ts.site_key);
        } else {
            await renderTurnstile(container.value, ts.site_key);
        }
    }

    /** Reset the rendered widget; returns whether a widget was reset. */
    function resetWidget(): boolean {
        if (widgetId.value === null) {
            return false;
        }
        if (provider.value === 'recaptcha') {
            const grecaptcha = getGrecaptcha();
            if (!grecaptcha) {
                return false;
            }
            grecaptcha.reset(widgetId.value as number);
            return true;
        }
        if (!window.turnstile) {
            return false;
        }
        window.turnstile.reset(widgetId.value as string);
        return true;
    }

    function reset() {
        if (resetWidget()) {
            emit('update:modelValue', '');
        }
    }

    defineExpose({ reset, loadFailed });

    onMounted(render);
    onBeforeUnmount(() => {
        unmounted = true;
        if (pollTimer !== null) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }
        if (widgetId.value === null) {
            return;
        }
        if (provider.value === 'recaptcha') {
            // reCAPTCHA has no remove API — reset only; the container leaves with the component.
            try {
                getGrecaptcha()?.reset(widgetId.value as number);
            } catch {
                // Widget already gone with its iframe — nothing to clean up.
            }
            return;
        }
        if (window.turnstile) {
            window.turnstile.remove(widgetId.value as string);
        }
    });

    watch(
        () => props.modelValue,
        (val) => {
            if (!val) {
                resetWidget();
            }
        },
    );
</script>

<template>
    <div v-if="page.props.turnstile?.enabled" class="cf-turnstile-wrapper mt-2">
        <div ref="container" />
        <small v-if="loadFailed" class="auth-form__error" role="alert">
            {{ trans('sk-auth.turnstile.load_failed') }}
        </small>
    </div>
</template>
