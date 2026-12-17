<?php

namespace App\Monitoring;

use App\Models\SecurityFinding;
use App\Models\Server;
use App\Models\WazuhCheckpoint;

final class SecurityCoverage
{
    public function __construct(private readonly WazuhIndexer $indexer) {}

    /** @return array{status: string, mappedServers: int, lastSuccess: ?string, openCritical: int} */
    public function summary(): array
    {
        $source = $this->indexer->sourceKey();
        $mapped = Server::query()->whereNull('archived_at')->where('wazuh_source_key', $source)
            ->whereNotNull('wazuh_agent_id');
        $count = $mapped->count();
        $latest = $mapped->latest('wazuh_mapped_at')->first(['wazuh_mapped_at'])?->wazuh_mapped_at;
        $enabled = config()->boolean('wazuh.enabled');
        $active = $enabled && $source !== null && $count > 0;
        $state = $active ? WazuhCheckpoint::query()->where('source_key', $source)->first() : null;
        $success = $state?->last_success_at;
        $through = $state?->completed_through;
        $cutoff = now()->subMinutes(WazuhSync::FRESHNESS_MINUTES);

        return [
            'status' => match (true) {
                ! $enabled => 'Not monitored',
                $source === null => 'Unknown',
                $count === 0 => 'Not monitored',
                $state?->last_failure_at !== null, $success === null, $through === null => 'Unknown',
                $success->lte($cutoff), $through->lte($cutoff), $latest !== null && $latest->gt($through) => 'Unknown',
                default => 'Recent indexer sync',
            },
            'mappedServers' => $count,
            'lastSuccess' => $success?->toIso8601String(),
            'openCritical' => SecurityFinding::query()->whereNull('closed_at')->where('severity', 'critical')->count(),
        ];
    }
}
