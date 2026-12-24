import DatePicker from 'primevue/datepicker';
import type { ComponentOptions } from 'vue';

interface PickerState {
    showTime: boolean;
    timeOnly: boolean;
    showSeconds: boolean;
    hourFormat: string;
    pm: boolean;
    minDate?: Date | null;
    maxDate?: Date | null;
    $primevue: { config: { locale: { am: string; pm: string } } };
}

type Typed = Date | Date[] | null;

const original = DatePicker as unknown as ComponentOptions & {
    methods: {
        populateTime: (this: PickerState, value: Date, time: string, ampm?: string) => void;
        parseDateTime: (this: PickerState, text: string) => Date;
        isValidSelection: (this: PickerState, value: Typed) => boolean;
    };
};

/**
 * PrimeVue 4.5 lowercases the AM/PM part of a typed date-time without checking that
 * there is one. In 24-hour mode there never is: the error is swallowed and the typed
 * value never reaches the form. With that fixed, two more checks are needed, because
 * PrimeVue reads only the start of the text and compares only the day with the bounds.
 * Can go once PrimeVue handles it itself.
 */
export default {
    name: 'DatePicker',
    extends: original,
    methods: {
        populateTime(this: PickerState, value: Date, time: string, ampm?: string): void {
            original.methods.populateTime.call(this, value, time, ampm ?? '');
        },

        // "15:300" is not 15:30, and "03:30 PM" is not 03:30 in 24-hour mode.
        parseDateTime(this: PickerState, text: string): Date {
            if (this.showTime || this.timeOnly) {
                const { am, pm } = this.$primevue.config.locale;
                const endings = this.hourFormat === '12' ? ['am', 'pm', am.toLowerCase(), pm.toLowerCase()] : [''];
                const ending = text.replace(/^(?:.+? )?\d{2}:\d{2}(:\d{2})?/, '').trim().toLowerCase();
                if (!endings.includes(ending)) throw new Error('Invalid time');
            }
            // Parsing sets AM/PM on the open picker; an accepted value sets it again by itself.
            const pm = this.pm;
            try {
                return original.methods.parseDateTime.call(this, text);
            } finally {
                this.pm = pm;
            }
        },

        isValidSelection(this: PickerState, value: Typed): boolean {
            if (!original.methods.isValidSelection.call(this, value)) return false;
            if (value === null || !this.showTime || this.timeOnly) return true;

            // A field without seconds cannot be held to the seconds of its bounds.
            const step = this.showSeconds ? 1000 : 60_000;
            const at = (date: Date): number => Math.floor(date.getTime() / step);
            return [value].flat().every(
                (date) => (!this.minDate || at(date) >= at(this.minDate)) && (!this.maxDate || at(date) <= at(this.maxDate)),
            );
        },
    },
} as unknown as typeof DatePicker;
