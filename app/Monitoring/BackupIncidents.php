<?php

namespace App\Monitoring;

use App\Models\BackupDefinition;
use App\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Backup incidents (owner-approved defaults, 2026-12-17). A scheduled run that failed, was
 * never reported or overran opens one incident per backup. The next successful scheduled run
 * resolves it. A reported size of zero, or under half the median of the previous successful
 * runs, opens a separate Warning that the next normal-sized success resolves.
 */
final class BackupIncidents
{
    /** Fewest earlier sizes needed before the median rule applies. */
    public const int MEDIAN_MIN_RUNS = 3;

    /** How many earlier successful runs form the median. */
    public const int MEDIAN_RUNS = 7;

    private const array SEVERITY = ['Failed' => 'critical', 'Missed report' => 'warning', 'Overdue' => 'warning'];

    /** Re-checks every live backup. Scheduled every minute, so a silent or overdue run is noticed. */
    public static function sweep(): void
    {
        BackupDefinition::query()->whereNull('archived_at')->whereNotNull('token_hash')->lazyById()->each(
            static fn (BackupDefinition $backup) => DB::transaction(static function () use ($backup): void {
                $current = BackupDefinition::query()->lockForUpdate()->find($backup->id);
                if ($current !== null && $current->archived_at === null) {
                    self::evaluate($current, now()->toImmutable());
                }
            }, 3),
        );
    }

    /** Opens, updates or resolves the run incident from the latest scheduled run. Call inside a transaction. */
    public static function evaluate(BackupDefinition $backup, CarbonImmutable $now): void
    {
        $run = $backup->runs()->whereNotNull('scheduled_for')->where('scheduled_for', '<=', $now)
            ->orderByDesc('scheduled_for')->first();
        if ($run === null) {
            return;
        }

        $status = BackupSchedule::runStatus($run, $now);
        $fingerprint = 'backup_run:backup:'.$backup->id;
        $incident = IncidentLifecycle::active($fingerprint);
        $evidence = ['source' => 'backup_run', 'status' => $status, 'scheduled_for' => $run->scheduled_for?->toIso8601String()];

        if (isset(self::SEVERITY[$status])) {
            $severity = self::SEVERITY[$status];
            if ($incident === null) {
                IncidentLifecycle::open('backup_run', $fingerprint, ['backup_definition_id' => $backup->id], $severity, $evidence, $now);
            } elseif (($incident->latest_evidence['status'] ?? null) !== $status) {
                $incident->fill([
                    'latest_evidence' => $evidence, 'last_observed_at' => $now,
                    'severity' => $severity === 'critical' ? 'critical' : $incident->severity,
                ])->save();
            }
        } elseif ($status === 'Succeeded' && $incident !== null) {
            IncidentLifecycle::resolve($incident, $evidence, $now);
        }
    }

    /** Compares a just-reported size with earlier successful runs. A run that reported no size changes nothing. */
    public static function recordSize(BackupDefinition $backup, BackupRun $run, CarbonImmutable $now): void
    {
        if ($run->size_bytes === null) {
            return;
        }

        $earlier = $backup->runs()->where('outcome', 'succeeded')->whereNotNull('size_bytes')->where('id', '!=', $run->id)
            ->orderByDesc('finished_at')->limit(self::MEDIAN_RUNS)->pluck('size_bytes')->map(static fn (mixed $size): int => (int) $size);
        $median = $earlier->count() >= self::MEDIAN_MIN_RUNS ? self::median($earlier->all()) : null;
        $small = $run->size_bytes === 0 || ($median !== null && $run->size_bytes * 2 < $median);

        $fingerprint = 'backup_size:backup:'.$backup->id;
        $incident = IncidentLifecycle::active($fingerprint);
        $evidence = ['source' => 'backup_size', 'size_bytes' => $run->size_bytes, 'median_bytes' => $median];
        if ($small && $incident === null) {
            IncidentLifecycle::open('backup_size', $fingerprint, ['backup_definition_id' => $backup->id], 'warning', $evidence, $now);
        } elseif (! $small && $incident !== null) {
            IncidentLifecycle::resolve($incident, $evidence, $now);
        }
    }

    /** @param array<int, int> $sizes */
    private static function median(array $sizes): int
    {
        sort($sizes);
        $middle = intdiv(count($sizes), 2);

        return count($sizes) % 2 === 1 ? $sizes[$middle] : intdiv($sizes[$middle - 1] + $sizes[$middle], 2);
    }
}
