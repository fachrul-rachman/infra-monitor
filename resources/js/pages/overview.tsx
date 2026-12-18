import { Head, Link, usePoll } from '@inertiajs/react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import AdminLayout from '../components/admin-layout';
import ExternalCheckStatus from '../components/external-check-status';
import type { ExternalMonitor } from '../components/external-check-status';
import HealthBar, { statusOrder } from '../components/health-bar';
import type { Counts } from '../components/health-bar';
import Meter from '../components/meter';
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

type Usage = {
    observed_at: string;
    metrics: Record<
        'cpu' | 'memory' | 'disk',
        { value: number | null; level: Status }
    >;
};
type ServerCard = {
    id: number;
    name: string;
    environment: string;
    health: Status;
    status: string;
    usage: Usage | null;
};
type ApplicationCard = {
    id: number;
    name: string;
    environment: string;
    monitor: ExternalMonitor;
    latency_ms: number | null;
    http_status: number | null;
    usage: { cpu: number | null; memory_bytes: number } | null;
};
type BackupCard = {
    id: number;
    name: string;
    environment: string;
    health: Status;
    status: string;
    timezone: string;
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

function ServerTile({ server }: { server: ServerCard }) {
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
                    <p className="text-fg-3">{server.environment}</p>
                </div>
                <StatusBadge status={server.health} label={server.status} />
            </header>
            {server.usage ? (
                <>
                    <div className="mt-5 grid gap-4">
                        <Meter label="CPU" {...server.usage.metrics.cpu} />
                        <Meter
                            label="Memory"
                            {...server.usage.metrics.memory}
                        />
                        <Meter label="Disk" {...server.usage.metrics.disk} />
                    </div>
                    <p className="mt-4 text-fg-3">
                        Reported{' '}
                        <RelativeTime value={server.usage.observed_at} />
                    </p>
                </>
            ) : (
                <p className="mt-5 text-fg-2">Waiting for the first report</p>
            )}
        </article>
    );
}

function ApplicationTile({ application }: { application: ApplicationCard }) {
    const { monitor } = application;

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
                    <p className="text-fg-3">{application.environment}</p>
                </div>
                <div className="shrink-0">
                    <ExternalCheckStatus monitor={monitor} />
                </div>
            </header>
            <dl className="mt-4 grid gap-1 text-fg-2">
                {application.latency_ms !== null && (
                    <div className="flex justify-between gap-3">
                        <dt>Response</dt>
                        <dd className="font-mono text-fg tabular-nums">
                            {application.latency_ms} ms
                            {application.http_status !== null &&
                                ' · ' + application.http_status}
                        </dd>
                    </div>
                )}
                {application.usage && (
                    <div className="flex justify-between gap-3">
                        <dt>Usage</dt>
                        <dd className="font-mono text-fg tabular-nums">
                            {application.usage.cpu !== null &&
                                Number(
                                    (application.usage.cpu / 100).toFixed(1),
                                ) + '% · '}
                            {formatBytes(application.usage.memory_bytes)}
                        </dd>
                    </div>
                )}
                {monitor.last_checked_at && (
                    <div className="flex justify-between gap-3">
                        <dt>Checked</dt>
                        <dd className="text-fg">
                            <RelativeTime value={monitor.last_checked_at} />
                        </dd>
                    </div>
                )}
            </dl>
        </article>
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
            <dl className="mt-4 grid gap-1 text-fg-2">
                <div className="flex justify-between gap-3">
                    <dt>Last run</dt>
                    <dd className="text-fg">
                        {last === null ? (
                            'None reported'
                        ) : (
                            <>
                                {last.outcome === 'succeeded'
                                    ? 'Succeeded'
                                    : 'Failed'}
                                {last.manual && ' (manual)'}
                                {last.size_bytes !== null &&
                                    ' · ' + formatBytes(last.size_bytes)}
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
                    </dd>
                </div>
                {backup.next_run && (
                    <div className="flex justify-between gap-3">
                        <dt>Next run</dt>
                        <dd className="text-fg">
                            {formatTime(backup.next_run, backup.timezone)}
                        </dd>
                    </div>
                )}
            </dl>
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
    counts,
    attention,
    generatedAt,
}: {
    health: Services;
    security: Security;
    cards: Cards;
    counts: Record<(typeof kinds)[number]['key'], Counts>;
    attention: Attention[];
    generatedAt: string;
}) {
    usePoll(30_000, {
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
                            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                {cards.servers.map((server) => (
                                    <ServerTile
                                        key={server.id}
                                        server={server}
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
