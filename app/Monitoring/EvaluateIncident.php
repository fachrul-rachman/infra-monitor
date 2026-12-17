<?php

namespace App\Monitoring;

use App\Models\DiscordDelivery;
use App\Models\ExternalObservation;
use App\Models\Incident;

final class EvaluateIncident
{
    // Called within the observation transaction after locking the application.
    public function record(ExternalObservation $observation, ?ExternalObservation $previous): void
    {
        $candidate = $observation->outcome->candidateStatus();
        if ($candidate === 'unknown') {
            return;
        }

        $incident = Incident::query()->where('application_id', $observation->application_id)
            ->where('active_slot', 1)->lockForUpdate()->first();
        $confirmed = $observation->streak >= config()->integer('monitoring.confirmation_count');
        $critical = $confirmed && $candidate === 'warning'
            && $observation->outcome !== CheckOutcome::Slow
            && $previous !== null && $previous->outcome !== CheckOutcome::Slow;
        $evidence = [
            'source' => 'external_http',
            'outcome' => $observation->outcome->value,
            'http_status' => $observation->http_status,
            'latency_ms' => $observation->latency_ms,
        ];

        if ($incident === null) {
            if ($confirmed && $candidate === 'warning') {
                IncidentLifecycle::open(
                    'external_http',
                    Incident::fingerprint('external_http', 'application', $observation->application_id),
                    ['application_id' => $observation->application_id],
                    $critical ? 'critical' : 'warning',
                    $evidence,
                    $observation->checked_at,
                );
            }

            return;
        }

        $incident->fill(['latest_evidence' => $evidence, 'last_observed_at' => $observation->checked_at]);
        if ($critical && $incident->severity === 'warning') {
            $incident->fill(['severity' => 'critical', 'escalated_at' => $observation->checked_at]);
        }
        if ($confirmed && $candidate === 'healthy') {
            $incident->fill(['active_slot' => null, 'resolved_at' => $observation->checked_at]);
            DiscordDelivery::enqueue('resolved', $incident->id);
        }
        $incident->save();
    }
}
