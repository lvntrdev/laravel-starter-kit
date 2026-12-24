import { getActiveLanguage } from 'laravel-vue-i18n';

export type SkWidgetColor = 'primary' | 'indigo' | 'amber' | 'sky' | 'rose' | 'emerald' | 'violet' | 'gray';

export type SkTrend = 'up' | 'down' | 'flat';

export interface SkLineSeries {
    label: string;
    /** One value per chart label. `null` leaves a gap (e.g. months still to come). */
    values: Array<number | null>;
    color?: SkWidgetColor;
    /** Draw as a dashed gray comparison line (e.g. last year). */
    muted?: boolean;
}

export interface SkDonutSegment {
    label: string;
    value: number;
    color?: SkWidgetColor;
}

export interface SkActivityItem {
    id?: string | number;
    /** PrimeIcons class, e.g. `pi pi-user-plus`. */
    icon: string;
    color?: SkWidgetColor;
    actor?: string;
    text: string;
    target?: string;
    time?: string;
}

// Complete class names on purpose: Tailwind does not see interpolated ones.
/** Color of a mark; lines, areas and dots draw with `currentColor`. */
export const markClass: Record<SkWidgetColor, string> = {
    primary: 'text-primary-500',
    indigo: 'text-indigo-500',
    amber: 'text-amber-600',
    sky: 'text-sky-600',
    rose: 'text-rose-500',
    emerald: 'text-emerald-600',
    violet: 'text-violet-500',
    gray: 'text-surface-400 dark:text-surface-500',
};

/** Tinted icon badge. */
export const badgeClass: Record<SkWidgetColor, string> = {
    primary: 'bg-primary-500/10 text-primary-600 dark:text-primary-400',
    indigo: 'bg-indigo-500/10 text-indigo-600 dark:text-indigo-400',
    amber: 'bg-amber-500/10 text-amber-700 dark:text-amber-400',
    sky: 'bg-sky-500/10 text-sky-700 dark:text-sky-400',
    rose: 'bg-rose-500/10 text-rose-700 dark:text-rose-400',
    emerald: 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
    violet: 'bg-violet-500/10 text-violet-600 dark:text-violet-400',
    gray: 'bg-surface-500/10 text-surface-600 dark:text-surface-300',
};

// The order keeps neighbours apart for color-blind readers in light and dark mode.
const SERIES_COLORS: SkWidgetColor[] = ['indigo', 'amber', 'sky', 'rose', 'emerald', 'violet'];

/** Default color by position. Past the sixth it is gray: a repeated color would read as the same series. */
export function seriesColor(index: number): SkWidgetColor {
    return SERIES_COLORS[index] ?? 'gray';
}

export function formatNumber(value: number, options?: Intl.NumberFormatOptions): string {
    return new Intl.NumberFormat(getActiveLanguage() || undefined, options).format(value);
}

export function isNumber(value: number | null | undefined): value is number {
    return typeof value === 'number' && Number.isFinite(value);
}

/** Horizontal position of a point in percent; a single point sits in the middle. */
export function xAt(index: number, count: number): number {
    return count > 1 ? (index / (count - 1)) * 100 : 50;
}

/** Axis from round numbers that always contains zero. */
export function niceTicks(values: Array<number | null>, count = 4): number[] {
    const numbers = values.filter(isNumber);
    const min = Math.min(0, ...numbers);
    const max = Math.max(0, ...numbers);
    const rough = (max - min || 1) / count;
    const magnitude = 10 ** Math.floor(Math.log10(rough));
    const ratio = rough / magnitude;
    const step = (ratio >= 7 ? 10 : ratio >= 3 ? 5 : ratio >= 1.5 ? 2 : 1) * magnitude;
    const first = Math.floor(min / step);
    const last = Math.max(Math.ceil(max / step), first + 1);

    return Array.from({ length: last - first + 1 }, (_, i) => Number(((first + i) * step).toPrecision(12)));
}

/** SVG paths in a 100×100 box. A missing value ends the line and the next one starts a new piece. */
export function linePaths(values: Array<number | null>, min: number, max: number): { line: string; area: string } {
    const pieces: string[][] = [];
    const edges: Array<[number, number]> = [];
    let open = false;

    values.forEach((value, index) => {
        if (!isNumber(value)) {
            open = false;
            return;
        }
        const x = Number(xAt(index, values.length).toFixed(2));
        const y = Number((100 - ((value - min) / (max - min || 1)) * 100).toFixed(2));
        if (!open) {
            pieces.push([]);
            edges.push([x, x]);
            open = true;
        }
        pieces[pieces.length - 1].push(`${x},${y}`);
        edges[edges.length - 1][1] = x;
    });

    // A piece with one point repeats it: a zero-length line with round caps shows as a dot.
    const lines = pieces.map((points) => `M${(points.length > 1 ? points : [points[0], points[0]]).join(' L')}`);
    const base = Number((100 - ((Math.max(min, Math.min(0, max)) - min) / (max - min || 1)) * 100).toFixed(2));

    return {
        line: lines.join(' '),
        area: lines.map((line, i) => `${line} L${edges[i][1]},${base} L${edges[i][0]},${base} Z`).join(' '),
    };
}
