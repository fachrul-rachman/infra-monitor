import { Head, Link, usePoll } from '@inertiajs/react';
import AdminLayout from '../components/admin-layout';
import ExternalCheckStatus from '../components/external-check-status';
import type { ExternalMonitor } from '../components/external-check-status';
import HealthBar, { statusOrder } from '../components/health-bar';
import type { Counts } from '../components/health-bar';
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

/** "1 critical · 2 unknown", or a plain all-clear when nothing is wrong. */
function problems(counts: Counts): string {
    const parts = statusOrder
        .filter((status) => status !== 'healthy' && counts[status] > 0)
        .map((status) => counts[status] + ' ' + status);

    return parts.length > 0 ? parts.join(' · ') : 'All healthy';
}

export default function Overview({
    health,
    security,
    counts,
    attention,
    generatedAt,
}: {
    health: Services;
    security: Security;
    counts: Record<(typeof kinds)[number]['key'], Counts>;
    attention: Attention[];
    generatedAt: string;
}) {
    usePoll(30_000, {
        only: ['health', 'security', 'counts', 'attention', 'generatedAt'],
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
                <div className="grid gap-4">
                    <GetStarted counts={counts} />
                    <Panel>
                        <p className="flex items-baseline gap-3">
                            <span className="font-mono text-5xl leading-none tabular-nums">
                                {total}
                            </span>
                            <span className="text-fg-2">assets monitored</span>
                        </p>
                        <HealthBar counts={totals} className="mt-6 h-6" />
                        <dl className="mt-6 grid grid-cols-2 gap-6 lg:grid-cols-4">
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

                    <div className="grid gap-4 xl:grid-cols-3">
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

                        <div className="grid content-start gap-4">
                            <Panel title="By type">
                                <ul className="grid gap-5">
                                    {kinds.map(({ key, title }) => (
                                        <li key={key} className="grid gap-2">
                                            <div className="flex items-baseline justify-between gap-4">
                                                <Link
                                                    href={'/' + key}
                                                    className="font-medium underline-offset-4 hover:underline"
                                                >
                                                    {title}
                                                </Link>
                                                <span className="font-mono tabular-nums">
                                                    {sum(counts[key])}
                                                </span>
                                            </div>
                                            <HealthBar
                                                counts={counts[key]}
                                                className="h-2"
                                            />
                                            <p className="text-fg-3">
                                                {sum(counts[key]) === 0
                                                    ? 'None registered'
                                                    : problems(counts[key])}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            </Panel>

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
                </div>
            )}
        </AdminLayout>
    );
}
