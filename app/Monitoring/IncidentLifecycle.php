<?php

namespace App\Monitoring;

use App\Models\DiscordDelivery;
use App\Models\Incident;
use Carbon\CarbonImmutable;

/** Opening and resolving an incident, with its Discord notice, for every kind of asset. */
final class IncidentLifecycle
{
    /** The active incident for a fingerprint, locked for the current transaction. */
    public static function active(string $fingerprint): ?Incident
    {
        return Incident::query()->where('fingerprint', $fingerprint)->where('active_slot', 1)->lockForUpdate()->first();
    }

    /**
     * @param  array{application_id?: int, server_id?: int}  $subject
     * @param  array<string, mixed>  $evidence
     */
    public static function open(string $kind, string $fingerprint, array $subject, string $severity, array $evidence, CarbonImmutable $at): Incident
    {
        $incident = Incident::query()->create([
            ...$subject,
            'kind' => $kind, 'fingerprint' => $fingerprint, 'active_slot' => 1, 'severity' => $severity,
            'opened_at' => $at, 'last_observed_at' => $at,
            'opening_evidence' => $evidence + ['severity' => $severity], 'latest_evidence' => $evidence,
        ]);
        DiscordDelivery::enqueue('opened', $incident->id);

        return $incident;
    }

    /**
     * Closes every active incident of an asset that was archived, without a recovery notice, because
     * nothing is being watched any more. $column is application_id, server_id or backup_definition_id.
     */
    public static function closeForArchived(string $column, int $id): void
    {
        Incident::query()->where($column, $id)->where('active_slot', 1)
            ->update(['active_slot' => null, 'resolved_at' => now()]);
    }

    /** @param array<string, mixed> $evidence */
    public static function resolve(Incident $incident, array $evidence, CarbonImmutable $at): void
    {
        $incident->fill(['latest_evidence' => $evidence, 'last_observed_at' => $at, 'active_slot' => null, 'resolved_at' => $at])->save();
        DiscordDelivery::enqueue('resolved', $incident->id);
    }
}
