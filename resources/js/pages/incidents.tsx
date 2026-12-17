import { Head, Link, usePoll } from '@inertiajs/react';
import AdminLayout from '../components/admin-layout';
import {
    DataTable,
    EmptyState,
    Notice,
    PageHeader,
    Pagination,
    Panel,
    StatusBadge,
    buttonClass,
} from '../components/ui';
import { assetPath, problemTitle } from '../lib/incident';
import type { Asset, Evidence } from '../lib/incident';
import { formatTime } from '../lib/time';

export type IncidentRecord = {
    id: number;
    kind: string;
    asset: Asset;
    severity: 'warning' | 'critical';
    opened_at: string;
    last_observed_at: string;
    escalated_at: string | null;
    acknowledged_at: string | null;
    resolved_at: string | null;
    opening_evidence: Evidence;
    latest_evidence: Evidence;
    deliveries: {
        id: number;
        kind: string;
        status: string;
        attempts: number;
        failure: string | null;
    }[];
};

export default function Incidents({
    incidents,
    discordEnabled,
    lastDiscordTest,
    filtered,
}: {
    incidents: {
        data: IncidentRecord[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    discordEnabled: boolean;
    filtered: boolean;
    lastDiscordTest: {
        status: string;
        attempts: number;
        failure: string | null;
    } | null;
}) {
    usePoll(30_000, {
        only: ['incidents', 'discordEnabled', 'lastDiscordTest'],
    });

    return (
        <AdminLayout>
            <Head title="Incidents" />
            <PageHeader
                title="Incidents"
                actions={
                    filtered && (
                        <Link
                            href="/incidents"
                            className={buttonClass('secondary')}
                        >
                            Show all incidents
                        </Link>
                    )
                }
            />
            {!discordEnabled && (
                <Notice tone="warning">Discord delivery is paused</Notice>
            )}
            {lastDiscordTest && (
                <Notice>
                    Latest Discord test: {lastDiscordTest.status} ·{' '}
                    {lastDiscordTest.attempts} attempts
                    {lastDiscordTest.failure
                        ? ' · ' + lastDiscordTest.failure.replaceAll('_', ' ')
                        : ''}
                </Notice>
            )}
            <Panel flush>
                {incidents.data.length === 0 ? (
                    <EmptyState title="No problems detected">
                        This page lists only problems. Applications, servers and
                        backups that are fine appear under their own menus.
                    </EmptyState>
                ) : (
                    <DataTable
                        caption="Incidents"
                        rows={incidents.data}
                        rowKey={(incident) => incident.id}
                        columns={[
                            {
                                header: 'Incident',
                                primary: true,
                                cell: (incident) => (
                                    <Link
                                        href={'/incidents/' + incident.id}
                                        className="font-medium break-words underline-offset-4 hover:underline"
                                    >
                                        {incident.asset.name} · Incident #
                                        {incident.id}
                                    </Link>
                                ),
                            },
                            {
                                header: 'Problem',
                                cell: (incident) => (
                                    <Link
                                        href={assetPath(incident.asset)}
                                        className="underline-offset-4 hover:underline"
                                    >
                                        {problemTitle(
                                            incident.kind,
                                            incident.latest_evidence.metric ??
                                                incident.latest_evidence.status,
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
                                                (incident.severity ===
                                                'critical'
                                                    ? 'Critical'
                                                    : 'Warning') +
                                                ' · ' +
                                                (incident.acknowledged_at
                                                    ? 'Acknowledged'
                                                    : 'Open')
                                            }
                                        />
                                    ),
                            },
                            {
                                header: 'Opened',
                                className: 'font-mono text-xs text-fg-2',
                                cell: (incident) =>
                                    formatTime(incident.opened_at),
                            },
                        ]}
                    />
                )}
            </Panel>
            <Pagination
                page={incidents}
                label="Incident pages"
                previous="Previous page"
                next="Next page"
            />
        </AdminLayout>
    );
}
