<?php

namespace App\Monitoring;

use App\Models\Application;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The chart data of a server or an application, shared by its detail page and the Overview card. */
final class UsageCharts
{
    /**
     * CPU, memory and disk readings as 15-minute maximums.
     *
     * @return array{since: int, until: int, bucket: int, points: list<array<string, int|null>>}
     */
    public static function server(Server $server, CarbonImmutable $since): array
    {
        return TimeSeries::chart($since, TimeSeries::maxPerBucket(
            DB::table('server_reports')->where('server_id', $server->id)->where('observed_at', '>=', $since)
                ->orderBy('observed_at')->get(['observed_at', ...ServerResources::METRICS]),
            'observed_at',
            ServerResources::METRICS,
        ));
    }

    /**
     * Response time and worst status per 15 minutes. Severity is 0 healthy, 1 unknown, 2 warning, 3 critical.
     *
     * @return array{since: int, until: int, bucket: int, points: list<array<string, int|null>>}
     */
    public static function application(Application $application, CarbonImmutable $since): array
    {
        $severity = ['healthy' => 0, 'unknown' => 1, 'warning' => 2, 'critical' => 3];
        $rows = DB::table('external_observations')->where('application_id', $application->id)
            ->where('checked_at', '>=', $since)->orderBy('checked_at')->get(['checked_at', 'latency_ms', 'confirmed_status'])
            ->map(static fn (object $row): object => (object) [
                'checked_at' => $row->checked_at, 'latency_ms' => $row->latency_ms,
                'severity' => $severity[$row->confirmed_status] ?? 1,
            ]);

        return TimeSeries::chart($since, TimeSeries::maxPerBucket($rows, 'checked_at', ['latency_ms', 'severity']));
    }
}
