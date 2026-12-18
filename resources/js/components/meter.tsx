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

/** The word for a level that a screen reader hears next to a figure. */
export function levelWord(level: Status): string {
    return levelWords[level];
}

/**
 * A bar for one resource reading, taking the color of its level. The figure and the level word belong
 * next to it in the text, so color is never the only signal.
 */
export default function MeterBar({
    label,
    value,
    level,
    className,
}: {
    label: string;
    /** Hundredths of a percent, or null when the agent could not read it. */
    value: number | null;
    level: Status;
    className?: string;
}) {
    const width = value === null ? 0 : Math.min(100, value / 100);

    return (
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
            className={cn('h-2 overflow-hidden rounded bg-card', className)}
        >
            <div
                className={cn('h-full rounded', fillTone[level])}
                style={{ width: width + '%' }}
            />
        </div>
    );
}
