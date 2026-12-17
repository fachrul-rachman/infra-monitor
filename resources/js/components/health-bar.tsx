import { cn } from '../lib/utils';
import type { Status } from './ui';

export type Counts = Record<Status, number>;

// Most urgent first, so a problem is the first thing at the left edge.
export const statusOrder: Status[] = [
    'critical',
    'warning',
    'unknown',
    'healthy',
];

const segmentTone: Record<Status, string> = {
    critical: 'bg-crit',
    warning: 'bg-warn',
    unknown: 'bg-fg-3/50',
    healthy: 'bg-ok',
};

/**
 * One bar for a share of 100%. The numbers and words live next to it (Stat),
 * so the bar carries a single text description for assistive technology.
 */
export default function HealthBar({
    counts,
    className,
}: {
    counts: Counts;
    className?: string;
}) {
    const description = statusOrder
        .map((status) => counts[status] + ' ' + status)
        .join(', ');

    return (
        <div
            role="img"
            aria-label={'Health: ' + description}
            className={cn('flex gap-1 rounded bg-raised', className)}
        >
            {statusOrder
                .filter((status) => counts[status] > 0)
                .map((status) => (
                    <div
                        key={status}
                        className={cn('min-w-1 rounded', segmentTone[status])}
                        style={{ flexBasis: 0, flexGrow: counts[status] }}
                    />
                ))}
        </div>
    );
}
