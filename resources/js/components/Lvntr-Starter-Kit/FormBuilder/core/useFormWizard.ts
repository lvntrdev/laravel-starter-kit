import { computed, onScopeDispose, ref, watch } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import { withBasePath } from '@/composables/useBasePath';
import { getXsrfToken } from '@/composables/useCsrf';
import type { FieldConfig, FormBuilderConfig, FormStepConfig, SectionFieldConfig } from './types';

/** Fields that carry no value of their own, so there is nothing to check on the server. */
const VALUELESS_TYPES = new Set(['title', 'slot', 'section']);

export interface WizardStep extends FormStepConfig {
    /** The step's own fields, sections not opened. */
    fields: FieldConfig[];
    /** 1-based place among the shown steps, `null` while the step is skipped. */
    position: number | null;
    /** Whether the user may open the step from the step bar. */
    open: boolean;
}

interface FormWizardOptions {
    config: () => FormBuilderConfig;
    /** Top-level fields as SkForm renders them. */
    fields: () => FieldConfig[];
    isVisible: (field: FieldConfig) => boolean;
    isReadOnly: () => boolean;
    isEditMode: () => boolean;
    /** False while remote data is still missing, when field visibility is not final. */
    isReady: () => boolean;
    /** Current values in the shape the submit sends. */
    payload: () => Record<string, unknown>;
    errors: () => Record<string, string>;
    setErrors: (errors: Record<string, string>) => void;
    /** Never called with an empty list. */
    clearErrors: (keys: string[]) => void;
    /** The step could not be checked: no network, no answer from the validator, unknown status. */
    onCheckFailed: () => void;
}

export interface FormWizard {
    isWizard: ComputedRef<boolean>;
    steps: ComputedRef<WizardStep[]>;
    /** Key of the active step, `''` on a form without steps. */
    activeStep: ComputedRef<string>;
    isFirstStep: ComputedRef<boolean>;
    /** True on a form without steps, so a host can show its save button on `isLastStep` alone. */
    isLastStep: ComputedRef<boolean>;
    checking: Ref<boolean>;
    next: () => Promise<void>;
    previous: () => void;
    open: (key: string) => void;
    /** Back to the first step, with every step unvisited again. */
    restart: () => void;
    /** Drop a running step check; its answer is ignored. */
    cancelCheck: () => void;
    openFirstError: () => void;
}

/** `items` owns `items` and `items.0.price`, but not `items_total`. */
function belongsTo(errorKey: string, fieldKey: string): boolean {
    return errorKey === fieldKey || errorKey.startsWith(`${fieldKey}.`);
}

/** Step state and the server-side step check of a multi-step form. Inert without `config.steps`. */
export function useFormWizard(options: FormWizardOptions): FormWizard {
    // ── Steps ─────────────────────────────────────────────────────────────────

    /** The step's leaf fields, sections opened. `visibleOnly` leaves out what the user cannot see. */
    function leaves(fields: FieldConfig[], visibleOnly: boolean): FieldConfig[] {
        return fields.flatMap((field) => {
            if (visibleOnly && (field.hidden || !options.isVisible(field))) return [];
            return field.type === 'section' ? leaves((field as SectionFieldConfig).fields, visibleOnly) : [field];
        });
    }

    const isWizard = computed(() => !!options.config().steps?.length);

    const allSteps = computed(() => {
        const byKey = new Map(options.fields().map((field) => [field.key, field]));
        return (options.config().steps ?? []).map((step) => ({
            ...step,
            fields: step.fieldKeys.flatMap((key) => byKey.get(key) ?? []),
        }));
    });

    const shownSteps = computed(() => allSteps.value.filter((step) => leaves(step.fields, true).length > 0));

    /** The step the form was last sent to; `''` until the first step is known. */
    const requestedStep = ref('');
    const visited = ref<Set<string>>(new Set());

    const activeStep = computed(() => {
        const shown = shownSteps.value;
        const place = allSteps.value.findIndex((step) => step.key === requestedStep.value);
        if (place === -1) return shown[0]?.key ?? '';
        // A step that lost its last visible field hands over to the one after it.
        const shownKeys = new Set(shown.map((step) => step.key));
        const following = allSteps.value.slice(place).find((step) => shownKeys.has(step.key));
        return (following ?? shown[shown.length - 1])?.key ?? '';
    });

    const activeIndex = computed(() => shownSteps.value.findIndex((step) => step.key === activeStep.value));
    const isFirstStep = computed(() => activeIndex.value <= 0);
    const isLastStep = computed(() => activeIndex.value === shownSteps.value.length - 1);

    const steps = computed<WizardStep[]>(() => {
        const everyStepOpen = options.isEditMode() || options.isReadOnly();
        return allSteps.value.map((step) => {
            const index = shownSteps.value.findIndex((shown) => shown.key === step.key);
            return {
                ...step,
                position: index === -1 ? null : index + 1,
                open: index !== -1 && (everyStepOpen || index <= activeIndex.value || visited.value.has(step.key)),
            };
        });
    });

    function open(key: string): void {
        if (key === activeStep.value || !shownSteps.value.some((step) => step.key === key)) return;
        cancelCheck();
        visited.value = new Set([...visited.value, activeStep.value, key]);
        requestedStep.value = key;
    }

    function restart(): void {
        cancelCheck();
        visited.value = new Set();
        requestedStep.value = '';
    }

    // Hold on to the first step once the values are in: an earlier step that
    // appears later must not pull the user back to it.
    watch(
        () => isWizard.value && options.isReady() && requestedStep.value === '',
        (settled) => {
            if (settled) requestedStep.value = activeStep.value;
        },
        { immediate: true, flush: 'post' },
    );

    watch(() => options.config().dataUrl, restart);

    // ── Step check ────────────────────────────────────────────────────────────

    const checking = ref(false);
    /** Identifies the running check; an answer to an older one is dropped. */
    let checkSeq = 0;

    function cancelCheck(): void {
        checkSeq++;
        checking.value = false;
    }

    onScopeDispose(cancelCheck);

    /** The current values as the check sends them: files stay behind, only the save checks those. */
    function checkBody(): string {
        const fileKeys = leaves(options.fields(), false)
            .filter((field) => field.type === 'file-upload')
            .map((field) => field.key);
        return JSON.stringify(
            Object.fromEntries(Object.entries(options.payload()).filter(([key]) => !fileKeys.includes(key))),
        );
    }

    /**
     * Runs the submit route's own validation for the given fields and returns the
     * errors. Throws when the answer did not come from the validator.
     *
     * Plain `fetch`, not `useApi`: an older copy of that file in a consumer app has
     * no way to pass headers, and without them this request would save the record.
     */
    async function requestErrors(fieldKeys: string[], body: string): Promise<Record<string, string>> {
        const { url, method } = options.config().submit!;
        const headers: Record<string, string> = {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            Precognition: 'true',
            // Laravel matches one segment per `*`; three levels reach a list inside a repeater row.
            'Precognition-Validate-Only': fieldKeys
                .flatMap((key) => [key, `${key}.*`, `${key}.*.*`, `${key}.*.*.*`])
                .join(','),
        };
        const token = getXsrfToken();
        if (token) headers['X-XSRF-TOKEN'] = token;

        // `fetch` upper-cases post and put, but sends `patch` as written.
        const response = await fetch(withBasePath(url), {
            method: method.toUpperCase(),
            headers,
            credentials: 'same-origin',
            // The page behind a redirect (expired password, lost session) also answers 204
            // to this header, without having looked at the values.
            redirect: 'error',
            body,
        });

        if (response.headers.get('Precognition') !== 'true') throw new Error('Not a validation answer');
        if (response.status === 204) return {};
        if (response.status !== 422) throw new Error(`Unexpected status ${response.status}`);

        const { errors } = (await response.json()) as { errors: Record<string, string[] | string> };
        return Object.fromEntries(
            Object.entries(errors).map(([key, message]) => [key, Array.isArray(message) ? message[0] : message]),
        );
    }

    function clearErrorsOf(fieldKeys: string[]): void {
        const keys = Object.keys(options.errors()).filter((error) => fieldKeys.some((key) => belongsTo(error, key)));
        if (keys.length > 0) options.clearErrors(keys);
    }

    async function next(): Promise<void> {
        const step = shownSteps.value[activeIndex.value];
        if (checking.value || !step || isLastStep.value) return;

        const fieldKeys = leaves(step.fields, true)
            .filter((field) => !VALUELESS_TYPES.has(field.type) && field.type !== 'file-upload')
            .map((field) => field.key);

        if (options.config().validateSteps !== false && !options.isReadOnly() && fieldKeys.length > 0) {
            const seq = ++checkSeq;
            const body = checkBody();
            checking.value = true;
            let errors: Record<string, string> | null = null;
            try {
                errors = await requestErrors(fieldKeys, body);
            } catch {
                // Reported below, unless the check was dropped meanwhile.
            }
            if (seq !== checkSeq) return;
            checking.value = false;

            if (!errors) {
                options.onCheckFailed();
                return;
            }
            // The step was left behind while the check ran (its fields disappeared).
            if (activeStep.value !== step.key) return;
            // The user kept typing: the answer is about older values, so ask again.
            if (checkBody() !== body) return next();
            // Rules can report fields of other steps; those must not hold this one back.
            const own = Object.entries(errors).filter(([error]) => fieldKeys.some((key) => belongsTo(error, key)));
            if (own.length > 0) {
                clearErrorsOf(fieldKeys);
                options.setErrors(Object.fromEntries(own));
                return;
            }
            // A file's error stays: this check did not look at the file.
            clearErrorsOf(
                leaves(step.fields, false)
                    .filter((field) => field.type !== 'file-upload')
                    .map((field) => field.key),
            );
        }

        const target = shownSteps.value[activeIndex.value + 1];
        if (target) open(target.key);
    }

    function previous(): void {
        const target = shownSteps.value[activeIndex.value - 1];
        if (target) open(target.key);
    }

    function openFirstError(): void {
        const errors = Object.keys(options.errors());
        const target = shownSteps.value.find((step) =>
            leaves(step.fields, true).some((field) => errors.some((error) => belongsTo(error, field.key))),
        );
        if (target) open(target.key);
    }

    return {
        isWizard,
        steps,
        activeStep,
        isFirstStep,
        isLastStep,
        checking,
        next,
        previous,
        open,
        restart,
        cancelCheck,
        openFirstError,
    };
}
