import { Head, usePoll } from '@inertiajs/react';
import AdminLayout from '../components/admin-layout';
import BackupStatus from '../components/backup-status';
import { BackupConnectSteps } from '../components/connect-steps';
import type { BackupSummary } from '../components/backup-status';
import {
    DataTable,
    EmptyState,
    PageHeader,
    Pagination,
    Panel,
} from '../components/ui';
import type { Status } from '../components/ui';
import { formatBytes } from '../lib/incident';
import { formatTime } from '../lib/time';

type Run = {
    id: number;
    status: string;
    health: Status;
    scheduled_for: string | null;
    started_at: string | null;
    finished_at: string | null;
    duration_seconds: number | null;
    size_bytes: number | null;
    missed_at: string | null;
    deadline_passed: boolean;
};

export default function Backup({
    backup,
    lastAttempt,
    lastSuccess,
    history,
}: {
    backup: BackupSummary;
    lastAttempt: string | null;
    lastSuccess: string | null;
    history: {
        data: Run[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}) {
    usePoll(60_000, {
        only: ['backup', 'lastAttempt', 'lastSuccess', 'history'],
    });

    function time(value: string | null, empty = 'Unavailable') {
        return value ? formatTime(value, backup.timezone) : empty;
    }

    return (
        <AdminLayout>
            <Head title={backup.name} />
            <PageHeader
                title={backup.name}
                back={{ href: '/backups', label: 'Back to backups' }}
                status={
                    <BackupStatus
                        status={backup.status}
                        health={backup.health}
                    />
                }
                meta={
                    <>
                        {backup.environment} · Daily at{' '}
                        <span className="tabular-nums">
                            {backup.daily_time} {backup.timezone}
                        </span>{' '}
                        · Backup ID{' '}
                        <span className="font-mono text-xs">{backup.id}</span>
                    </>
                }
            />
            <div className="grid gap-4">
                {!backup.archived && (
                    <BackupConnectSteps
                        id={backup.id}
                        configured={
                            backup.status !== 'Reporting not configured'
                        }
                    />
                )}
                <Panel title="Schedule">
                    <dl className="grid gap-4 sm:grid-cols-3">
                        <div>
                            <dt className="text-fg-3">Next scheduled run</dt>
                            <dd className="mt-1 tabular-nums">
                                {time(backup.next_run)}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-fg-3">Last reported attempt</dt>
                            <dd className="mt-1 tabular-nums">
                                {time(lastAttempt)}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-fg-3">Last reported success</dt>
                            <dd className="mt-1 tabular-nums">
                                {time(lastSuccess)}
                            </dd>
                        </div>
                    </dl>
                    <p className="mt-4 text-fg-2">
                        File integrity and restore tests are not monitored
                    </p>
                </Panel>
                <Panel title="Run history" flush>
                    {history.data.length === 0 ? (
                        <EmptyState title="No backup history yet" />
                    ) : (
                        <DataTable
                            caption="Backup run history"
                            rows={history.data}
                            rowKey={(run) => run.id}
                            columns={[
                                {
                                    header: 'Result',
                                    primary: true,
                                    cell: (run) => (
                                        <BackupStatus
                                            status={run.status}
                                            health={run.health}
                                        />
                                    ),
                                },
                                {
                                    header: 'Scheduled for',
                                    className: 'tabular-nums',
                                    cell: (run) =>
                                        time(run.scheduled_for, 'Manual run'),
                                },
                                {
                                    header: 'Started',
                                    className: 'tabular-nums',
                                    cell: (run) => time(run.started_at, '—'),
                                },
                                {
                                    header: 'Finished',
                                    className: 'tabular-nums',
                                    cell: (run) => time(run.finished_at, '—'),
                                },
                                {
                                    header: 'Duration',
                                    className: 'tabular-nums',
                                    cell: (run) =>
                                        run.duration_seconds !== null
                                            ? Math.floor(
                                                  run.duration_seconds / 60,
                                              ) +
                                              ' min ' +
                                              (run.duration_seconds % 60) +
                                              ' sec'
                                            : '—',
                                },
                                {
                                    header: 'Size',
                                    className: 'tabular-nums',
                                    cell: (run) =>
                                        run.size_bytes === null
                                            ? '—'
                                            : formatBytes(run.size_bytes),
                                },
                                {
                                    header: 'Notes',
                                    cell: (run) =>
                                        run.missed_at ||
                                        (run.deadline_passed &&
                                            run.finished_at) ? (
                                            <div className="grid gap-1 text-fg-2">
                                                {run.missed_at && (
                                                    <span>
                                                        No report by{' '}
                                                        <span className="tabular-nums">
                                                            {time(
                                                                run.missed_at,
                                                            )}
                                                        </span>
                                                    </span>
                                                )}
                                                {run.deadline_passed &&
                                                    run.finished_at && (
                                                        <span>
                                                            Completion report
                                                            arrived after the
                                                            deadline
                                                        </span>
                                                    )}
                                            </div>
                                        ) : (
                                            '—'
                                        ),
                                },
                            ]}
                        />
                    )}
                </Panel>
            </div>
            <Pagination
                page={history}
                label="Backup history pages"
                previous="Newer runs"
                next="Older runs"
            />
        </AdminLayout>
    );
}
