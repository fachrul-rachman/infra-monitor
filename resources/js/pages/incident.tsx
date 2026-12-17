import { Head, Link, useForm, usePoll } from '@inertiajs/react';
import AdminLayout from '../components/admin-layout';
import {
    Button,
    DataTable,
    EmptyState,
    Notice,
    PageHeader,
    Panel,
    StatusBadge,
} from '../components/ui';
import {
    assetPath,
    describeEvidence,
    guidance,
    problemTitle,
} from '../lib/incident';
import { formatTime } from '../lib/time';
import type { IncidentRecord } from './incidents';

function sentence(value: string) {
    return value.charAt(0).toUpperCase() + value.slice(1);
}

export default function Incident({
    incident,
    discordEnabled,
}: {
    incident: IncidentRecord;
    discordEnabled: boolean;
}) {
    usePoll(30_000, { only: ['incident', 'discordEnabled'] });
    const acknowledge = useForm({});
    const stages = [
        ['Opened', incident.opened_at],
        ['Escalated', incident.escalated_at],
        ['Acknowledged', incident.acknowledged_at],
        ['Resolved', incident.resolved_at],
    ]
        .filter((stage): stage is [string, string] => stage[1] !== null)
        .sort((a, b) => a[1].localeCompare(b[1]));
    const opening = describeEvidence(incident.opening_evidence);
    const latest = describeEvidence(incident.latest_evidence);
    // The opening time is already in the timeline, so it is not repeated here.
    const sameObservation =
        incident.opened_at === incident.last_observed_at && opening === latest;

    return (
        <AdminLayout>
            <Head title={'Incident #' + incident.id} />
            <PageHeader
                title={'Incident #' + incident.id}
                back={{ href: '/incidents', label: 'Incidents' }}
                status={
                    incident.resolved_at ? (
                        <StatusBadge status="healthy" label="Resolved" />
                    ) : (
                        <StatusBadge
                            status={incident.severity}
                            label={
                                (incident.severity === 'critical'
                                    ? 'Critical'
                                    : 'Warning') + ' · Open'
                            }
                        />
                    )
                }
                meta={
                    <>
                        {problemTitle(
                            incident.kind,
                            incident.latest_evidence.metric ??
                                incident.latest_evidence.status,
                        )}{' '}
                        ·{' '}
                        <Link
                            className="underline underline-offset-4 hover:text-fg"
                            href={assetPath(incident.asset)}
                        >
                            {incident.asset.name}
                        </Link>
                    </>
                }
                actions={
                    !incident.resolved_at &&
                    !incident.acknowledged_at && (
                        <Button
                            type="button"
                            variant="primary"
                            disabled={acknowledge.processing}
                            onClick={() =>
                                acknowledge.post(
                                    '/incidents/' +
                                        incident.id +
                                        '/acknowledge',
                                )
                            }
                        >
                            Acknowledge
                        </Button>
                    )
                }
            />
            {!discordEnabled && (
                <Notice tone="warning">Discord delivery is paused</Notice>
            )}
            <div className="grid gap-4">
                <Panel title="Timeline">
                    <ol className="grid gap-3">
                        {stages.map(([label, at]) => (
                            <li
                                key={label}
                                className="flex flex-wrap items-baseline gap-x-4"
                            >
                                <time
                                    dateTime={at}
                                    className="font-mono text-xs text-fg-3"
                                >
                                    {formatTime(at)}
                                </time>
                                {label}
                            </li>
                        ))}
                    </ol>
                </Panel>
                <Panel title="Evidence">
                    <ul className="grid gap-3">
                        {sameObservation ? (
                            <li>
                                <span className="font-medium">
                                    Opening and latest observation
                                </span>
                                <p className="text-fg-2">{opening}</p>
                            </li>
                        ) : (
                            <>
                                <li>
                                    <span className="font-medium">
                                        Opening observation
                                    </span>
                                    <p className="text-fg-2">{opening}</p>
                                </li>
                                <li>
                                    <span className="font-medium">
                                        Most recent observation
                                    </span>
                                    <p className="font-mono text-xs text-fg-3">
                                        {formatTime(incident.last_observed_at)}
                                    </p>
                                    <p className="text-fg-2">{latest}</p>
                                </li>
                            </>
                        )}
                    </ul>
                    <p className="mt-4 text-fg-2">
                        {guidance(incident.kind, incident.asset)}
                    </p>
                </Panel>
                <Panel title="Discord delivery" flush>
                    {incident.deliveries.length === 0 ? (
                        <EmptyState title="No deliveries recorded" />
                    ) : (
                        <DataTable
                            caption="Discord deliveries"
                            rows={incident.deliveries}
                            rowKey={(delivery) => delivery.id}
                            columns={[
                                {
                                    header: 'Notification',
                                    primary: true,
                                    cell: (delivery) => (
                                        <span className="font-medium">
                                            {sentence(delivery.kind)}
                                        </span>
                                    ),
                                },
                                {
                                    header: 'Status',
                                    cell: (delivery) =>
                                        sentence(delivery.status),
                                },
                                {
                                    header: 'Attempts',
                                    className: 'tabular-nums',
                                    cell: (delivery) => delivery.attempts,
                                },
                                {
                                    header: 'Failure',
                                    className: 'text-fg-2',
                                    cell: (delivery) =>
                                        delivery.failure
                                            ? delivery.failure.replaceAll(
                                                  '_',
                                                  ' ',
                                              )
                                            : '—',
                                },
                            ]}
                        />
                    )}
                </Panel>
            </div>
        </AdminLayout>
    );
}
