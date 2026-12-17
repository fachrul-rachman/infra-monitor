<?php

namespace App\Monitoring;

use App\Models\Application;
use App\Models\ExternalObservation;

final class ExternalCheckStatus
{
    /** @return array{status: string, coverage: string, last_checked_at: ?string} */
    public function summarize(Application $application): array
    {
        $last = $application->latestExternalObservation;
        $current = $last !== null && $last->generation === $application->external_check_generation;

        $coverage = match (true) {
            $application->archived_at !== null => 'archived',
            ! $application->external_check_enabled => 'disabled',
            ! config()->boolean('monitoring.live_checks_enabled') => 'paused',
            ! $current => 'awaiting',
            $last->checked_at->lte(now()->subMinutes(config()->integer('monitoring.freshness_minutes'))) => 'stale',
            default => 'fresh',
        };

        $status = $coverage === 'fresh' ? $last->confirmed_status : 'unknown';
        if ($status === 'healthy' && $last?->outcome->candidateStatus() !== 'healthy') {
            $status = 'unknown';
        }

        return [
            'status' => $application->activeIncident->severity ?? $status,
            'coverage' => $coverage,
            'last_checked_at' => $current ? $last->checked_at->toIso8601String() : null,
        ];
    }

    /** @return array<string, int|string|bool|null> */
    public function evidence(ExternalObservation $observation, int $currentGeneration): array
    {
        return [
            'id' => $observation->id,
            'checked_at' => $observation->checked_at->toIso8601String(),
            'outcome' => $observation->outcome->value,
            'http_status' => $observation->http_status,
            'latency_ms' => $observation->latency_ms,
            'tls_expires_at' => $observation->tls_expires_at?->toIso8601String(),
            'previous_settings' => $observation->generation !== $currentGeneration,
        ];
    }
}
