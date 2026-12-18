<?php

namespace App\Monitoring;

use App\Models\Incident;
use App\Models\Server;
use App\Models\ServerReport;
use Carbon\CarbonImmutable;

/**
 * Resource alerts for a server. Values are hundredths of a percent, so 90% is 9000.
 * An incident opens after a run of high reports and resolves after a run of normal ones.
 */
final class ServerResources
{
    public const array METRICS = ['cpu', 'memory', 'disk'];

    /** How one reading compares with the limits. A missing reading is Unknown. */
    public static function level(string $metric, ?int $value): Health
    {
        if ($value === null) {
            return Health::Unknown;
        }
        $limits = self::limits($metric);

        return match (true) {
            $value >= $limits['critical'] => Health::Critical,
            $value >= $limits['warning'] => Health::Warning,
            default => Health::Healthy,
        };
    }

    /** @return array{warning: int, critical: int} */
    public static function limits(string $metric): array
    {
        $limits = config()->array('monitoring.resources.'.$metric);

        return ['warning' => (int) $limits['warning'], 'critical' => (int) $limits['critical']];
    }

    /**
     * The latest reading of each resource and how it compares with the limits.
     *
     * @return array{observed_at: string, metrics: array<string, array{value: int|null, level: string}>}|null
     */
    public static function usage(?ServerReport $report): ?array
    {
        if ($report === null) {
            return null;
        }

        return [
            'observed_at' => $report->observed_at->toIso8601String(),
            'metrics' => collect(self::METRICS)->mapWithKeys(static fn (string $metric): array => [
                $metric => ['value' => $report->{$metric}, 'level' => self::level($metric, $report->{$metric})->value],
            ])->all(),
        ];
    }

    /** Call inside the transaction that accepted a new report, with the server row locked. */
    public static function record(Server $server): void
    {
        $open = config()->integer('monitoring.resource_open_reports');
        $resolve = config()->integer('monitoring.resource_resolve_reports');
        $recent = $server->reports()->orderByDesc('observed_at')->orderByDesc('id')->limit(max($open, $resolve))->get();
        $latest = $recent->first();
        if ($latest === null) {
            return;
        }
        $at = CarbonImmutable::instance($latest->observed_at);

        foreach (self::METRICS as $metric) {
            $levels = $recent->map(static fn ($report): Health => self::level($metric, $report->{$metric}));
            $recentOpen = $levels->take($open);
            $high = $levels->count() >= $open && $recentOpen->every(static fn (Health $level): bool => in_array($level, [Health::Warning, Health::Critical], true));
            $critical = $high && $recentOpen->every(static fn (Health $level): bool => $level === Health::Critical);
            $normal = $levels->count() >= $resolve && $levels->take($resolve)->every(static fn (Health $level): bool => $level === Health::Healthy);
            $limits = self::limits($metric);
            $evidence = ['source' => 'server_resource', 'metric' => $metric, 'value' => $latest->{$metric}, ...$limits];

            $fingerprint = Incident::fingerprint('server_resource', 'server', $server->id, $metric);
            $incident = IncidentLifecycle::active($fingerprint);
            if ($incident === null) {
                if ($high) {
                    IncidentLifecycle::open('server_resource', $fingerprint, ['server_id' => $server->id], $critical ? 'critical' : 'warning', $evidence, $at);
                }

                continue;
            }

            if ($normal) {
                IncidentLifecycle::resolve($incident, $evidence, $at);

                continue;
            }
            $incident->fill(['latest_evidence' => $evidence, 'last_observed_at' => $at]);
            if ($critical && $incident->severity === 'warning') {
                $incident->fill(['severity' => 'critical', 'escalated_at' => $at]);
            }
            $incident->save();
        }
    }
}
