import type { ReactNode } from 'react';
import { CodeBlock, Notice, Panel } from './ui';

type Step = { title: string; detail?: string; code?: string; label?: string };

/**
 * Steps to connect an agent or a script, filled with this record's ID. Tokens are
 * created only in the monitor's terminal and are never shown in the browser.
 * Open until the asset reports, then folded away.
 */
function ConnectPanel({
    title,
    configured,
    notice,
    steps,
}: {
    title: string;
    configured: boolean;
    notice?: ReactNode;
    steps: Step[];
}) {
    const list = (
        <>
            {notice}
            <ol className="grid grid-cols-1 gap-6">
                {steps.map((step, index) => (
                    <li
                        key={step.title}
                        className="grid min-w-0 grid-cols-1 gap-2"
                    >
                        <p className="font-medium">
                            <span className="mr-2 font-mono text-fg-3 tabular-nums">
                                {index + 1}
                            </span>
                            {step.title}
                        </p>
                        {step.detail && (
                            <p className="text-fg-2">{step.detail}</p>
                        )}
                        {step.code && (
                            <CodeBlock label={step.label ?? step.title}>
                                {step.code}
                            </CodeBlock>
                        )}
                    </li>
                ))}
            </ol>
        </>
    );

    if (configured) {
        return (
            <details className="group min-w-0 rounded-xl border bg-card">
                <summary className="cursor-pointer px-5 py-4 text-base font-medium">
                    {title}
                </summary>
                <div className="border-t p-5">{list}</div>
            </details>
        );
    }

    return <Panel title={title}>{list}</Panel>;
}

const httpsNotice = (origin: string) =>
    origin.startsWith('https://') ? null : (
        <Notice tone="warning">
            This monitor is open over plain HTTP. The agent and the backup
            reporter only accept an HTTPS address on the standard port, so use
            the public HTTPS address of the monitor in the steps below.
        </Notice>
    );

export function ServerConnectSteps({
    id,
    configured,
}: {
    id: number;
    configured: boolean;
}) {
    const origin = window.location.origin;

    return (
        <ConnectPanel
            title="Connect the agent"
            configured={configured}
            notice={httpsNotice(origin)}
            steps={[
                {
                    title: 'Create the one-time token on the monitor',
                    detail: 'Run this in a private terminal on the monitor. It prints the token once and replaces any earlier token for this server. Copy the token to the server through a private channel.',
                    code: 'php artisan monitor:server-token ' + id,
                    label: 'token command',
                },
                {
                    title: 'Install the agent files on the Debian server',
                    detail: 'As root, copy agent/monitoring_agent.py to /opt/monitoring-agent/ and agent/infra-monitor-agent.service and agent/infra-monitor-agent.timer to /etc/systemd/system/. Keep the files root-owned.',
                },
                {
                    title: 'Add the protected settings',
                    detail: 'Set the monitor address, then put the token alone in the token file. The token file must be readable only by root. To follow the CPU and memory of chosen services or Docker containers, also list them in TRACKED_SERVICES (containers as docker:name) and add the same names under Tracked services. Containers also need the optional timer below.',
                    code:
                        'install -d -m 0700 /etc/infra-monitor-agent\n' +
                        'echo "MONITOR_ORIGIN=' +
                        origin +
                        '" > /etc/infra-monitor-agent/origin\n' +
                        'install -m 0600 /dev/null /etc/infra-monitor-agent/token\n' +
                        '# paste the token alone into /etc/infra-monitor-agent/token\n' +
                        '# optional: echo "TRACKED_SERVICES=nginx.service,docker:web-1" >> /etc/infra-monitor-agent/origin\n' +
                        '# containers only: install agent/infra-monitor-containers.service and .timer in /etc/systemd/system,\n' +
                        '# then: systemctl enable --now infra-monitor-containers.timer',
                    label: 'settings commands',
                },
                {
                    title: 'Start the agent',
                    detail: 'The first report appears on this page within a minute. If it does not, journalctl -u infra-monitor-agent.service shows local errors.',
                    code:
                        'systemctl daemon-reload\n' +
                        'systemctl enable --now infra-monitor-agent.timer\n' +
                        'systemctl start infra-monitor-agent.service',
                    label: 'start commands',
                },
            ]}
        />
    );
}

export function BackupConnectSteps({
    id,
    configured,
}: {
    id: number;
    configured: boolean;
}) {
    const origin = window.location.origin;

    return (
        <ConnectPanel
            title="Connect the backup script"
            configured={configured}
            notice={httpsNotice(origin)}
            steps={[
                {
                    title: 'Create the one-time token on the monitor',
                    detail: 'Run this in a private terminal on the monitor. It prints the token once and replaces any earlier token for this backup.',
                    code: 'php artisan monitor:backup-token ' + id,
                    label: 'token command',
                },
                {
                    title: "Put the settings in the script's protected environment",
                    detail: 'Keep the token out of the script itself and out of version control.',
                    code:
                        'INFRA_MONITOR_ORIGIN=' +
                        origin +
                        '\nINFRA_MONITOR_BACKUP_TOKEN=<paste the token here>',
                    label: 'environment settings',
                },
                {
                    title: 'Report around the existing backup command',
                    detail: 'Copy docs/examples/backup_report.py to the server and wrap your backup command like this. Set SCHEDULED_FOR_UTC to the scheduled time in UTC with seconds at zero, or leave it empty for a manual run. A manual run does not satisfy the daily schedule. The --size-file option reports only the size of the backup file, so the monitor can warn when it looks too small. Remove it if you do not want that.',
                    code: `run_id=$(python3 -c 'import uuid; print(uuid.uuid4())') || run_id=

report_backup() {
    [ -n "$run_id" ] || return 0
    event=$1
    shift
    if [ -n "\${SCHEDULED_FOR_UTC:-}" ]; then
        timeout 8s python3 /path/to/backup_report.py "$event" "$run_id" --scheduled-for "$SCHEDULED_FOR_UTC" "$@" || true
    else
        timeout 8s python3 /path/to/backup_report.py "$event" "$run_id" "$@" || true
    fi
}

report_backup started
if /path/to/existing-backup; then
    report_backup succeeded --size-file /path/to/backup-file
    exit 0
else
    backup_status=$?
    report_backup failed
    exit "$backup_status"
fi`,
                    label: 'backup wrapper script',
                },
            ]}
        />
    );
}
