<?php

namespace App\Monitoring;

use App\Models\BackupDefinition;
use App\Models\BackupRun;
use App\Models\Incident;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class BackupSchedule
{
    public const int START_GRACE_MINUTES = 30;

    public const int COMPLETION_HOURS = 2;

    public const int RETENTION_DAYS = 30;

    public static function onLocalDate(BackupDefinition $backup, CarbonImmutable $reference): CarbonImmutable
    {
        $date = $reference->setTimezone($backup->timezone)->toDateString();

        return CarbonImmutable::parse($date.' '.$backup->daily_time, $backup->timezone)->utc();
    }

    public static function nextAfter(BackupDefinition $backup, CarbonImmutable $reference): CarbonImmutable
    {
        $today = self::onLocalDate($backup, $reference);

        return $today->gt($reference)
            ? $today
            : self::onLocalDate($backup, $reference->setTimezone($backup->timezone)->addDay());
    }

    public static function restart(BackupDefinition $backup, CarbonImmutable $now): void
    {
        $backup->schedule_since = $now;
        $backup->next_evaluation_at = self::nextAfter($backup, $now);
    }

    /** The status of the latest scheduled window, or why the backup has none yet. */
    public static function status(BackupDefinition $backup, CarbonImmutable $now): string
    {
        $slot = self::onLocalDate($backup, $now);
        if ($slot->gt($now)) {
            $slot = self::onLocalDate($backup, $now->setTimezone($backup->timezone)->subDay());
        }

        return match (true) {
            $backup->archived_at !== null => 'Archived',
            $backup->token_hash === null => 'Reporting not configured',
            $slot->lt($backup->schedule_since) => 'Awaiting first scheduled run',
            default => self::scheduledStatus($backup, $slot, $now),
        };
    }

    public static function runStatus(BackupRun $run, CarbonImmutable $now): string
    {
        return match (true) {
            $run->outcome === 'succeeded' => 'Succeeded',
            $run->outcome === 'failed' => 'Failed',
            self::deadlinePassed($run, $now) => 'Overdue',
            $run->started_at !== null => 'Running',
            default => 'Missed report',
        };
    }

    public static function deadlinePassed(BackupRun $run, CarbonImmutable $now): bool
    {
        return $run->started_at !== null
            && ($run->finished_received_at ?? $now)->gte($run->started_at->addHours(self::COMPLETION_HOURS));
    }

    private static function scheduledStatus(BackupDefinition $backup, CarbonImmutable $slot, CarbonImmutable $now): string
    {
        $run = $backup->runs()->where('scheduled_for', $slot)->first();
        if ($run !== null) {
            return self::runStatus($run, $now);
        }

        return $now->gte($slot->addMinutes(self::START_GRACE_MINUTES)) ? 'Missed report' : 'Awaiting scheduled report';
    }

    public static function recordMissedWindows(): void
    {
        $now = now()->toImmutable();
        $due = $now->subMinutes(self::START_GRACE_MINUTES);
        BackupDefinition::query()->whereNull('archived_at')->whereNotNull('token_hash')
            ->where('next_evaluation_at', '<=', $due)->lazyById()->each(
                static function (BackupDefinition $backup) use ($now, $due): void {
                    DB::transaction(static function () use ($backup, $now, $due): void {
                        $current = BackupDefinition::query()->lockForUpdate()->findOrFail($backup->id);
                        if ($current->archived_at !== null || $current->token_hash === null || $current->next_evaluation_at->gt($due)) {
                            return;
                        }

                        $floor = $now->subDays(self::RETENTION_DAYS);
                        $slot = $current->next_evaluation_at;
                        if ($slot->lt($floor)) {
                            $slot = self::nextAfter($current, $floor);
                        }
                        while ($slot->lte($due)) {
                            $current->runs()->firstOrCreate(
                                ['scheduled_for' => $slot],
                                ['missed_at' => $slot->addMinutes(self::START_GRACE_MINUTES)],
                            );
                            $slot = self::nextAfter($current, $slot);
                        }

                        $current->next_evaluation_at = $slot;
                        $current->save();
                    }, 3);
                },
            );
    }

    public static function pruneHistory(): void
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);
        Incident::query()->where('kind', 'like', 'backup_%')->where('resolved_at', '<', $cutoff)->delete();
        $expired = static function ($runs) use ($cutoff): void {
            $runs->where(static function ($history) use ($cutoff): void {
                $history->where('updated_at', '<', $cutoff)
                    ->orWhere(static fn ($missed) => $missed->whereNull('run_id')->where('missed_at', '<', $cutoff));
            });
        };
        BackupDefinition::query()->whereHas('runs', $expired)
            ->lazyById()->each(static function (BackupDefinition $backup) use ($expired): void {
                DB::transaction(static function () use ($backup, $expired): void {
                    $current = BackupDefinition::query()->lockForUpdate()->findOrFail($backup->id);
                    $runs = $current->runs();
                    $expired($runs);
                    $runs->delete();
                }, 3);
            });
    }
}
