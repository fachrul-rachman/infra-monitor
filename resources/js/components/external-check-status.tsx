import { StatusBadge } from './ui';
import type { Status } from './ui';

export type ExternalMonitor = {
    status: Status;
    coverage:
        | 'archived'
        | 'disabled'
        | 'paused'
        | 'awaiting'
        | 'stale'
        | 'fresh';
    last_checked_at: string | null;
};

export type MonitoredApplication = {
    id: number;
    name: string;
    environment: string;
    url: string;
    archived_at: string | null;
    expected_http_status: number;
    external_check_enabled: boolean;
    monitor: ExternalMonitor;
};

// A fresh check needs no words; the status mark alone says it.
const coverageLabels = {
    archived: 'Archived',
    disabled: 'Checks disabled',
    paused: 'Live checks paused',
    awaiting: 'Awaiting first check',
    stale: 'Stale data',
} satisfies Record<Exclude<ExternalMonitor['coverage'], 'fresh'>, string>;

export default function ExternalCheckStatus({
    monitor,
}: {
    monitor: ExternalMonitor;
}) {
    return (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
            {(monitor.coverage !== 'archived' ||
                monitor.status === 'critical') && (
                <StatusBadge status={monitor.status} />
            )}
            {monitor.coverage !== 'fresh' && (
                <span className="text-fg-2">
                    {coverageLabels[monitor.coverage]}
                </span>
            )}
        </div>
    );
}
