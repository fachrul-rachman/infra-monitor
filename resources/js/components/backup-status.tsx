import { StatusBadge } from './ui';
import type { Status } from './ui';

export type BackupSummary = {
    id: number;
    name: string;
    environment: string;
    daily_time: string;
    timezone: string;
    next_run: string | null;
    status: string;
    health: Status;
    archived: boolean;
};

/** The server decides the health value; the status text stays the label. */
export default function BackupStatus({
    status,
    health,
}: {
    status: string;
    health: Status;
}) {
    return <StatusBadge status={health} label={status} />;
}
