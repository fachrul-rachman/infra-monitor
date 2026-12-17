const metricNames: Record<string, string> = {
    cpu: 'CPU',
    memory: 'Memory',
    disk: 'Disk',
};

const outcomes: Record<string, string> = {
    ok: 'Expected response',
    slow: 'Slow response',
    unexpected_status: 'Unexpected HTTP response',
    dns_failure: 'DNS lookup failed',
    connection_failure: 'Connection failed',
    tls_failure: 'TLS verification failed',
    timeout: 'Check timed out',
};

/** What the server stored about one observation. The source says which fields exist. */
export type Evidence = {
    source?: string;
    outcome?: string;
    http_status?: number | null;
    latency_ms?: number | null;
    metric?: string;
    value?: number | null;
    warning?: number;
    critical?: number;
    freshness_minutes?: number;
    status?: string;
    size_bytes?: number;
    rule_id?: string;
    median_bytes?: number | null;
};

export type Asset = {
    kind: 'application' | 'server' | 'backup';
    id: number;
    name: string;
};

export function assetPath(asset: Asset): string {
    const base = {
        application: '/applications/',
        server: '/servers/',
        backup: '/backups/',
    };

    return base[asset.kind] + asset.id;
}

const backupTitles: Record<string, string> = {
    Failed: 'Backup failed',
    Overdue: 'Backup overdue',
};

/** A short name for the kind of problem, such as "CPU usage high". The detail is the metric or the run status. */
export function problemTitle(kind: string, detail?: string | null): string {
    if (kind === 'security_finding') {
        return 'Critical security finding';
    }
    if (kind === 'backup_run') {
        return backupTitles[detail ?? ''] ?? 'Backup not reported';
    }
    if (kind === 'backup_size') {
        return 'Backup unusually small';
    }
    if (kind === 'server_heartbeat') {
        return 'Agent not reporting';
    }
    if (kind === 'server_resource') {
        return (metricNames[detail ?? ''] ?? 'Resource') + ' usage high';
    }

    return 'Availability check failing';
}

export function formatBytes(bytes: number): string {
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const power = Math.min(
        units.length - 1,
        Math.floor(Math.log(Math.max(bytes, 1)) / Math.log(1024)),
    );

    return power === 0
        ? bytes + ' B'
        : (bytes / 1024 ** power).toFixed(1) + ' ' + units[power];
}

const backupLines: Record<string, string> = {
    Failed: 'The scheduled run reported a failure',
    Overdue: 'Started, but not finished within 2 hours',
};

const percent = (value: number | null | undefined, decimals: number) =>
    typeof value === 'number'
        ? (value / 100).toFixed(decimals) + '%'
        : 'unavailable';

/** One line of evidence, such as "CPU 94.0% · limit 90%". */
export function describeEvidence(evidence: Evidence): string {
    if (evidence.source === 'server_resource') {
        return (
            (metricNames[evidence.metric ?? ''] ?? 'Resource') +
            ' ' +
            percent(evidence.value, 1) +
            ' · limit ' +
            percent(evidence.warning, 0)
        );
    }
    if (evidence.source === 'security_finding') {
        return 'Wazuh rule ' + (evidence.rule_id ?? 'unknown');
    }
    if (evidence.source === 'backup_run') {
        return (
            backupLines[evidence.status ?? ''] ??
            'No report within 30 minutes of the scheduled time'
        );
    }
    if (evidence.source === 'backup_size') {
        return (
            'Size ' +
            formatBytes(evidence.size_bytes ?? 0) +
            (evidence.median_bytes == null
                ? ''
                : ' · usually about ' + formatBytes(evidence.median_bytes))
        );
    }
    if (evidence.source === 'server_heartbeat') {
        return (
            'No agent report for ' +
            (evidence.freshness_minutes ?? 3) +
            ' minutes'
        );
    }

    return (
        (outcomes[evidence.outcome ?? ''] ?? 'Unknown') +
        (evidence.http_status == null
            ? ''
            : ' · HTTP ' + evidence.http_status) +
        (evidence.latency_ms == null ? '' : ' · ' + evidence.latency_ms + ' ms')
    );
}

/** What to look at first, by kind of problem and asset. */
export function guidance(kind: string, asset: Asset): string {
    if (kind === 'security_finding') {
        return 'Review the finding under Security and close it with a note. A quiet sensor does not prove the problem is fixed.';
    }

    const where = {
        application: "the application's check history and service availability",
        server: "the server's report history and the services it runs",
        backup: "the backup script's log on the server and whether it can still reach this monitor",
    };

    return 'Underlying cause is unconfirmed. Review ' + where[asset.kind] + '.';
}
