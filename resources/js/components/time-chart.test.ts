import { expect, it } from 'vite-plus/test';
import { formatShortRange } from '../lib/time';
import { readingAt } from './time-chart';

it('selects each reading as the pointer moves and leaves missing buckets empty', () => {
    const points = [
        { t: 0, cpu: 1400 },
        { t: 900, cpu: 2700 },
        { t: 2700, cpu: 8200 },
    ];

    expect(readingAt(points, 899, 900)?.cpu).toBe(1400);
    expect(readingAt(points, 900, 900)?.cpu).toBe(2700);
    expect(readingAt(points, 1800, 900)).toBeUndefined();
    expect(readingAt(points, 2700, 900)?.cpu).toBe(8200);
    expect(readingAt(points, 3600, 900)).toBeUndefined();
});

it('shows the beginning and end of the bucket in the operating timezone', () => {
    const start = Date.parse('2026-12-18T05:30:00Z') / 1000;
    const label = formatShortRange(start, start + 900);

    expect(label).toContain('12:30');
    expect(label).toContain('12:45');
    expect(label).toContain('WIB');
});
