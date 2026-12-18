import { useState } from 'react';
import type { PointerEvent } from 'react';
import { formatShort, formatTime } from '../lib/time';
import { cn } from '../lib/utils';

/** What the server sends: a window in epoch seconds and one point per bucket. */
export type Series<T> = {
    since: number;
    until: number;
    bucket: number;
    points: (T & { t: number })[];
};

export type ChartMark = { value: number; tone: 'warn' | 'crit' };

const WIDTH = 1000;
const HEIGHT = 200;
const PAD = 6;

const strokeTone = {
    base: 'stroke-fg-2',
    warn: 'stroke-warn',
    crit: 'stroke-crit',
} as const;

type Tone = keyof typeof strokeTone;

/**
 * A line over time, drawn as plain SVG. The line takes the color of the limit it has crossed, a break
 * in the line is a break in reporting, and dashed lines mark the limits. Hover or touch shows the
 * nearest reading. The chart is an image for assistive technology, so `label` must carry the facts.
 */
export default function TimeChart({
    series,
    value,
    domain,
    marks = [],
    format,
    label,
}: {
    series: Series<Record<string, number | null>>;
    /** The column to draw. */
    value: string;
    domain: [number, number];
    marks?: ChartMark[];
    format: (value: number) => string;
    label: string;
}) {
    const [hover, setHover] = useState<number | null>(null);
    const span = series.until - series.since;
    const x = (t: number) => ((t - series.since) / span) * WIDTH;
    const y = (v: number) =>
        HEIGHT -
        PAD -
        ((Math.min(Math.max(v, domain[0]), domain[1]) - domain[0]) /
            (domain[1] - domain[0])) *
            (HEIGHT - 2 * PAD);
    const toneOf = (v: number): Tone =>
        marks.reduce<Tone>(
            (tone, mark) =>
                v >= mark.value && (tone === 'base' || mark.tone === 'crit')
                    ? mark.tone
                    : tone,
            'base',
        );

    const points = series.points.filter(
        (point) => typeof point[value] === 'number',
    );
    // Neighbouring readings are joined unless a bucket or more is missing between them.
    const lines: { tone: Tone; path: string }[] = [];
    points.forEach((point, index) => {
        const here = point[value] as number;
        const before = points[index - 1];
        const joined =
            before !== undefined && point.t - before.t <= series.bucket * 1.5;
        const tone = toneOf(
            joined ? Math.max(here, before[value] as number) : here,
        );
        const start = joined && before ? before : point;
        const a = `${x(start.t + series.bucket / 2).toFixed(1)},${y(start[value] as number).toFixed(1)}`;
        const b = `${(x(point.t + series.bucket / 2) + (joined ? 0 : 3)).toFixed(1)},${y(here).toFixed(1)}`;
        const last = lines[lines.length - 1];
        if (joined && last !== undefined && last.tone === tone) {
            last.path += ' ' + b;
        } else {
            lines.push({ tone, path: a + ' ' + b });
        }
    });

    function move(event: PointerEvent<HTMLDivElement>) {
        const box = event.currentTarget.getBoundingClientRect();
        const t =
            series.since + ((event.clientX - box.left) / box.width) * span;
        let nearest: number | null = null;
        let best = Infinity;
        for (const point of points) {
            const distance = Math.abs(point.t + series.bucket / 2 - t);
            if (distance <= series.bucket && distance < best) {
                best = distance;
                nearest = point.t;
            }
        }
        setHover(nearest);
    }

    const shown = points.find((point) => point.t === hover);
    const shownLeft = shown
        ? (x(shown.t + series.bucket / 2) / WIDTH) * 100
        : 0;

    return (
        <div>
            <div
                className="relative touch-pan-y"
                onPointerMove={move}
                onPointerLeave={() => setHover(null)}
            >
                <svg
                    role="img"
                    aria-label={label}
                    viewBox={`0 0 ${WIDTH} ${HEIGHT}`}
                    preserveAspectRatio="none"
                    className="h-40 w-full"
                >
                    {[0, 0.5, 1].map((share) => (
                        <line
                            key={share}
                            x1={0}
                            x2={WIDTH}
                            y1={y(domain[0] + share * (domain[1] - domain[0]))}
                            y2={y(domain[0] + share * (domain[1] - domain[0]))}
                            className="stroke-line [vector-effect:non-scaling-stroke]"
                            strokeWidth={1}
                        />
                    ))}
                    {marks.map((mark) => (
                        <line
                            key={mark.tone}
                            x1={0}
                            x2={WIDTH}
                            y1={y(mark.value)}
                            y2={y(mark.value)}
                            strokeDasharray="4 4"
                            strokeWidth={1}
                            className={cn(
                                'opacity-70 [vector-effect:non-scaling-stroke]',
                                strokeTone[mark.tone],
                            )}
                        />
                    ))}
                    {lines.map((line, index) => (
                        <polyline
                            key={index}
                            points={line.path}
                            fill="none"
                            strokeWidth={1.5}
                            strokeLinejoin="round"
                            strokeLinecap="round"
                            className={cn(
                                '[vector-effect:non-scaling-stroke]',
                                strokeTone[line.tone],
                            )}
                        />
                    ))}
                </svg>
                <span
                    aria-hidden="true"
                    className="pointer-events-none absolute top-0 left-0 text-xs text-fg-3 tabular-nums"
                >
                    {format(domain[1])}
                </span>
                <span
                    aria-hidden="true"
                    className="pointer-events-none absolute bottom-0 left-0 text-xs text-fg-3 tabular-nums"
                >
                    {format(domain[0])}
                </span>
                {shown && (
                    <>
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-y-0 w-px bg-fg-3/60"
                            style={{ left: shownLeft + '%' }}
                        />
                        <div
                            aria-hidden="true"
                            className={cn(
                                'pointer-events-none absolute top-0 z-10 rounded-lg border bg-raised px-3 py-2 text-xs whitespace-nowrap',
                                shownLeft > 60 ? '-translate-x-full' : '',
                            )}
                            style={{ left: shownLeft + '%' }}
                        >
                            <p className="text-fg-3">
                                {formatTime(
                                    new Date(shown.t * 1000).toISOString(),
                                )}
                            </p>
                            <p className="font-mono text-sm tabular-nums">
                                {format(shown[value] as number)}
                            </p>
                        </div>
                    </>
                )}
            </div>
            <Axis series={series} />
        </div>
    );
}

/** Three times under a chart: the start of the window, its middle and now. */
function Axis({ series }: { series: Series<unknown> }) {
    return (
        <div
            aria-hidden="true"
            className="mt-1 flex justify-between text-xs text-fg-3 tabular-nums"
        >
            <span>{formatShort(series.since)}</span>
            <span>{formatShort((series.since + series.until) / 2)}</span>
            <span>Now</span>
        </div>
    );
}

const stripTone = [
    'fill-ok',
    'fill-fg-3/50',
    'fill-warn',
    'fill-crit',
] as const;

/**
 * One cell per bucket, colored by the worst status in it (0 healthy, 1 unknown, 2 warning, 3 critical).
 * It lines up with a TimeChart of the same window, so a spike and a failure can be read together.
 */
export function StatusStrip({
    series,
    label,
}: {
    series: Series<Record<string, number | null>>;
    label: string;
}) {
    const span = series.until - series.since;

    return (
        <svg
            role="img"
            aria-label={label}
            viewBox={`0 0 ${WIDTH} 10`}
            preserveAspectRatio="none"
            className="h-2.5 w-full rounded bg-page"
        >
            {series.points.map((point) => (
                <rect
                    key={point.t}
                    x={((point.t - series.since) / span) * WIDTH}
                    y={0}
                    width={Math.max((series.bucket / span) * WIDTH, 2)}
                    height={10}
                    className={stripTone[point.severity ?? 1]}
                />
            ))}
        </svg>
    );
}
