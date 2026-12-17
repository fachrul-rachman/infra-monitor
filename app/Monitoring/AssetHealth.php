<?php

namespace App\Monitoring;

use App\Models\BackupDefinition;
use App\Models\Incident;
use App\Models\Server;
use Carbon\CarbonImmutable;

/**
 * Owner-approved mapping (RD1, 2026-12-17) from each asset's own status text to
 * the shared health vocabulary. Applications already report a health value
 * through ExternalCheckStatus, so they need no mapping here.
 */
final class AssetHealth
{
    /**
     * An active critical incident is Critical. A stale heartbeat or any other active
     * incident is Warning. Load `latestReport`, `activeHeartbeatIncident` and
     * `activeIncidents` first to avoid extra queries.
     */
    public static function server(Server $server): Health
    {
        if ($server->activeIncidents->contains('severity', 'critical')) {
            return Health::Critical;
        }
        $coverage = ServerHeartbeat::coverage($server);

        return match (true) {
            $coverage === 'Stale', $server->activeIncidents->isNotEmpty() => Health::Warning,
            $coverage === 'Reporting' => Health::Healthy,
            default => Health::Unknown,
        };
    }

    /**
     * The words next to a server's status mark. An active incident other than a silent agent
     * is named by its severity, otherwise the report coverage is shown. Load the same
     * relations as for server().
     */
    public static function serverStatus(Server $server): string
    {
        $incident = $server->activeIncidents->firstWhere('severity', 'critical')
            ?? $server->activeIncidents->first(static fn (Incident $incident): bool => $incident->kind !== 'server_heartbeat');

        return $incident === null ? ServerHeartbeat::coverage($server) : ucfirst($incident->severity).' incident';
    }

    /** The schedule status, or "Unusually small" when the last success reported a suspiciously small file. */
    public static function backupStatus(BackupDefinition $backup, CarbonImmutable $now): string
    {
        $status = BackupSchedule::status($backup, $now);

        return $status === 'Succeeded' && $backup->activeIncidents()->where('kind', 'backup_size')->exists() ? 'Unusually small' : $status;
    }

    /** Maps a status from BackupSchedule::status() or BackupSchedule::runStatus(). */
    public static function backup(string $status): Health
    {
        return match ($status) {
            'Succeeded' => Health::Healthy,
            'Missed report', 'Overdue', 'Unusually small' => Health::Warning,
            'Failed' => Health::Critical,
            default => Health::Unknown,
        };
    }
}
