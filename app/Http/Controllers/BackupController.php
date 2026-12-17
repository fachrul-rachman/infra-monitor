<?php

namespace App\Http\Controllers;

use App\Models\BackupDefinition;
use App\Models\BackupRun;
use App\Monitoring\AssetHealth;
use App\Monitoring\BackupSchedule;
use App\Monitoring\IncidentLifecycle;
use App\Support\AdminAccount;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class BackupController extends Controller
{
    public function index(): Response
    {
        $now = now()->toImmutable();

        return Inertia::render('backups', [
            'backups' => BackupDefinition::query()->latest('id')->simplePaginate(25)
                ->through(fn (BackupDefinition $backup): array => $this->summary($backup, $now)),
            'timezones' => DateTimeZone::listIdentifiers(),
        ]);
    }

    public function show(BackupDefinition $backup): Response
    {
        $now = now()->toImmutable();
        $lastAttempt = $backup->runs()->whereNotNull('first_received_at')
            ->orderByRaw('COALESCE(started_at, finished_at) DESC')->latest('id')->first();
        $lastAttemptAt = $lastAttempt === null ? null : ($lastAttempt->started_at ?? $lastAttempt->finished_at);
        $lastSuccess = $backup->runs()->where('outcome', 'succeeded')->latest('finished_at')->first();
        $history = $backup->runs()->orderByRaw('COALESCE(scheduled_for, started_at, finished_at) DESC')->latest('id')
            ->simplePaginate(25)->through(function (BackupRun $run) use ($now): array {
                $status = BackupSchedule::runStatus($run, $now);

                return [
                    'id' => $run->id,
                    'status' => $status,
                    'health' => AssetHealth::backup($status)->value,
                    'scheduled_for' => $run->scheduled_for?->toIso8601String(),
                    'started_at' => $run->started_at?->toIso8601String(),
                    'finished_at' => $run->finished_at?->toIso8601String(),
                    'duration_seconds' => $run->started_at !== null && $run->finished_at !== null
                        ? (int) $run->started_at->diffInSeconds($run->finished_at)
                        : null,
                    'size_bytes' => $run->size_bytes,
                    'missed_at' => $run->missed_at?->toIso8601String(),
                    'deadline_passed' => BackupSchedule::deadlinePassed($run, $now),
                ];
            });

        return Inertia::render('backup', [
            'backup' => $this->summary($backup, $now),
            'lastAttempt' => $lastAttemptAt?->toIso8601String(),
            'lastSuccess' => $lastSuccess?->finished_at?->toIso8601String(),
            'history' => $history,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $attributes = $this->validateBackup($request);
        DB::transaction(static function () use ($request, $attributes): void {
            $backup = new BackupDefinition($attributes);
            BackupSchedule::restart($backup, now()->toImmutable());
            $backup->save();
            AdminAccount::audit('backup.registered', $request->user(), backupId: $backup->id);
        });

        return redirect()->route('backups.index');
    }

    public function update(Request $request, BackupDefinition $backup): RedirectResponse
    {
        $attributes = $this->validateBackup($request);
        DB::transaction(static function () use ($request, $backup, $attributes): void {
            $current = BackupDefinition::query()->lockForUpdate()->findOrFail($backup->id);
            abort_if($current->archived_at !== null, 404);
            if ($current->fill($attributes)->isDirty()) {
                if ($current->isDirty(['daily_time', 'timezone'])) {
                    BackupSchedule::restart($current, now()->toImmutable());
                }
                $current->save();
                AdminAccount::audit('backup.updated', $request->user(), backupId: $current->id);
            }
        });

        return redirect()->route('backups.index');
    }

    public function archive(Request $request, BackupDefinition $backup): RedirectResponse
    {
        DB::transaction(static function () use ($request, $backup): void {
            $current = BackupDefinition::query()->lockForUpdate()->findOrFail($backup->id);
            if ($current->archived_at === null) {
                $current->archived_at = now();
                $current->token_hash = null;
                $current->save();
                IncidentLifecycle::closeForArchived('backup_definition_id', $current->id);
                AdminAccount::audit('backup.archived', $request->user(), backupId: $current->id);
            }
        });

        return redirect()->route('backups.index');
    }

    /** @return array<string, mixed> */
    private function summary(BackupDefinition $backup, CarbonImmutable $now): array
    {
        $status = AssetHealth::backupStatus($backup, $now);

        return [
            'id' => $backup->id,
            'name' => $backup->name,
            'environment' => $backup->environment,
            'daily_time' => $backup->daily_time,
            'timezone' => $backup->timezone,
            'next_run' => $backup->archived_at === null ? BackupSchedule::nextAfter($backup, $now)->toIso8601String() : null,
            'status' => $status,
            'health' => AssetHealth::backup($status)->value,
            'archived' => $backup->archived_at !== null,
        ];
    }

    /** @return array<string, mixed> */
    private function validateBackup(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'environment' => ['required', 'string', 'max:40'],
            'daily_time' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'timezone'],
        ]);
    }
}
