<?php

namespace App\Http\Controllers;

use App\Models\BackupDefinition;
use App\Models\BackupRun;
use App\Monitoring\BackupIncidents;
use App\Monitoring\BackupSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class BackupEventController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 4096, 413);
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 401);
        $hash = hash('sha256', $token);

        return DB::transaction(function () use ($request, $hash): JsonResponse {
            $backup = BackupDefinition::query()->where('token_hash', $hash)->whereNull('archived_at')->lockForUpdate()->first();
            abort_if($backup === null, 401);

            $report = Validator::make(['report' => $request->json()->all()], [
                'report' => ['required', 'array:schema_version,event_id,run_id,event_type,observed_at,scheduled_for,size_bytes'],
                'report.schema_version' => ['required', 'integer:strict', 'in:1'],
                'report.event_id' => ['required', 'uuid:4'],
                'report.run_id' => ['required', 'uuid:4'],
                'report.event_type' => ['required', 'string', 'in:started,succeeded,failed'],
                'report.observed_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
                'report.scheduled_for' => ['present', 'nullable', 'date_format:Y-m-d\TH:i:s\Z'],
                'report.size_bytes' => ['sometimes', 'integer:strict', 'min:0', 'max:1000000000000000', 'prohibited_unless:report.event_type,succeeded'],
            ])->validate()['report'];

            $observedAt = CarbonImmutable::parse($report['observed_at']);
            $scheduledFor = $report['scheduled_for'] !== null ? CarbonImmutable::parse($report['scheduled_for']) : null;
            $now = now()->toImmutable();
            $eventId = strtolower($report['event_id']);
            $runId = strtolower($report['run_id']);
            $kind = $report['event_type'];
            $existing = $backup->events()->with('run')->where('event_id', $eventId)->first();
            if ($existing !== null) {
                abort_unless(
                    $existing->event_type === $kind && $existing->observed_at->eq($observedAt)
                    && $existing->run?->run_id === $runId && $this->sameSlot($existing->run->scheduled_for, $scheduledFor),
                    409,
                );

                return response()->json(['accepted' => true]);
            }

            abort_if($observedAt->lt($now->subDays(BackupSchedule::RETENTION_DAYS)) || $observedAt->gt($now->addSeconds(30)), 422);
            $run = $this->resolveRun($backup, $runId, $scheduledFor, $observedAt);
            abort_if($run->exists && $backup->events()->where('backup_run_id', $run->id)->where('event_type', $kind)->exists(), 409);
            $run->first_received_at ??= $now;
            if ($scheduledFor !== null && $run->first_received_at->gte($scheduledFor->addMinutes(BackupSchedule::START_GRACE_MINUTES))) {
                $run->missed_at ??= $scheduledFor->addMinutes(BackupSchedule::START_GRACE_MINUTES);
            }

            $this->applyEvent($run, $kind, $observedAt, $now, $report['size_bytes'] ?? null);
            $run->save();
            $backup->events()->create([
                'backup_run_id' => $run->id,
                'event_id' => $eventId,
                'event_type' => $kind,
                'observed_at' => $observedAt,
                'received_at' => $now,
            ]);
            BackupIncidents::evaluate($backup, $now);
            if ($kind === 'succeeded') {
                BackupIncidents::recordSize($backup, $run, $now);
            }

            return response()->json(['accepted' => true], 201);
        }, 3);
    }

    private function resolveRun(BackupDefinition $backup, string $runId, ?CarbonImmutable $slot, CarbonImmutable $observedAt): BackupRun
    {
        abort_if($slot !== null && ($slot->gt($observedAt) || $slot->lt($observedAt->subDays(BackupSchedule::RETENTION_DAYS))), 422);
        $run = $backup->runs()->where('run_id', $runId)->first();
        if ($run !== null) {
            abort_unless($this->sameSlot($run->scheduled_for, $slot), 409);

            return $run;
        }

        if ($slot !== null) {
            $scheduled = $backup->runs()->where('scheduled_for', $slot)->first();
            if ($scheduled !== null) {
                abort_if($scheduled->run_id !== null, 409);
                $scheduled->run_id = $runId;

                return $scheduled;
            }

            abort_if($slot->lt($backup->schedule_since) || ! BackupSchedule::onLocalDate($backup, $slot)->eq($slot), 422);
        }

        return $backup->runs()->make(['run_id' => $runId, 'scheduled_for' => $slot]);
    }

    private function sameSlot(?CarbonImmutable $known, ?CarbonImmutable $reported): bool
    {
        return $known === null ? $reported === null : $reported !== null && $known->eq($reported);
    }

    private function applyEvent(BackupRun $run, string $kind, CarbonImmutable $observedAt, CarbonImmutable $receivedAt, ?int $size): void
    {
        if ($kind === 'started') {
            abort_if(
                ($run->started_at !== null && ! $run->started_at->eq($observedAt))
                || ($run->finished_at !== null && $observedAt->gt($run->finished_at)),
                409,
            );
            $run->started_at = $observedAt;

            return;
        }

        abort_if(
            ($run->outcome !== null && ($run->outcome !== $kind || ! $run->finished_at?->eq($observedAt)))
            || ($run->started_at !== null && $observedAt->lt($run->started_at)),
            409,
        );
        $run->outcome = $kind;
        $run->size_bytes = $size;
        $run->finished_at = $observedAt;
        $run->finished_received_at ??= $receivedAt;
    }
}
