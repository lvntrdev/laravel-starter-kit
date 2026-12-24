<script setup lang="ts">
    import { computed, nextTick, ref, watch } from 'vue';
    import type { ComponentPublicInstance } from 'vue';
    import Step from 'primevue/step';
    import StepList from 'primevue/steplist';
    import StepPanel from 'primevue/steppanel';
    import StepPanels from 'primevue/steppanels';
    import Stepper from 'primevue/stepper';
    import type { WizardStep } from './core/useFormWizard';

    /**
     * Step bar and panels of a multi-step SkForm. Every panel stays mounted and only
     * the active one is visible, so file inputs, editors and loaded select labels
     * survive a step change.
     */
    interface Props {
        steps: WizardStep[];
        /** Key of the active step. */
        activeStep: string;
    }

    const props = defineProps<Props>();

    const emit = defineEmits<{ open: [key: string] }>();

    defineSlots<{ default: (props: { step: WizardStep }) => unknown }>();

    const shownSteps = computed(() => props.steps.filter((step) => step.position !== null));

    // PrimeVue prints a step's value in its circle, so the value is the step's number and not its key.
    const activePosition = computed(() => props.steps.find((step) => step.key === props.activeStep)?.position ?? undefined);

    function handleOpen(position: string | number): void {
        const step = shownSteps.value.find((s) => s.position === position);
        if (step) emit('open', step.key);
    }

    const stepper = ref<ComponentPublicInstance | null>(null);

    watch(
        () => props.activeStep,
        async () => {
            // `v-show` reveals the panel at the very end of the update; a hidden panel takes no focus.
            await nextTick();
            const root = stepper.value?.$el as HTMLElement | undefined;
            const panels = Array.from(root?.querySelectorAll<HTMLElement>('[data-sk-step]') ?? []);
            panels.find((panel) => panel.dataset.skStep === props.activeStep)?.focus({ preventScroll: true });
            // A long step is left from its bottom; bring the bar back so the next one starts at its top.
            root?.querySelector('[data-pc-name="step"][data-p-active="true"]')?.scrollIntoView?.({
                block: 'nearest',
                inline: 'nearest',
            });
        },
    );
</script>

<template>
    <!--
        PrimeVue puts role="tablist" on the root, which also holds the panels. The role
        belongs to the list alone. `flex-[1_0_auto]` fills a tall dialog like the plain
        fields grid does, so the action bar stays at the bottom. PrimeVue's CSS layer beats
        plain utilities, hence the `!`.
    -->
    <Stepper
        ref="stepper"
        :value="activePosition"
        role="presentation"
        class="sk-fb__steps flex-[1_0_auto]"
        @update:value="handleOpen"
    >
        <StepList role="tablist" class="@container mb-5!">
            <Step
                v-for="step in shownSteps"
                :key="step.key"
                :value="step.position!"
                :disabled="!step.open"
                class="scroll-mt-20 @max-xl:gap-1! @max-xl:p-0!"
                :class="{ 'min-w-0': step.key === activeStep }"
                :pt="{
                    // PrimeVue marks the wrapper; an aria attribute there puts a non-tab inside the tablist.
                    root: { 'aria-current': undefined },
                    header: {
                        'aria-selected': step.key === activeStep,
                        class: ['@max-xl:p-1!', { 'min-w-0': step.key === activeStep }],
                    },
                    // Too narrow for every title: keep the active one, leave the rest to screen readers.
                    title: { class: step.key === activeStep ? undefined : '@max-xl:sr-only' },
                }"
            >
                {{ step.title ? $t(step.title) : '' }}
            </Step>
        </StepList>
        <StepPanels class="p-0!">
            <StepPanel
                v-for="step in steps"
                :key="step.key"
                :value="step.position ?? step.key"
                :data-sk-step="step.key"
                :aria-label="step.title ? $t(step.title) : undefined"
                tabindex="-1"
                class="bg-transparent! outline-none"
            >
                <p v-if="step.subtitle" class="mb-5 text-surface-500 dark:text-surface-400">{{ $t(step.subtitle) }}</p>
                <slot :step="step" />
            </StepPanel>
        </StepPanels>
    </Stepper>
</template>
