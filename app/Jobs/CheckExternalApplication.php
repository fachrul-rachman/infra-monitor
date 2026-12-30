<?php

namespace App\Jobs;

use App\Models\Application;
use App\Models\ExternalObservation;
use App\Monitoring\EvaluateIncident;
use App\Monitoring\ExternalProbe;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class CheckExternalApplication implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // The database visibility timeout is 90 seconds.
    public int $timeout = 20;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(
        public int $applicationId,
        public int $generation,
        public int $slot,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->applicationId;
    }

    public function handle(ExternalProbe $probe): void
    {
        $scheduledAt = CarbonImmutable::createFromTimestampUTC($this->slot);
        if (! config()->boolean('monitoring.live_checks_enabled')
            || $scheduledAt->isFuture()
            || $scheduledAt->lte(now()->subMinutes(config()->integer('monitoring.interval_minutes')))) {
            return;
        }

        $application = Application::query()->find($this->applicationId);
        if ($application === null || ! $this->canCheck($application)) {
            return;
        }

        $latest = $this->latest();
        if ($latest !== null && $latest->scheduled_at->gte($scheduledAt)) {
            return;
        }

        $result = $probe->run($application->url, $application->expected_http_status, $application->external_bearer_token);
        $checkedAt = now();

        DB::transaction(function () use ($result, $checkedAt, $scheduledAt): void {
            $current = Application::query()->lockForUpdate()->find($this->applicationId);
            if (! $this->canCheck($current)) {
                return;
            }

            $previous = $this->latest();
            if ($previous !== null && $previous->scheduled_at->gte($scheduledAt)) {
                return;
            }
            if ($previous !== null && $previous->checked_at->lte($checkedAt->subMinutes(config()->integer('monitoring.freshness_minutes')))) {
                $previous = null;
            }

            $candidate = $result->outcome->candidateStatus();
            $needed = config()->integer('monitoring.confirmation_count');
            $streak = match (true) {
                $candidate === 'unknown' => 0,
                $previous?->outcome->candidateStatus() === $candidate => min($needed, $previous->streak + 1),
                default => 1,
            };

            $observation = ExternalObservation::query()->create([
                'application_id' => $this->applicationId,
                'generation' => $this->generation,
                'scheduled_at' => $scheduledAt,
                'checked_at' => $checkedAt,
                'outcome' => $result->outcome,
                'http_status' => $result->httpStatus,
                'latency_ms' => $result->latencyMs,
                'tls_expires_at' => $result->tlsExpiresAt,
                'streak' => $streak,
                'confirmed_status' => $candidate === 'unknown' || $streak >= $needed
                    ? $candidate : ($previous->confirmed_status ?? 'unknown'),
            ]);
            app(EvaluateIncident::class)->record($observation, $previous);
        });
    }

    private function canCheck(?Application $application): bool
    {
        return $application !== null && $application->archived_at === null
            && $application->external_check_enabled && $application->external_check_generation === $this->generation;
    }

    private function latest(): ?ExternalObservation
    {
        return ExternalObservation::query()
            ->where('application_id', $this->applicationId)
            ->where('generation', $this->generation)
            ->latest('scheduled_at')
            ->first();
    }
}
