import { Head, Link, usePoll } from '@inertiajs/react';
import type { ReactNode } from 'react';
import AdminLayout from '../components/admin-layout';
import ExternalCheckStatus from '../components/external-check-status';
import HistoryFilter from '../components/history-filter';
import type { HistoryRange } from '../components/history-filter';
import type { MonitoredApplication } from '../components/external-check-status';
import {
    DataTable,
    EmptyState,
    HistoryWindow,
    PageHeader,
    Pagination,
    Panel,
    StatusBadge,
    buttonClass,
} from '../components/ui';
import type { Pages } from '../components/ui';
import type { Column, Status } from '../components/ui';
import TimeChart, { StatusStrip } from '../components/time-chart';
import type { Series } from '../components/time-chart';
import { formatBytes } from '../lib/incident';
import { formatTime } from '../lib/time';
import type { TrackedService } from './server';

const outcomes = {
    ok: 'Expected response',
    slow: 'Slow response',
    unexpected_status: 'Unexpected HTTP status',
    dns_failure: 'DNS lookup failed',
    connection_failure: 'Connection failed',
    tls_failure: 'TLS verification failed',
    timeout: 'Timed out',
    blocked: 'Destination blocked',
    probe_unavailable: 'Check unavailable',
};

type Observation = {
    id: number;
    checked_at: string;
    outcome: keyof typeof outcomes;
    http_status: number | null;
    latency_ms: number | null;
    tls_expires_at: string | null;
    previous_settings: boolean;
};

type History = Pages & {
    data: Observation[];
};

type HeartbeatReport = {
    id: number;
    observed_at: string;
    package_version: string;
};

type Heartbeat = {
    status: string;
    history: Pages & { data: HeartbeatReport[] };
};

const internalOutcomes = {
    ok: 'Available',
    failed: 'Unavailable',
    unsupported: 'Unsupported',
};

const internalStatuses = {
    ok: 'healthy',
    failed: 'critical',
    unsupported: 'unknown',
} satisfies Record<keyof typeof internalOutcomes, Status>;

type InternalReport = {
    id: number;
    observed_at: string;
    database: keyof typeof internalOutcomes;
    storage: keyof typeof internalOutcomes;
};

type InternalChecks = {
    status: string;
    history: Pages & { data: InternalReport[] };
};

function InternalOutcome({ value }: { value: keyof typeof internalOutcomes }) {
    return (
        <StatusBadge
            status={internalStatuses[value]}
            label={internalOutcomes[value]}
        />
    );
}

function SignalPanel<T extends { id: number }>({
    title,
    status,
    caption,
    columns,
    rows,
    pages,
    pagesLabel,
    days,
}: {
    title: string;
    status: string;
    caption: string;
    columns: Column<T>[];
    rows: T[];
    pages: Pages;
    pagesLabel: string;
    days: number;
}) {
    if (rows.length === 0) {
        return (
            <Panel title={title}>
                <p className="text-fg-2">{status}</p>
            </Panel>
        );
    }

    return (
        <Panel
            title={title}
            flush
            actions={
                <span className="flex flex-wrap gap-x-4">
                    <span className="text-fg-2">{status}</span>
                    <HistoryWindow days={days} />
                </span>
            }
        >
            <DataTable
                caption={caption}
                columns={columns}
                rows={rows}
                rowKey={(row) => row.id}
            />
            <Pagination
                page={pages}
                label={pagesLabel}
                previous="Newer reports"
                next="Older reports"
                className="mt-0 border-t p-4"
            />
        </Panel>
    );
}

export default function ApplicationChecks({
    application,
    history,
    intervalMinutes,
    freshnessMinutes,
    heartbeat,
    internalChecks,
    resources,
    historyDays,
    range,
    series,
    slowMs,
}: {
    application: MonitoredApplication & {
        server: { id: number; name: string } | null;
    };
    history: History;
    intervalMinutes: number;
    freshnessMinutes: number;
    heartbeat: Heartbeat;
    internalChecks: InternalChecks;
    historyDays: number;
    range: HistoryRange;
    series: Series<Record<'latency_ms' | 'severity', number | null>>;
    slowMs: number;
    resources: (Omit<TrackedService, 'application'> & { server: string })[];
}) {
    usePoll(30_000, {
        only: [
            'application',
            'history',
            'heartbeat',
            'internalChecks',
            'resources',
            'series',
        ],
    });

    const https = application.url.startsWith('https:');
    const noSignals =
        heartbeat.history.data.length === 0 &&
        internalChecks.history.data.length === 0 &&
        !heartbeat.history.prev_page_url &&
        !heartbeat.history.next_page_url &&
        !internalChecks.history.prev_page_url &&
        !internalChecks.history.next_page_url;

    const heartbeatColumns: Column<HeartbeatReport>[] = [
        {
            header: 'Reported',
            primary: true,
            className: 'tabular-nums',
            cell: (report) => formatTime(report.observed_at),
        },
        {
            header: 'Package version',
            className: 'font-mono text-xs',
            cell: (report) => report.package_version,
        },
    ];

    const internalColumns: Column<InternalReport>[] = [
        {
            header: 'Reported',
            primary: true,
            className: 'tabular-nums',
            cell: (report) => formatTime(report.observed_at),
        },
        {
            header: 'Database',
            cell: (report) => <InternalOutcome value={report.database} />,
        },
        {
            header: 'Local storage',
            cell: (report) => <InternalOutcome value={report.storage} />,
        },
    ];

    const historyColumns: Column<Observation>[] = [
        {
            header: 'Result',
            primary: true,
            cell: (result): ReactNode => (
                <span className="font-medium">{outcomes[result.outcome]}</span>
            ),
        },
        {
            header: 'Checked',
            className: 'tabular-nums',
            cell: (result) => formatTime(result.checked_at),
        },
        {
            header: 'HTTP status',
            className: 'font-mono text-xs',
            cell: (result) => result.http_status ?? 'Unavailable',
        },
        {
            header: 'Latency',
            className: 'tabular-nums',
            cell: (result) =>
                result.latency_ms === null
                    ? 'Unavailable'
                    : result.latency_ms + ' ms',
        },
        ...(https
            ? [
                  {
                      header: 'TLS expiry',
                      className: 'tabular-nums',
                      cell: (result: Observation) =>
                          result.tls_expires_at
                              ? formatTime(result.tls_expires_at)
                              : 'Unavailable',
                  },
              ]
            : []),
        {
            header: 'Settings',
            className: 'text-fg-2',
            cell: (result) =>
                result.previous_settings ? 'Previous settings' : 'Current',
        },
    ];

    return (
        <AdminLayout>
            <Head title={application.name} />
            <PageHeader
                back={{ href: '/applications', label: 'Applications' }}
                title={application.name}
                meta={
                    <>
                        {application.environment} ·{' '}
                        <span className="font-mono text-xs break-all">
                            {application.url}
                        </span>
                        {application.server && (
                            <>
                                {' '}
                                · Server{' '}
                                <Link
                                    href={'/servers/' + application.server.id}
                                    className="text-fg underline underline-offset-4"
                                >
                                    {application.server.name}
                                </Link>
                            </>
                        )}
                    </>
                }
                actions={
                    <Link
                        href={'/incidents?application=' + application.id}
                        className={buttonClass('secondary')}
                    >
                        Incident history
                    </Link>
                }
            />

            <div className="grid gap-4">
                <Panel title="External check">
                    <ExternalCheckStatus monitor={application.monitor} />
                    <dl className="mt-4 grid gap-4 sm:grid-cols-3">
                        <div>
                            <dt className="text-fg-3">Last checked</dt>
                            <dd className="mt-1 tabular-nums">
                                {application.monitor.last_checked_at
                                    ? formatTime(
                                          application.monitor.last_checked_at,
                                      )
                                    : 'Unavailable'}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-fg-3">Expected HTTP status</dt>
                            <dd className="mt-1 font-mono text-xs">
                                {application.expected_http_status}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-fg-3">Schedule</dt>
                            <dd className="mt-1">
                                Every {intervalMinutes} min · stale after{' '}
                                {freshnessMinutes} min
                            </dd>
                        </div>
                    </dl>
                </Panel>

                {series.points.length > 0 && (
                    <Panel
                        title="Response time"
                        actions={<HistoryWindow days={historyDays} />}
                    >
                        <TimeChart
                            series={series}
                            value="latency_ms"
                            domain={[
                                0,
                                Math.max(
                                    slowMs,
                                    ...series.points.map(
                                        (point) => point.latency_ms ?? 0,
                                    ),
                                ) * 1.1,
                            ]}
                            marks={[{ value: slowMs, tone: 'warn' }]}
                            format={(value) => Math.round(value) + ' ms'}
                            label={
                                'Response time over the last ' +
                                historyDays +
                                ' days. Slowest ' +
                                Math.max(
                                    0,
                                    ...series.points.map(
                                        (point) => point.latency_ms ?? 0,
                                    ),
                                ) +
                                ' ms, slow above ' +
                                slowMs +
                                ' ms.'
                            }
                        />
                        <div className="mt-3">
                            <StatusStrip
                                series={series}
                                label={
                                    series.points.filter(
                                        (point) => (point.severity ?? 0) >= 2,
                                    ).length +
                                    ' of ' +
                                    series.points.length +
                                    ' 15-minute periods had a warning or critical status.'
                                }
                            />
                            <p className="mt-2 text-fg-3">
                                Line: slowest response in each 15 minutes, the
                                tinted zone above {slowMs} ms is slow. Strip:
                                worst status in each 15 minutes (green healthy,
                                yellow warning, red critical).
                            </p>
                        </div>
                    </Panel>
                )}

                {resources.length > 0 && (
                    <Panel title="Resource usage" flush>
                        <DataTable
                            caption="Resource usage of this application's services"
                            rows={resources}
                            rowKey={(service) => service.id}
                            columns={[
                                {
                                    header: 'Service',
                                    primary: true,
                                    cell: (service) => (
                                        <span className="font-medium break-words">
                                            {service.label ?? service.unit}
                                            <span className="ml-2 text-fg-3">
                                                on {service.server}
                                            </span>
                                        </span>
                                    ),
                                },
                                {
                                    header: 'CPU (of one core)',
                                    className: 'tabular-nums',
                                    cell: (service) =>
                                        service.cpu === null
                                            ? '—'
                                            : (service.cpu / 100).toFixed(1) +
                                              '%',
                                },
                                {
                                    header: 'Memory',
                                    className: 'tabular-nums',
                                    cell: (service) =>
                                        service.state === 'stopped'
                                            ? 'Not running'
                                            : service.memory_bytes === null
                                              ? '—'
                                              : formatBytes(
                                                    service.memory_bytes,
                                                ),
                                },
                            ]}
                        />
                    </Panel>
                )}

                {noSignals ? (
                    <Panel title="Laravel signals">
                        {heartbeat.status === internalChecks.status ? (
                            <p>{heartbeat.status}</p>
                        ) : (
                            <dl className="grid gap-4 sm:grid-cols-2">
                                <div>
                                    <dt className="text-fg-3">Heartbeat</dt>
                                    <dd className="mt-1">{heartbeat.status}</dd>
                                </div>
                                <div>
                                    <dt className="text-fg-3">
                                        Internal checks
                                    </dt>
                                    <dd className="mt-1">
                                        {internalChecks.status}
                                    </dd>
                                </div>
                            </dl>
                        )}
                    </Panel>
                ) : (
                    <>
                        <SignalPanel
                            title="Laravel heartbeat"
                            status={heartbeat.status}
                            caption="Laravel heartbeat reports"
                            columns={heartbeatColumns}
                            rows={heartbeat.history.data}
                            pages={heartbeat.history}
                            pagesLabel="Heartbeat history pages"
                            days={historyDays}
                        />
                        <SignalPanel
                            title="Laravel internal checks"
                            status={internalChecks.status}
                            caption="Laravel internal check reports"
                            columns={internalColumns}
                            rows={internalChecks.history.data}
                            pages={internalChecks.history}
                            pagesLabel="Internal check history pages"
                            days={historyDays}
                        />
                    </>
                )}

                <Panel
                    title="Check history"
                    flush
                    actions={
                        <HistoryFilter
                            range={range}
                            only={['history', 'range']}
                        />
                    }
                >
                    {history.data.length === 0 ? (
                        <EmptyState
                            title={
                                range.from || range.to
                                    ? 'No external check results in this period'
                                    : 'No external check results yet'
                            }
                        >
                            Results appear after the first scheduled check.
                        </EmptyState>
                    ) : (
                        <DataTable
                            caption="External check history"
                            columns={historyColumns}
                            rows={history.data}
                            rowKey={(result) => result.id}
                        />
                    )}
                    <Pagination
                        page={history}
                        label="Check history pages"
                        previous="Newer results"
                        next="Older results"
                        className="mt-0 border-t p-4"
                    />
                </Panel>
            </div>
        </AdminLayout>
    );
}
