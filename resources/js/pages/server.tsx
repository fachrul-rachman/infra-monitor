import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AdminLayout from '../components/admin-layout';
import { ServerConnectSteps } from '../components/connect-steps';
import ExternalCheckStatus from '../components/external-check-status';
import { percent } from '../components/meter';
import TimeChart from '../components/time-chart';
import type { Series } from '../components/time-chart';
import type { ExternalMonitor } from '../components/external-check-status';
import HistoryFilter from '../components/history-filter';
import type { HistoryRange } from '../components/history-filter';
import { ArchiveIcon, EditIcon, PlusIcon } from '../components/icons';
import {
    Button,
    DataTable,
    EmptyState,
    Field,
    IconButton,
    Modal,
    PageHeader,
    HistoryWindow,
    Pagination,
    Panel,
    RelativeTime,
    StatusBadge,
    controlClass,
} from '../components/ui';
import type { Paginated, Status } from '../components/ui';
import { formatBytes, problemTitle } from '../lib/incident';
import { formatTime } from '../lib/time';
import { ServerStatus } from './servers';

type Report = {
    id: string;
    agent_version: string;
    observed_at: string;
    cpu: number | null;
    memory: number | null;
    disk: number | null;
    permission_denied: string[];
};

type Incident = {
    id: number;
    kind: string;
    severity: 'warning' | 'critical';
    metric: string | null;
    opened_at: string;
    resolved_at: string | null;
};

export type TrackedService = {
    id: number;
    unit: string;
    label: string | null;
    cpu: number | null;
    memory_bytes: number | null;
    observed_at: string | null;
    state: 'waiting' | 'stale' | 'stopped' | 'running';
    application: { id: number; name: string } | null;
};

const serviceStates: Record<TrackedService['state'], string> = {
    waiting: 'Waiting for first report',
    stale: 'No recent report',
    stopped: 'Not running',
    running: 'Running',
};

function ServiceForm({
    serverId,
    service,
    applications,
    onFinish,
}: {
    serverId: number;
    service: TrackedService | null;
    applications: { id: number; name: string }[];
    onFinish: () => void;
}) {
    const form = useForm({
        unit: service?.unit ?? '',
        label: service?.label ?? '',
        application_id: service?.application?.id ?? ('' as number | ''),
    });

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onFinish };
        const base = '/servers/' + serverId + '/services';
        if (service) {
            form.patch(base + '/' + service.id, options);
        } else {
            form.post(base, options);
        }
    }

    return (
        <form onSubmit={save} className="grid gap-4">
            <Field label="Service or container" error={form.errors.unit}>
                <input
                    className={controlClass}
                    required
                    maxLength={100}
                    placeholder="nginx.service or docker:container-name"
                    value={form.data.unit}
                    aria-invalid={Boolean(form.errors.unit)}
                    onChange={(event) =>
                        form.setData('unit', event.target.value)
                    }
                />
            </Field>
            <Field label="Label (optional)" error={form.errors.label}>
                <input
                    className={controlClass}
                    maxLength={80}
                    value={form.data.label}
                    aria-invalid={Boolean(form.errors.label)}
                    onChange={(event) =>
                        form.setData('label', event.target.value)
                    }
                />
            </Field>
            <Field
                label="Application (optional)"
                error={form.errors.application_id}
            >
                <select
                    className={controlClass}
                    value={form.data.application_id}
                    onChange={(event) =>
                        form.setData(
                            'application_id',
                            event.target.value === ''
                                ? ''
                                : Number(event.target.value),
                        )
                    }
                >
                    <option value="">None</option>
                    {applications.map((application) => (
                        <option key={application.id} value={application.id}>
                            {application.name}
                        </option>
                    ))}
                </select>
            </Field>
            <div className="flex flex-wrap justify-end gap-2">
                <Button type="button" onClick={onFinish}>
                    Cancel
                </Button>
                <Button
                    type="submit"
                    variant="primary"
                    disabled={form.processing}
                >
                    {service ? 'Save changes' : 'Track service'}
                </Button>
            </div>
        </form>
    );
}

type Usage = {
    observed_at: string;
    metrics: Record<
        'cpu' | 'memory' | 'disk',
        { value: number | null; level: Status }
    >;
};

const metricNames = { cpu: 'CPU', memory: 'Memory', disk: 'Disk' } as const;
const levelLabels: Record<Status, string> = {
    healthy: 'Normal',
    warning: 'Warning',
    critical: 'Critical',
    unknown: 'Unavailable',
};

function usage(report: Report, resource: 'cpu' | 'memory' | 'disk') {
    const value = report[resource];
    if (value !== null) return value / 100 + '%';
    return report.permission_denied.includes(resource)
        ? 'Permission denied'
        : 'Unavailable';
}

export default function Server({
    server,
    applications,
    usage: current,
    services,
    applicationOptions,
    historyDays,
    series,
    limits,
    range,
    reports,
    incidents,
}: {
    server: {
        id: number;
        name: string;
        environment: string;
        status: string;
        health: Status;
    };
    applications: {
        id: number;
        name: string;
        environment: string;
        monitor: ExternalMonitor;
    }[];
    usage: Usage | null;
    services: TrackedService[];
    applicationOptions: { id: number; name: string }[];
    historyDays: number;
    series: Series<Record<'cpu' | 'memory' | 'disk', number | null>>;
    limits: Record<
        'cpu' | 'memory' | 'disk',
        { warning: number; critical: number }
    >;
    range: HistoryRange;
    reports: Paginated<Report>;
    incidents: Incident[];
}) {
    usePoll(60_000, {
        only: [
            'server',
            'applications',
            'usage',
            'services',
            'series',
            'reports',
            'incidents',
        ],
    });
    const [dialog, setDialog] = useState<TrackedService | 'new' | null>(null);
    const editing =
        dialog !== null && dialog !== 'new'
            ? (services.find((service) => service.id === dialog.id) ?? null)
            : null;

    function remove(service: TrackedService) {
        if (window.confirm('Stop tracking ' + service.unit + '?')) {
            router.delete('/servers/' + server.id + '/services/' + service.id, {
                preserveScroll: true,
            });
        }
    }

    return (
        <AdminLayout>
            <Head title={server.name} />
            <PageHeader
                title={server.name}
                back={{ href: '/servers', label: 'Back to servers' }}
                status={
                    <ServerStatus
                        status={server.status}
                        health={server.health}
                    />
                }
                meta={
                    <>
                        {server.environment} · Server ID{' '}
                        <span className="font-mono text-xs">{server.id}</span>
                    </>
                }
            />
            <div className="grid gap-4">
                {server.status !== 'Archived' && (
                    <ServerConnectSteps
                        id={server.id}
                        configured={server.status !== 'Agent unconfigured'}
                    />
                )}
                {applications.length > 0 && (
                    <Panel title="Applications on this server" flush>
                        <DataTable
                            caption="Applications on this server"
                            rows={applications}
                            rowKey={(application) => application.id}
                            columns={[
                                {
                                    header: 'Application',
                                    primary: true,
                                    cell: (application) => (
                                        <Link
                                            href={
                                                '/applications/' +
                                                application.id
                                            }
                                            className="font-medium break-words underline-offset-4 hover:underline"
                                        >
                                            {application.name}
                                        </Link>
                                    ),
                                },
                                {
                                    header: 'Environment',
                                    cell: (application) =>
                                        application.environment,
                                },
                                {
                                    header: 'Status',
                                    cell: (application) => (
                                        <ExternalCheckStatus
                                            monitor={application.monitor}
                                        />
                                    ),
                                },
                            ]}
                        />
                    </Panel>
                )}
                {current && (
                    <Panel
                        title="Usage"
                        actions={
                            <span className="flex flex-wrap gap-x-4 text-fg-3">
                                <span>
                                    Reported{' '}
                                    <RelativeTime value={current.observed_at} />
                                </span>
                                <HistoryWindow days={historyDays} />
                            </span>
                        }
                    >
                        <div className="grid gap-8 lg:grid-cols-3">
                            {(['cpu', 'memory', 'disk'] as const).map(
                                (metric) => {
                                    const reading = current.metrics[metric];
                                    const limit = limits[metric];
                                    const peak = series.points.reduce(
                                        (max, point) =>
                                            Math.max(max, point[metric] ?? 0),
                                        0,
                                    );

                                    return (
                                        <div
                                            key={metric}
                                            className="grid min-w-0 content-start gap-3"
                                        >
                                            <div className="flex items-start justify-between gap-3">
                                                <div>
                                                    <h3 className="text-fg-2">
                                                        {metricNames[metric]}
                                                    </h3>
                                                    <p className="font-mono text-4xl leading-10 tabular-nums">
                                                        {reading.value === null
                                                            ? '—'
                                                            : percent(
                                                                  reading.value,
                                                              )}
                                                    </p>
                                                </div>
                                                <StatusBadge
                                                    status={reading.level}
                                                    label={
                                                        levelLabels[
                                                            reading.level
                                                        ]
                                                    }
                                                />
                                            </div>
                                            <TimeChart
                                                series={series}
                                                value={metric}
                                                domain={[0, 10000]}
                                                marks={[
                                                    {
                                                        value: limit.warning,
                                                        tone: 'warn',
                                                    },
                                                    {
                                                        value: limit.critical,
                                                        tone: 'crit',
                                                    },
                                                ]}
                                                format={(value) =>
                                                    percent(value)
                                                }
                                                label={
                                                    metricNames[metric] +
                                                    ' over the last ' +
                                                    historyDays +
                                                    ' days. Now ' +
                                                    (reading.value === null
                                                        ? 'unavailable'
                                                        : percent(
                                                              reading.value,
                                                          )) +
                                                    ', peak ' +
                                                    percent(peak) +
                                                    ', warning at ' +
                                                    percent(limit.warning) +
                                                    ', critical at ' +
                                                    percent(limit.critical) +
                                                    '.'
                                                }
                                            />
                                            <p className="text-fg-3">
                                                <span className="text-warn">
                                                    Warning{' '}
                                                    {percent(limit.warning)}
                                                </span>
                                                {' · '}
                                                <span className="text-crit">
                                                    Critical{' '}
                                                    {percent(limit.critical)}
                                                </span>
                                            </p>
                                        </div>
                                    );
                                },
                            )}
                        </div>
                        <p className="mt-6 text-fg-3">
                            Tinted zones mark the limits. Each point is the
                            highest reading in 15 minutes, so short spikes stay
                            visible. A break in a line means the agent did not
                            report.
                        </p>
                    </Panel>
                )}
                {server.status !== 'Archived' && (
                    <Panel
                        title="Tracked services"
                        flush={services.length > 0}
                        actions={
                            <Button onClick={() => setDialog('new')}>
                                <PlusIcon className="size-4" />
                                Track service
                            </Button>
                        }
                    >
                        {services.length === 0 ? (
                            <EmptyState title="No services tracked">
                                Add a service such as nginx.service, or a
                                container as docker:container-name, to see which
                                one uses the CPU and memory. The agent reports
                                only what you list.
                            </EmptyState>
                        ) : (
                            <DataTable
                                caption="Tracked services"
                                rows={services}
                                rowKey={(service) => service.id}
                                columns={[
                                    {
                                        header: 'Service',
                                        primary: true,
                                        cell: (service) => (
                                            <span className="font-medium break-words">
                                                {service.label ?? service.unit}
                                                {service.label && (
                                                    <span className="ml-2 font-mono text-xs font-normal text-fg-3">
                                                        {service.unit}
                                                    </span>
                                                )}
                                            </span>
                                        ),
                                    },
                                    {
                                        header: 'Application',
                                        cell: (service) =>
                                            service.application ? (
                                                <Link
                                                    href={
                                                        '/applications/' +
                                                        service.application.id
                                                    }
                                                    className="underline-offset-4 hover:underline"
                                                >
                                                    {service.application.name}
                                                </Link>
                                            ) : (
                                                '—'
                                            ),
                                    },
                                    {
                                        header: 'CPU (of one core)',
                                        className: 'tabular-nums',
                                        cell: (service) =>
                                            service.cpu === null
                                                ? '—'
                                                : (service.cpu / 100).toFixed(
                                                      1,
                                                  ) + '%',
                                    },
                                    {
                                        header: 'Memory',
                                        className: 'tabular-nums',
                                        cell: (service) =>
                                            service.memory_bytes === null
                                                ? '—'
                                                : formatBytes(
                                                      service.memory_bytes,
                                                  ),
                                    },
                                    {
                                        header: 'Status',
                                        cell: (service) => (
                                            <span
                                                className={
                                                    service.state === 'running'
                                                        ? ''
                                                        : 'text-fg-2'
                                                }
                                            >
                                                {serviceStates[service.state]}
                                            </span>
                                        ),
                                    },
                                    {
                                        header: 'Actions',
                                        primary: true,
                                        className: 'text-right',
                                        cell: (service) => (
                                            <div className="flex justify-end gap-1">
                                                <IconButton
                                                    label={
                                                        'Edit ' + service.unit
                                                    }
                                                    onClick={() =>
                                                        setDialog(service)
                                                    }
                                                >
                                                    <EditIcon className="size-4" />
                                                </IconButton>
                                                <IconButton
                                                    variant="danger"
                                                    label={
                                                        'Stop tracking ' +
                                                        service.unit
                                                    }
                                                    onClick={() =>
                                                        remove(service)
                                                    }
                                                >
                                                    <ArchiveIcon className="size-4" />
                                                </IconButton>
                                            </div>
                                        ),
                                    },
                                ]}
                            />
                        )}
                    </Panel>
                )}
                {incidents.length === 0 ? (
                    <p className="text-fg-2">No incidents recorded</p>
                ) : (
                    <Panel title="Incidents" flush>
                        <DataTable
                            caption="Server incidents"
                            rows={incidents}
                            rowKey={(incident) => incident.id}
                            columns={[
                                {
                                    header: 'Problem',
                                    primary: true,
                                    cell: (incident) => (
                                        <Link
                                            href={'/incidents/' + incident.id}
                                            className="font-medium underline-offset-4 hover:underline"
                                        >
                                            {problemTitle(
                                                incident.kind,
                                                incident.metric,
                                            )}
                                        </Link>
                                    ),
                                },
                                {
                                    header: 'Status',
                                    cell: (incident) =>
                                        incident.resolved_at ? (
                                            <StatusBadge
                                                status="healthy"
                                                label="Resolved"
                                            />
                                        ) : (
                                            <StatusBadge
                                                status={incident.severity}
                                                label={
                                                    incident.severity ===
                                                    'critical'
                                                        ? 'Critical · Open'
                                                        : 'Warning · Open'
                                                }
                                            />
                                        ),
                                },
                                {
                                    header: 'Opened',
                                    className: 'tabular-nums',
                                    cell: (incident) =>
                                        formatTime(incident.opened_at),
                                },
                                {
                                    header: 'Resolved',
                                    className: 'tabular-nums',
                                    cell: (incident) =>
                                        incident.resolved_at
                                            ? formatTime(incident.resolved_at)
                                            : '—',
                                },
                            ]}
                        />
                    </Panel>
                )}
                <Panel
                    title="Report history"
                    flush
                    actions={
                        <HistoryFilter
                            range={range}
                            only={['reports', 'range']}
                        />
                    }
                >
                    {reports.data.length === 0 ? (
                        <EmptyState
                            title={
                                range.from || range.to
                                    ? 'No agent reports in this period'
                                    : 'No agent reports yet'
                            }
                        />
                    ) : (
                        <DataTable
                            caption="Agent report history"
                            rows={reports.data}
                            rowKey={(report) => report.id}
                            columns={[
                                {
                                    header: 'Observed at',
                                    primary: true,
                                    className: 'tabular-nums',
                                    cell: (report) =>
                                        formatTime(report.observed_at),
                                },
                                {
                                    header: 'Agent',
                                    className: 'font-mono text-xs',
                                    cell: (report) => report.agent_version,
                                },
                                {
                                    header: 'CPU',
                                    className: 'tabular-nums',
                                    cell: (report) => usage(report, 'cpu'),
                                },
                                {
                                    header: 'RAM',
                                    className: 'tabular-nums',
                                    cell: (report) => usage(report, 'memory'),
                                },
                                {
                                    header: 'Root disk',
                                    className: 'tabular-nums',
                                    cell: (report) => usage(report, 'disk'),
                                },
                            ]}
                        />
                    )}
                </Panel>
            </div>
            <Pagination page={reports} label="Report pages" />
            <Modal
                open={dialog === 'new' || editing !== null}
                onClose={() => setDialog(null)}
                title={editing ? 'Edit tracked service' : 'Track a service'}
            >
                <ServiceForm
                    key={editing?.id ?? 'new'}
                    serverId={server.id}
                    service={editing}
                    applications={applicationOptions}
                    onFinish={() => setDialog(null)}
                />
            </Modal>
        </AdminLayout>
    );
}
