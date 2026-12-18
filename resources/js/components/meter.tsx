import { cn } from '../lib/utils';
import type { Status } from './ui';

const fillTone: Record<Status, string> = {
    healthy: 'bg-ok',
    warning: 'bg-warn',
    critical: 'bg-crit',
    unknown: 'bg-fg-3/50',
};

const levelWords: Record<Status, string> = {
    healthy: 'normal',
    warning: 'warning',
    critical: 'critical',
    unknown: 'unavailable',
};

/** Hundredths of a percent as "42%" or "96.5%". */
export function percent(value: number): string {
    return Number((value / 100).toFixed(1)) + '%';
}

/**
 * One resource reading: its name, the figure and a bar that takes the color of its level.
 * The figure and the level word sit in the text, so color is never the only signal.
 */
export default function Meter({
    label,
    value,
    level,
}: {
    label: string;
    /** Hundredths of a percent, or null when the agent could not read it. */
    value: number | null;
    level: Status;
}) {
    const width = value === null ? 0 : Math.min(100, value / 100);

    return (
        <div className="grid gap-2">
            <div className="flex items-baseline justify-between gap-3">
                <span className="text-fg-2">{label}</span>
                <span
                    className={cn(
                        'font-mono tabular-nums',
                        level === 'critical' && 'text-crit',
                        level === 'warning' && 'text-warn',
                    )}
                >
                    {value === null ? '—' : percent(value)}
                    <span className="sr-only"> ({levelWords[level]})</span>
                </span>
            </div>
            <div
                role="meter"
                aria-label={label}
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(width)}
                aria-valuetext={
                    value === null
                        ? 'Unavailable'
                        : percent(value) + ', ' + levelWords[level]
                }
                className="h-2 overflow-hidden rounded bg-page"
            >
                <div
                    className={cn('h-full rounded', fillTone[level])}
                    style={{ width: width + '%' }}
                />
            </div>
        </div>
    );
}
