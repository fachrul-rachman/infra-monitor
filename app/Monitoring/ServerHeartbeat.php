<?php

namespace App\Monitoring;

use App\Models\Incident;
use App\Models\Server;
use App\Models\ServerComponentSample;
use App\Models\ServerReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ServerHeartbeat
{
    public const int FRESHNESS_MINUTES = 3;

    public const int REPORT_RETENTION_DAYS = 30;

    public static function coverage(Server $server): string
    {
        return match (true) {
            $server->archived_at !== null => 'Archived',
            $server->agent_token_hash === null => 'Agent unconfigured',
            $server->latestReport === null => $server->activeHeartbeatIncident === null ? 'Awaiting first report' : 'Stale',
            $server->latestReport->observed_at->addMinutes(self::FRESHNESS_MINUTES)->lte(now()) => 'Stale',
            default => 'Reporting',
        };
    }

    /** @return array<string, mixed> */
    private static function evidence(): array
    {
        return ['source' => 'server_heartbeat', 'freshness_minutes' => self::FRESHNESS_MINUTES];
    }

    public static function pruneHistory(): void
    {
        $cutoff = now()->subDays(self::REPORT_RETENTION_DAYS);
        ServerReport::query()->where('received_at', '<', $cutoff)->delete();
        ServerComponentSample::query()->where('observed_at', '<', $cutoff)->delete();
        // Resolved server incidents of every kind keep the same 30-day window.
        Incident::query()->where('kind', 'like', 'server_%')->where('resolved_at', '<', $cutoff)->delete();
    }

    public static function evaluateMissingReports(): void
    {
        foreach (Server::query()->whereNull('archived_at')->whereNotNull('agent_token_hash')->lazyById() as $server) {
            DB::transaction(static function () use ($server): void {
                $current = Server::query()->lockForUpdate()->findOrFail($server->id);
                if ($current->archived_at === null && $current->agent_token_hash !== null) {
                    self::openIfStale($current, $current->latestReport()->first(), now()->toImmutable());
                }
            });
        }
    }

    public static function openIfStale(Server $server, ?ServerReport $previous, CarbonImmutable $now): void
    {
        if ($previous !== null && $previous->observed_at->addMinutes(self::FRESHNESS_MINUTES)->lte($now)
            && ! $server->activeHeartbeatIncident()->exists()) {
            IncidentLifecycle::open(
                'server_heartbeat',
                Incident::fingerprint('server_heartbeat', 'server', $server->id),
                ['server_id' => $server->id],
                'warning',
                self::evidence(),
                $previous->observed_at->addMinutes(self::FRESHNESS_MINUTES),
            );
        }
    }

    public static function recover(Server $server, ServerReport $report, ?ServerReport $previous, CarbonImmutable $now): void
    {
        $incident = $server->activeHeartbeatIncident()->first();
        if ($incident !== null && $previous !== null
            && $previous->observed_at->gte($incident->opened_at)
            && $report->observed_at->gt($previous->observed_at)
            && $previous->observed_at->addMinutes(self::FRESHNESS_MINUTES)->gt($now)
            && $report->observed_at->addMinutes(self::FRESHNESS_MINUTES)->gt($now)) {
            IncidentLifecycle::resolve($incident, self::evidence(), $now);
        }
    }
}
