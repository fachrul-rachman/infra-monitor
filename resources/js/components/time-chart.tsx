import { useState } from 'react';
import type { PointerEvent } from 'react';
import { formatShort, formatShortRange, formatTime } from '../lib/time';
import { cn } from '../lib/utils';

/** What the server sends: a window in epoch seconds and one point per bucket. */
export type Series<T> = {
    since: number;
    until: number;
    bucket: number;
    points: (T & { t: number })[];
};

type Row = Series<Record<string, number | null>>;

/** A limit. The zone from this value up to the next limit (or the top) is tinted in its tone. */
export type ChartMark = { value: number; tone: 'warn' | 'crit' };

const WIDTH = 1000;
const HEIGHT = 200;
const PAD = 6;

const strokeTone = {
    base: 'stroke-fg-2',
    warn: 'stroke-warn',
    crit: 'stroke-crit',
} as const;

const bandTone = { warn: 'fill-warn/10', crit: 'fill-crit/15' } as const;
const dotTone = {
    base: 'bg-fg-2',
    warn: 'bg-warn',
    crit: 'bg-crit',
} as const;

type Tone = keyof typeof strokeTone;

function scales(series: Row, domain: [number, number]) {
    const span = series.until - series.since;

    return {
        x: (t: number) => ((t - series.since) / span) * WIDTH,
        y: (v: number) =>
            HEIGHT -
            PAD -
            ((Math.min(Math.max(v, domain[0]), domain[1]) - domain[0]) /
                (domain[1] - domain[0])) *
                (HEIGHT - 2 * PAD),
    };
}

/** The tone of a reading: the highest limit it has reached. */
function toneOf(value: number, marks: ChartMark[]): Tone {
    return marks.reduce<Tone>(
        (tone, mark) =>
            value >= mark.value && (tone === 'base' || mark.tone === 'crit')
                ? mark.tone
                : tone,
        'base',
    );
}

/**
 * The polylines of a series. Neighbouring readings are joined unless a bucket or more is missing between
 * them, so a gap in reporting is a gap in the line. A line changes color where it crosses a limit.
 */
function buildLines(
    series: Row,
    value: string,
    domain: [number, number],
    marks: ChartMark[],
) {
    const { x, y } = scales(series, domain);
    const points = series.points.filter(
        (point) => typeof point[value] === 'number',
    );
    const lines: { tone: Tone; path: string }[] = [];

    points.forEach((point, index) => {
        const here = point[value] as number;
        const before = points[index - 1];
        const joined =
            before !== undefined && point.t - before.t <= series.bucket * 1.5;
        const start = joined ? before : point;
        const tone = toneOf(
            joined ? Math.max(here, before[value] as number) : here,
            marks,
        );
        const a = `${x(start.t + series.bucket / 2).toFixed(1)},${y(start[value] as number).toFixed(1)}`;
        const b = `${(x(point.t + series.bucket / 2) + (joined ? 0 : 3)).toFixed(1)},${y(here).toFixed(1)}`;
        const last = lines[lines.length - 1];
        if (joined && last !== undefined && last.tone === tone) {
            last.path += ' ' + b;
        } else {
            lines.push({ tone, path: a + ' ' + b });
        }
    });

    return { lines, points };
}

function Lines({ lines }: { lines: { tone: Tone; path: string }[] }) {
    return lines.map((line, index) => (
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
    ));
}

/** Select the reading for the time under the pointer, leaving missing periods empty. */
export function readingAt(points: Row['points'], time: number, bucket: number) {
    return points.find((point) => time >= point.t && time < point.t + bucket);
}

function useChartHover(series: Row, points: Row['points']) {
    const [hover, setHover] = useState<number | null>(null);

    function move(event: PointerEvent<HTMLDivElement>) {
        const box = event.currentTarget.getBoundingClientRect();
        const t =
            series.since +
            ((event.clientX - box.left) / box.width) *
                (series.until - series.since);
        const point = readingAt(points, t, series.bucket);
        setHover(point?.t ?? null);
    }

    return {
        shown: points.find((point) => point.t === hover),
        handlers: {
            onPointerEnter: move,
            onPointerMove: move,
            onPointerDown: (event: PointerEvent<HTMLDivElement>) => {
                move(event);
                if (event.pointerType === 'touch') {
                    event.currentTarget.focus({ preventScroll: true });
                }
            },
            onPointerLeave: (event: PointerEvent<HTMLDivElement>) => {
                if (event.pointerType !== 'touch') setHover(null);
            },
            onPointerCancel: () => setHover(null),
            onBlur: () => setHover(null),
            tabIndex: -1,
        },
    };
}

/**
 * A line over time, drawn as plain SVG. Tinted zones mark the limits, the line takes the color of the
 * limit it has crossed, and a break in the line is a break in reporting. Hover or touch shows the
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
    series: Row;
    /** The column to draw. */
    value: string;
    domain: [number, number];
    marks?: ChartMark[];
    format: (value: number) => string;
    label: string;
}) {
    const { x, y } = scales(series, domain);
    const { lines, points } = buildLines(series, value, domain, marks);
    const sorted = [...marks].sort((a, b) => a.value - b.value);
    const { shown, handlers } = useChartHover(series, points);
    const shownLeft = shown
        ? (x(shown.t + series.bucket / 2) / WIDTH) * 100
        : 0;

    return (
        <div>
            <div className="relative touch-pan-y" {...handlers}>
                <svg
                    role="img"
                    aria-label={label}
                    viewBox={`0 0 ${WIDTH} ${HEIGHT}`}
                    preserveAspectRatio="none"
                    className="h-44 w-full"
                >
                    {sorted.map((mark, index) => {
                        const top = y(sorted[index + 1]?.value ?? domain[1]);

                        return (
                            <rect
                                key={mark.tone}
                                x={0}
                                y={top}
                                width={WIDTH}
                                height={y(mark.value) - top}
                                className={bandTone[mark.tone]}
                            />
                        );
                    })}
                    {[0, 0.5, 1].map((share) => {
                        const at = y(
                            domain[0] + share * (domain[1] - domain[0]),
                        );

                        return (
                            <line
                                key={share}
                                x1={0}
                                x2={WIDTH}
                                y1={at}
                                y2={at}
                                className="stroke-line [vector-effect:non-scaling-stroke]"
                                strokeWidth={1}
                            />
                        );
                    })}
                    <Lines lines={lines} />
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
            <div
                aria-hidden="true"
                className="mt-1 flex justify-between text-xs text-fg-3 tabular-nums"
            >
                <span>{formatShort(series.since)}</span>
                <span>{formatShort((series.since + series.until) / 2)}</span>
                <span>Now</span>
            </div>
        </div>
    );
}

/**
 * A small version of TimeChart with a pointer-driven reading. The latest dot is left
 * out when the latest reading is old, so a silent source does not look alive.
 */
export function Sparkline({
    series,
    value,
    domain,
    marks = [],
    format,
    label,
}: {
    series: Row;
    value: string;
    domain: [number, number];
    marks?: ChartMark[];
    format: (value: number) => string;
    label: string;
}) {
    const { x, y } = scales(series, domain);
    const { lines, points } = buildLines(series, value, domain, marks);
    const last = points[points.length - 1];
    const live =
        last !== undefined && series.until - last.t <= series.bucket * 2;
    const { shown, handlers } = useChartHover(series, points);
    const dot = shown ?? (live ? last : undefined);
    const left = dot
        ? Math.min(100, (x(dot.t + series.bucket / 2) / WIDTH) * 100)
        : 0;

    return (
        <div
            role="img"
            aria-label={label}
            className="relative z-10 h-10 w-full cursor-crosshair touch-pan-y"
            {...handlers}
        >
            <svg
                aria-hidden="true"
                viewBox={`0 0 ${WIDTH} ${HEIGHT}`}
                preserveAspectRatio="none"
                className="h-full w-full"
            >
                <Lines lines={lines} />
            </svg>
            {dot && (
                <span
                    aria-hidden="true"
                    className={cn(
                        'pointer-events-none absolute size-2 -translate-1/2 rounded-full',
                        dotTone[toneOf(dot[value] as number, marks)],
                    )}
                    style={{
                        left: left + '%',
                        top: (y(dot[value] as number) / HEIGHT) * 100 + '%',
                    }}
                />
            )}
            {shown && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute bottom-full z-20 mb-2 w-max max-w-40 rounded-lg border bg-raised px-3 py-2 text-xs shadow-lg"
                    style={{ right: `max(0px, calc(${100 - left}% - 4rem))` }}
                >
                    <p className="text-fg-3">
                        {formatShortRange(
                            shown.t,
                            Math.min(shown.t + series.bucket, series.until),
                        )}
                    </p>
                    <p className="font-mono text-sm tabular-nums">
                        <span className="font-sans text-xs text-fg-3">
                            Peak{' '}
                        </span>
                        {format(shown[value] as number)}
                    </p>
                </div>
            )}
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
 * It lines up with a chart of the same window, so a spike and a failure can be read together.
 */
export function StatusStrip({
    series,
    label,
    className,
}: {
    series: Row;
    label: string;
    className?: string;
}) {
    const span = series.until - series.since;

    return (
        <svg
            role="img"
            aria-label={label}
            viewBox={`0 0 ${WIDTH} 10`}
            preserveAspectRatio="none"
            className={cn('h-2.5 w-full rounded bg-page', className)}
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
