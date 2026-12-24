import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key, getActiveLanguage: () => 'en' }));

import SkActivityList from '../widgets/SkActivityList.vue';
import SkDonutChart from '../widgets/SkDonutChart.vue';
import SkLineChart from '../widgets/SkLineChart.vue';
import SkSparkline from '../widgets/SkSparkline.vue';
import SkStatCard from '../widgets/SkStatCard.vue';
import { linePaths, niceTicks, seriesColor } from '../widgets/widgets';

describe('chart math', () => {
    it('builds an axis from round numbers that contains zero', () => {
        expect(niceTicks([38, 104])).toEqual([0, 20, 40, 60, 80, 100, 120]);
        expect(niceTicks([-12, 7])).toEqual([-15, -10, -5, 0, 5, 10]);
        expect(niceTicks([0.1, 0.3])).toEqual([0, 0.1, 0.2, 0.3]);
        expect(niceTicks([0, 0])[0]).toBe(0);
        expect(niceTicks([]).every(Number.isFinite)).toBe(true);
    });

    it('breaks the line at a missing value and closes each area on zero', () => {
        const { line, area } = linePaths([0, 10, null, 10, 0], 0, 10);
        expect(line).toBe('M0,100 L25,0 M75,0 L100,100');
        expect(area).toBe('M0,100 L25,0 L25,100 L0,100 Z M75,0 L100,100 L100,100 L75,100 Z');
        expect(linePaths([-10, 10], -10, 10).area).toContain('L100,50 L0,50 Z');
    });

    it('does not repeat a color past the sixth series', () => {
        expect(new Set([0, 1, 2, 3, 4, 5].map(seriesColor)).size).toBe(6);
        expect(seriesColor(6)).toBe('gray');
    });
});

describe('SkSparkline', () => {
    it.each([[[]], [[5]], [[5, 5, 5]], [[1, 2, 3]]])('draws %j without broken coordinates', (values) => {
        const html = mount(SkSparkline, { props: { values } }).html();
        expect(html).not.toMatch(/NaN|Infinity|undefined/);
        expect(html.includes('<path')).toBe(values.length > 0);
    });
});

describe('SkStatCard', () => {
    it('formats a number and keeps a string as given', () => {
        expect(mount(SkStatCard, { props: { label: 'Users', value: 3842 } }).text()).toContain('3,842');
        expect(mount(SkStatCard, { props: { label: 'Revenue', value: '$1' } }).text()).toContain('$1');
    });

    it('colors a fall as good only when lower is better', () => {
        const card = (lowerIsBetter: boolean) =>
            mount(SkStatCard, {
                props: { label: 'Errors', value: 3, delta: '-2%', trend: 'down', lowerIsBetter },
            }).html();
        expect(card(false)).toContain('text-rose-700');
        expect(card(true)).toContain('text-emerald-700');
    });
});

describe('SkDonutChart', () => {
    it('draws a full ring for a single segment', () => {
        const wrapper = mount(SkDonutChart, { props: { segments: [{ label: 'All', value: 7 }] } });
        const [dash, length] = wrapper.get('circle').attributes('stroke-dasharray')!.split(' ').map(Number);
        expect(dash).toBeCloseTo(length);
        expect(wrapper.text()).toContain('100%');
    });

    it('skips zero and negative values and says so when nothing is left', () => {
        const segments = [
            { label: 'A', value: 3 },
            { label: 'B', value: 0 },
            { label: 'C', value: -4 },
        ];
        expect(mount(SkDonutChart, { props: { segments } }).findAll('circle')).toHaveLength(1);

        const empty = mount(SkDonutChart, { props: { segments: [{ label: 'A', value: 0 }] } });
        expect(empty.find('svg').exists()).toBe(false);
        expect(empty.text()).toBe('sk-common.no_records');
    });
});

describe('SkLineChart', () => {
    const props = {
        label: 'Revenue',
        labels: ['Jan', 'Feb', 'Mar'],
        series: [
            { label: 'This year', values: [10, 20, null] },
            { label: 'Last year', values: [5, 6, 7], muted: true },
        ],
    };

    it('reads out the values of a point with the arrow keys', async () => {
        const wrapper = mount(SkLineChart, { props });
        const plot = wrapper.get('[role="group"]');
        const tooltip = () => wrapper.find('[data-sk-chart-tooltip]');

        expect(tooltip().exists()).toBe(false);
        await plot.trigger('focus');
        expect(tooltip().text()).toMatch(/^Mar.*–.*This year.*7.*Last year$/s);
        await plot.trigger('keydown', { key: 'ArrowLeft' });
        expect(tooltip().text()).toMatch(/^Feb.*20.*6/s);
        await plot.trigger('keydown', { key: 'Escape' });
        expect(tooltip().exists()).toBe(false);
    });

    it('offers every number as a table', () => {
        const rows = mount(SkLineChart, { props }).findAll('tbody tr');
        expect(rows).toHaveLength(3);
        expect(rows[1].findAll('td').map((cell) => cell.text())).toEqual(['20', '6']);
    });

    it('shows a text instead of an empty chart', () => {
        const wrapper = mount(SkLineChart, { props: { label: 'Revenue', labels: [], series: [] } });
        expect(wrapper.find('svg').exists()).toBe(false);
        expect(wrapper.text()).toBe('sk-common.no_records');
    });

    it('draws a single point', () => {
        const html = mount(SkLineChart, {
            props: { label: 'Revenue', labels: ['Jan'], series: [{ label: 'A', values: [4] }] },
        }).html();
        expect(html).not.toMatch(/NaN|Infinity/);
        expect(html).toContain('M50,');
    });
});

describe('SkActivityList', () => {
    it('joins the parts of an entry with spaces', () => {
        const items = [{ icon: 'pi pi-user', actor: 'Ada', text: 'placed an order', target: '#12', time: '2 min ago' }];
        expect(mount(SkActivityList, { props: { items } }).get('li p').text()).toBe('Ada placed an order #12');
        expect(mount(SkActivityList, { props: { items: [] } }).text()).toBe('sk-common.no_records');
    });
});
