import { Head, Link, usePoll } from '@inertiajs/react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import AdminLayout from '../components/admin-layout';
import ExternalCheckStatus from '../components/external-check-status';
import type { ExternalMonitor } from '../components/external-check-status';
import HealthBar, { statusOrder } from '../components/health-bar';
import type { Counts } from '../components/health-bar';
import MeterBar, { levelWord, percent } from '../components/meter';
import { Sparkline, StatusStrip } from '../components/time-chart';
import type { Series } from '../components/time-chart';
import {
    DataTable,
    EmptyState,
    PageHeader,
    Panel,
    RelativeTime,
    Stat,
    StatusBadge,
    buttonClass,
} from '../components/ui';
import type { Status } from '../components/ui';
import { formatBytes } from '../lib/incident';
import { formatTime } from '../lib/time';
import { cn } from '../lib/utils';

type Services = { database: boolean; scheduler: boolean; queue: boolean };
type Security = { status: string; openCritical: number };
type Kind = 'application' | 'server' | 'backup';
type Attention = {
    kind: Kind;
    id: number;
    name: string;
    health: Status;
    label?: string;
    monitor?: ExternalMonitor;
};

const kinds = [
    { kind: 'application', key: 'applications', title: 'Applications' },
    { kind: 'server', key: 'servers', title: 'Servers' },
    { kind: 'backup', key: 'backups', title: 'Backups' },
] as const;

const paths: Record<Kind, string> = {
    application: '/applications/',
    server: '/servers/',
    backup: '/backups/',
};

const kindNames: Record<Kind, string> = {
    application: 'Application',
    server: 'Server',
    backup: 'Backup',
};

const sum = (counts: Counts) =>
    statusOrder.reduce((total, status) => total + counts[status], 0);

type Metric = 'cpu' | 'memory' | 'disk';
type Usage = {
    observed_at: string;
    metrics: Record<Metric, { value: number | null; level: Status }>;
};
type ServerCard = {
    id: number;
    name: string;
    environment: string;
    health: Status;
    status: string;
    usage: Usage | null;
    series: Series<Record<Metric, number | null>>;
};
type ApplicationCard = {
    id: number;
    name: string;
    environment: string;
    monitor: ExternalMonitor;
    latency_ms: number | null;
    http_status: number | null;
    usage: { cpu: number | null; memory_bytes: number } | null;
    series: Series<Record<'latency_ms' | 'severity', number | null>>;
};
type BackupCard = {
    id: number;
    name: string;
    environment: string;
    health: Status;
    status: string;
    timezone: string;
    runs: { outcome: string; size_bytes: number | null }[];
    last: {
        outcome: string;
        finished_at: string | null;
        size_bytes: number | null;
        manual: boolean;
    } | null;
    next_run: string | null;
};
type Cards = {
    servers: ServerCard[];
    applications: ApplicationCard[];
    backups: BackupCard[];
};
type Limits = Record<Metric, { warning: number; critical: number }>;

const metricNames: Record<Metric, string> = {
    cpu: 'CPU',
    memory: 'Memory',
    disk: 'Disk',
};

const cardClass =
    'relative min-w-0 rounded-xl border bg-card p-5 transition-colors duration-150 ease-soft hover:bg-raised';
// The name is the only link; it stretches over the whole card so the card is one target.
const cardLinkClass =
    'font-medium break-words after:absolute after:inset-0 after:rounded-xl';

function Section({
    title,
    href,
    count,
    children,
}: {
    title: string;
    href: string;
    count: number;
    children: ReactNode;
}) {
    const id = useId();

    return (
        <section aria-labelledby={id}>
            <h2
                id={id}
                className="mb-3 flex items-baseline gap-3 text-base font-medium"
            >
                <Link
                    href={href}
                    className="underline-offset-4 hover:underline"
                >
                    {title}
                </Link>
                <span className="font-mono text-fg-3 tabular-nums">
                    {count}
                </span>
            </h2>
            {children}
        </section>
    );
}

const innerTile = 'rounded-lg border bg-page p-4';
const bigFigure = 'font-mono text-3xl leading-9 tabular-nums';

/** One metric of a server: the figure, its level and, except for the slow disk, a small chart. */
function MetricTile({
    metric,
    reading,
    series,
    limit,
}: {
    metric: Metric;
    reading: { value: number | null; level: Status };
    series: Series<Record<Metric, number | null>>;
    limit: { warning: number; critical: number };
}) {
    const peak = series.points.reduce(
        (max, point) => Math.max(max, point[metric] ?? 0),
        0,
    );

    return (
        <div className={innerTile}>
            <p className="text-fg-2">{metricNames[metric]}</p>
            <div className="mt-1 flex items-end justify-between gap-3">
                <div className="min-w-0">
                    <p
                        className={cn(
                            bigFigure,
                            reading.level === 'critical' && 'text-crit',
                            reading.level === 'warning' && 'text-warn',
                        )}
                    >
                        {reading.value === null ? '—' : percent(reading.value)}
                        <span className="sr-only">
                            {' '}
                            ({levelWord(reading.level)})
                        </span>
                    </p>
                    <p className="text-fg-3">Last 24 hours</p>
                </div>
                {metric !== 'disk' && series.points.length > 0 && (
                    <div className="w-1/2 max-w-36 min-w-16">
                        <Sparkline
                            series={series}
                            value={metric}
                            domain={[0, 10000]}
                            marks={[
                                { value: limit.warning, tone: 'warn' },
                                { value: limit.critical, tone: 'crit' },
                            ]}
                            label={
                                metricNames[metric] +
                                ' over the last 24 hours, peak ' +
                                percent(peak)
                            }
                        />
                    </div>
                )}
            </div>
            {metric === 'disk' && (
                <MeterBar
                    label="Disk"
                    value={reading.value}
                    level={reading.level}
                    className="mt-3"
                />
            )}
        </div>
    );
}

function ServerTile({
    server,
    limits,
}: {
    server: ServerCard;
    limits: Limits;
}) {
    return (
        <article className={cardClass}>
            <header className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <Link
                        href={'/servers/' + server.id}
                        className={cardLinkClass}
                    >
                        {server.name}
                    </Link>
                    <p className="text-fg-3">
                        {server.environment}
                        {server.usage && (
                            <>
                                {' · Reported '}
                                <RelativeTime
                                    value={server.usage.observed_at}
                                />
                            </>
                        )}
                    </p>
                </div>
                <StatusBadge status={server.health} label={server.status} />
            </header>
            {server.usage ? (
                <div className="mt-4 grid gap-3 sm:grid-cols-3">
                    {(['cpu', 'memory', 'disk'] as const).map((metric) => (
                        <MetricTile
                            key={metric}
                            metric={metric}
                            reading={server.usage!.metrics[metric]}
                            series={server.series}
                            limit={limits[metric]}
                        />
                    ))}
                </div>
            ) : (
                <p className="mt-4 text-fg-2">Waiting for the first report</p>
            )}
        </article>
    );
}

function ApplicationTile({
    application,
    slowMs,
}: {
    application: ApplicationCard;
    slowMs: number;
}) {
    const { monitor, series } = application;
    const peak = series.points.reduce(
        (max, point) => Math.max(max, point.latency_ms ?? 0),
        0,
    );
    const bad = series.points.filter(
        (point) => (point.severity ?? 0) >= 2,
    ).length;

    return (
        <article className={cardClass}>
            <header className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <Link
                        href={'/applications/' + application.id}
                        className={cardLinkClass}
                    >
                        {application.name}
                    </Link>
                    <p className="text-fg-3">
                        {application.environment}
                        {monitor.last_checked_at && (
                            <>
                                {' · Checked '}
                                <RelativeTime value={monitor.last_checked_at} />
                            </>
                        )}
                    </p>
                </div>
                <div className="shrink-0">
                    <ExternalCheckStatus monitor={monitor} />
                </div>
            </header>
            <div className="mt-4 flex items-end justify-between gap-3">
                <div className="min-w-0">
                    <p className={bigFigure}>
                        {application.latency_ms === null
                            ? '—'
                            : application.latency_ms}
                        <span className="ml-1 font-sans text-base text-fg-3">
                            ms
                        </span>
                    </p>
                    <p className="text-fg-3">Last 24 hours</p>
                </div>
                {series.points.length > 0 && (
                    <div className="w-1/2 max-w-40 min-w-16">
                        <Sparkline
                            series={series}
                            value="latency_ms"
                            domain={[0, Math.max(peak * 1.15, 200)]}
                            marks={[{ value: slowMs, tone: 'warn' }]}
                            label={
                                'Response time over the last 24 hours, slowest ' +
                                peak +
                                ' ms'
                            }
                        />
                    </div>
                )}
            </div>
            {series.points.length > 0 && (
                <StatusStrip
                    series={series}
                    className="mt-3"
                    label={
                        bad +
                        ' of ' +
                        series.points.length +
                        ' periods in the last 24 hours had a warning or critical status.'
                    }
                />
            )}
            {application.usage && (
                <p className="mt-3 flex justify-between gap-3 text-fg-2">
                    <span>Usage</span>
                    <span className="font-mono text-fg tabular-nums">
                        {application.usage.cpu !== null &&
                            percent(application.usage.cpu) + ' · '}
                        {formatBytes(application.usage.memory_bytes)}
                    </span>
                </p>
            )}
        </article>
    );
}

/** The sizes of the last runs as small bars; a failed run is a full red bar. */
function RunBars({ runs }: { runs: BackupCard['runs'] }) {
    const largest = Math.max(1, ...runs.map((run) => run.size_bytes ?? 0));

    return (
        <div
            role="img"
            aria-label={
                'Size of the last ' +
                runs.length +
                ' runs, ' +
                runs.filter((run) => run.outcome !== 'succeeded').length +
                ' failed.'
            }
            className="flex h-10 w-1/2 max-w-36 min-w-16 items-end gap-1"
        >
            {runs.map((run, index) => (
                <div
                    key={index}
                    className={cn(
                        'min-w-1 flex-1 rounded-sm',
                        run.outcome === 'succeeded' ? 'bg-fg-3' : 'bg-crit',
                    )}
                    style={{
                        height:
                            run.outcome === 'succeeded'
                                ? Math.max(
                                      12,
                                      ((run.size_bytes ?? 0) / largest) * 100,
                                  ) + '%'
                                : '100%',
                    }}
                />
            ))}
        </div>
    );
}

function BackupTile({ backup }: { backup: BackupCard }) {
    const { last } = backup;

    return (
        <article className={cardClass}>
            <header className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <Link
                        href={'/backups/' + backup.id}
                        className={cardLinkClass}
                    >
                        {backup.name}
                    </Link>
                    <p className="text-fg-3">{backup.environment}</p>
                </div>
                <StatusBadge status={backup.health} label={backup.status} />
            </header>
            <div className="mt-4 flex items-end justify-between gap-3">
                <div className="min-w-0">
                    <p className={bigFigure}>
                        {last?.size_bytes != null
                            ? formatBytes(last.size_bytes)
                            : '—'}
                    </p>
                    <p className="text-fg-3">
                        {last === null ? (
                            'No run reported yet'
                        ) : (
                            <>
                                {last.outcome === 'succeeded'
                                    ? 'Succeeded'
                                    : 'Failed'}
                                {last.manual && ' (manual)'}
                                {last.finished_at && (
                                    <>
                                        {' · '}
                                        <RelativeTime
                                            value={last.finished_at}
                                        />
                                    </>
                                )}
                            </>
                        )}
                    </p>
                </div>
                {backup.runs.length > 0 && <RunBars runs={backup.runs} />}
            </div>
            {backup.next_run && (
                <p className="mt-3 flex justify-between gap-3 text-fg-2">
                    <span>Next run</span>
                    <span className="text-fg">
                        {formatTime(backup.next_run, backup.timezone)}
                    </span>
                </p>
            )}
        </article>
    );
}

/** The first-run checklist: server, backup, applications. Gone once all three exist. */
function GetStarted({
    counts,
}: {
    counts: Record<(typeof kinds)[number]['key'], Counts>;
}) {
    const steps = [
        {
            key: 'servers',
            title: 'Add your server',
            hint: 'The VPS that runs your applications.',
            href: '/servers?new=1',
            action: 'Add server',
        },
        {
            key: 'backups',
            title: 'Add your backup',
            hint: 'The schedule of your existing backup script.',
            href: '/backups?new=1',
            action: 'Add backup',
        },
        {
            key: 'applications',
            title: 'Add your applications',
            hint: 'Each one only needs its public address.',
            href: '/applications?new=1',
            action: 'Add application',
        },
    ] as const;
    const pending = steps.filter((step) => sum(counts[step.key]) === 0);

    if (pending.length === 0) {
        return null;
    }

    return (
        <Panel title="Get started">
            <ol className="grid gap-5">
                {steps.map((step, index) => (
                    <li
                        key={step.key}
                        className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3"
                    >
                        <div className="flex items-start gap-3">
                            <span className="font-mono text-fg-3 tabular-nums">
                                {index + 1}
                            </span>
                            <div>
                                <p className="font-medium">{step.title}</p>
                                <p className="text-fg-2">{step.hint}</p>
                            </div>
                        </div>
                        {pending.includes(step) ? (
                            <Link
                                href={step.href}
                                className={buttonClass(
                                    step === pending[0]
                                        ? 'primary'
                                        : 'secondary',
                                )}
                            >
                                {step.action}
                            </Link>
                        ) : (
                            <StatusBadge status="healthy" label="Done" />
                        )}
                    </li>
                ))}
            </ol>
        </Panel>
    );
}

export default function Overview({
    health,
    security,
    cards,
    limits,
    slowMs,
    counts,
    attention,
    generatedAt,
}: {
    health: Services;
    security: Security;
    cards: Cards;
    limits: Limits;
    slowMs: number;
    counts: Record<(typeof kinds)[number]['key'], Counts>;
    attention: Attention[];
    generatedAt: string;
}) {
    usePoll(60_000, {
        only: [
            'health',
            'security',
            'cards',
            'counts',
            'attention',
            'generatedAt',
        ],
    });

    const totals = Object.fromEntries(
        statusOrder.map((status) => [
            status,
            kinds.reduce((total, { key }) => total + counts[key][status], 0),
        ]),
    ) as Counts;
    const total = sum(totals);
    const services = [
        { label: 'Database', available: health.database },
        { label: 'Scheduler heartbeat', available: health.scheduler },
        { label: 'Queue worker heartbeat', available: health.queue },
    ];

    return (
        <AdminLayout>
            <Head title="Overview" />
            <PageHeader
                title="Overview"
                meta={
                    <>
                        Updated <RelativeTime value={generatedAt} />
                    </>
                }
            />
            {total === 0 ? (
                <GetStarted counts={counts} />
            ) : (
                <div className="grid gap-8">
                    <GetStarted counts={counts} />
                    <div className="grid gap-4 xl:grid-cols-3">
                        <Panel>
                            <p className="flex items-baseline gap-3">
                                <span className="font-mono text-5xl leading-none tabular-nums">
                                    {total}
                                </span>
                                <span className="text-fg-2">
                                    assets monitored
                                </span>
                            </p>
                            <HealthBar counts={totals} className="mt-6 h-6" />
                            <dl className="mt-6 grid grid-cols-2 gap-6">
                                {statusOrder.map((status) => (
                                    <Stat
                                        key={status}
                                        status={status}
                                        value={totals[status]}
                                        hint={
                                            Math.round(
                                                (totals[status] / total) * 100,
                                            ) + '% of assets'
                                        }
                                    />
                                ))}
                            </dl>
                        </Panel>

                        <Panel
                            title="Needs attention"
                            flush
                            className="xl:col-span-2"
                        >
                            {attention.length === 0 ? (
                                <EmptyState title="Nothing needs attention">
                                    Every monitored asset is healthy.
                                </EmptyState>
                            ) : (
                                <DataTable
                                    caption="Assets that need attention"
                                    rows={attention}
                                    rowKey={(item) => item.kind + item.id}
                                    columns={[
                                        {
                                            header: 'Asset',
                                            primary: true,
                                            cell: (item) => (
                                                <Link
                                                    href={
                                                        paths[item.kind] +
                                                        item.id
                                                    }
                                                    className="font-medium break-words underline-offset-4 hover:underline"
                                                >
                                                    {item.name}
                                                </Link>
                                            ),
                                        },
                                        {
                                            header: 'Type',
                                            className: 'text-fg-2',
                                            cell: (item) =>
                                                kindNames[item.kind],
                                        },
                                        {
                                            header: 'Status',
                                            cell: (item) =>
                                                item.monitor ? (
                                                    <ExternalCheckStatus
                                                        monitor={item.monitor}
                                                    />
                                                ) : (
                                                    <StatusBadge
                                                        status={item.health}
                                                        label={item.label}
                                                    />
                                                ),
                                        },
                                    ]}
                                />
                            )}
                        </Panel>
                    </div>

                    {cards.servers.length > 0 && (
                        <Section
                            title="Servers"
                            href="/servers"
                            count={cards.servers.length}
                        >
                            <div className="grid gap-4">
                                {cards.servers.map((server) => (
                                    <ServerTile
                                        key={server.id}
                                        server={server}
                                        limits={limits}
                                    />
                                ))}
                            </div>
                        </Section>
                    )}

                    {cards.applications.length > 0 && (
                        <Section
                            title="Applications"
                            href="/applications"
                            count={cards.applications.length}
                        >
                            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                                {cards.applications.map((application) => (
                                    <ApplicationTile
                                        key={application.id}
                                        application={application}
                                        slowMs={slowMs}
                                    />
                                ))}
                            </div>
                        </Section>
                    )}

                    <div className="grid items-start gap-8 xl:grid-cols-3">
                        {cards.backups.length > 0 && (
                            <div className="xl:col-span-2">
                                <Section
                                    title="Backups"
                                    href="/backups"
                                    count={cards.backups.length}
                                >
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {cards.backups.map((backup) => (
                                            <BackupTile
                                                key={backup.id}
                                                backup={backup}
                                            />
                                        ))}
                                    </div>
                                </Section>
                            </div>
                        )}

                        <Panel title="Infra Monitor services">
                            <dl className="divide-y">
                                {services.map(({ label, available }) => (
                                    <div
                                        key={label}
                                        className="flex items-center justify-between gap-4 py-3 first:pt-0"
                                    >
                                        <dt>{label}</dt>
                                        <dd>
                                            <StatusBadge
                                                status={
                                                    available
                                                        ? 'healthy'
                                                        : 'warning'
                                                }
                                                label={
                                                    available
                                                        ? 'Available'
                                                        : 'Unavailable'
                                                }
                                            />
                                        </dd>
                                    </div>
                                ))}
                                <div className="flex items-center justify-between gap-4 pt-3">
                                    <dt>
                                        <Link
                                            href="/security"
                                            className="underline-offset-4 hover:underline"
                                        >
                                            Security monitoring
                                        </Link>
                                    </dt>
                                    <dd className="flex flex-wrap items-center justify-end gap-x-3 text-fg-2">
                                        {security.openCritical > 0 && (
                                            <StatusBadge
                                                status="critical"
                                                label={
                                                    security.openCritical +
                                                    ' critical'
                                                }
                                            />
                                        )}
                                        {security.status}
                                    </dd>
                                </div>
                            </dl>
                        </Panel>
                    </div>
                </div>
            )}
        </AdminLayout>
    );
}
