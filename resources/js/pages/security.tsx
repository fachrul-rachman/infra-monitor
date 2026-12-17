import { Head, useForm, usePoll } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AdminLayout from '../components/admin-layout';
import {
    Button,
    DataTable,
    EmptyState,
    Field,
    PageHeader,
    Pagination,
    Panel,
    StatusBadge,
    controlClass,
} from '../components/ui';
import type { Status } from '../components/ui';
import { formatTime } from '../lib/time';
import { cn } from '../lib/utils';

type Server = { id: number; name: string; agentId: string | null };
type Finding = {
    id: number;
    server: string | null;
    agentId: string;
    eventId: string;
    ruleId: string;
    severity: string;
    observedAt: string;
    closedAt: string | null;
    closureReason: string | null;
};

function severityStatus(severity: string): Status {
    if (severity === 'critical') {
        return 'critical';
    }

    return severity === 'high' || severity === 'medium' ? 'warning' : 'unknown';
}

function FindingReview({ finding }: { finding: Finding }) {
    const form = useForm({ reason: '' });
    const [closing, setClosing] = useState(false);

    function close(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post('/security/findings/' + finding.id + '/close', {
            preserveScroll: true,
            onSuccess: () => setClosing(false),
        });
    }

    if (finding.closedAt) {
        return (
            <div className="break-words">
                <p>Closed {formatTime(finding.closedAt)}</p>
                <p className="text-fg-2">{finding.closureReason}</p>
            </div>
        );
    }

    if (!closing) {
        return (
            <Button type="button" onClick={() => setClosing(true)}>
                Review and close
            </Button>
        );
    }

    return (
        <form onSubmit={close} className="grid gap-4 text-left">
            <Field label="Closure reason" error={form.errors.reason}>
                <textarea
                    required
                    maxLength={500}
                    rows={2}
                    className={cn(controlClass, 'h-auto py-2 md:h-auto')}
                    value={form.data.reason}
                    aria-invalid={Boolean(form.errors.reason)}
                    onChange={(event) =>
                        form.setData('reason', event.target.value)
                    }
                />
            </Field>
            <div className="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    variant="primary"
                    disabled={form.processing}
                >
                    Close finding
                </Button>
                <Button type="button" onClick={() => setClosing(false)}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}

export default function Security({
    coverage,
    servers,
    mappingAvailable,
    findings,
}: {
    coverage: {
        status: string;
        mappedServers: number;
        lastSuccess: string | null;
        openCritical: number;
    };
    servers: Server[];
    mappingAvailable: boolean;
    findings: {
        data: Finding[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}) {
    const [serverId, setServerId] = useState('');
    const form = useForm({ agent_id: '' });
    usePoll(60_000, { only: ['coverage', 'findings'] });

    function map(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (serverId) {
            form.patch('/security/servers/' + serverId, {
                preserveScroll: true,
            });
        }
    }

    return (
        <AdminLayout>
            <Head title="Security" />
            <PageHeader title="Security" />
            <div className="grid gap-4">
                <Panel title="Wazuh coverage">
                    <div className="grid gap-2">
                        <p>
                            {coverage.status} ·{' '}
                            <span className="tabular-nums">
                                {coverage.mappedServers}
                            </span>{' '}
                            mapped servers
                        </p>
                        {coverage.lastSuccess && (
                            <p className="text-fg-2">
                                Last completed sync{' '}
                                <time
                                    dateTime={coverage.lastSuccess}
                                    className="font-mono text-xs"
                                >
                                    {formatTime(coverage.lastSuccess)}
                                </time>
                            </p>
                        )}
                        {coverage.openCritical > 0 && (
                            <StatusBadge
                                status="critical"
                                label={
                                    'Open critical findings: ' +
                                    coverage.openCritical
                                }
                            />
                        )}
                        <p className="text-fg-2">
                            Application security headers · Not monitored
                        </p>
                    </div>
                </Panel>
                {mappingAvailable && servers.length > 0 && (
                    <Panel title="Link a Wazuh agent">
                        <form onSubmit={map} className="grid gap-4">
                            <p className="text-fg-2">
                                Use the agent ID you verified in Wazuh. Clear
                                the field to remove a link.
                            </p>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label="Registered server">
                                    <select
                                        required
                                        value={serverId}
                                        className={controlClass}
                                        onChange={(event) => {
                                            const id = event.target.value;
                                            setServerId(id);
                                            form.clearErrors();
                                            form.setData(
                                                'agent_id',
                                                servers.find(
                                                    (server) =>
                                                        String(server.id) ===
                                                        id,
                                                )?.agentId ?? '',
                                            );
                                        }}
                                    >
                                        <option value="">
                                            Select a server
                                        </option>
                                        {servers.map((server) => (
                                            <option
                                                key={server.id}
                                                value={server.id}
                                            >
                                                {server.name}
                                            </option>
                                        ))}
                                    </select>
                                </Field>
                                <Field
                                    label="Wazuh agent ID"
                                    error={form.errors.agent_id}
                                >
                                    <input
                                        value={form.data.agent_id}
                                        onChange={(event) =>
                                            form.setData(
                                                'agent_id',
                                                event.target.value,
                                            )
                                        }
                                        inputMode="numeric"
                                        maxLength={24}
                                        aria-invalid={Boolean(
                                            form.errors.agent_id,
                                        )}
                                        className={cn(
                                            controlClass,
                                            'font-mono',
                                        )}
                                    />
                                </Field>
                            </div>
                            <div>
                                <Button
                                    type="submit"
                                    variant="primary"
                                    disabled={!serverId || form.processing}
                                >
                                    Save agent link
                                </Button>
                            </div>
                        </form>
                    </Panel>
                )}
                <Panel title="Wazuh findings" flush>
                    {findings.data.length === 0 ? (
                        <EmptyState title="No findings on this page" />
                    ) : (
                        <DataTable
                            caption="Wazuh findings"
                            rows={findings.data}
                            rowKey={(finding) => finding.id}
                            columns={[
                                {
                                    header: 'Finding',
                                    primary: true,
                                    cell: (finding) => (
                                        <div className="break-words">
                                            <p className="font-medium">
                                                {finding.server ??
                                                    'Unavailable server'}
                                            </p>
                                            <p className="font-mono text-xs text-fg-2">
                                                Rule {finding.ruleId}
                                            </p>
                                        </div>
                                    ),
                                },
                                {
                                    header: 'Severity',
                                    cell: (finding) => (
                                        <StatusBadge
                                            status={severityStatus(
                                                finding.severity,
                                            )}
                                            label={
                                                finding.severity
                                                    .charAt(0)
                                                    .toUpperCase() +
                                                finding.severity.slice(1)
                                            }
                                        />
                                    ),
                                },
                                {
                                    header: 'Observed',
                                    className: 'font-mono text-xs text-fg-2',
                                    cell: (finding) =>
                                        formatTime(finding.observedAt),
                                },
                                {
                                    header: 'Wazuh agent and event',
                                    className:
                                        'font-mono text-xs break-all text-fg-2',
                                    cell: (finding) => (
                                        <>
                                            <p>Agent {finding.agentId}</p>
                                            <p>Event {finding.eventId}</p>
                                        </>
                                    ),
                                },
                                {
                                    header: 'Review',
                                    primary: true,
                                    cell: (finding) => (
                                        <FindingReview finding={finding} />
                                    ),
                                },
                            ]}
                        />
                    )}
                </Panel>
            </div>
            <Pagination page={findings} label="Findings pages" />
        </AdminLayout>
    );
}
