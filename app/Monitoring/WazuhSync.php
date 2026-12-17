<?php

namespace App\Monitoring;

use App\Models\SecurityFinding;
use App\Models\Server;
use App\Models\WazuhCheckpoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class WazuhSync
{
    public const int FRESHNESS_MINUTES = 15;

    private const int PAGE_SIZE = 50;

    public function __construct(private readonly WazuhIndexer $indexer) {}

    public function run(): bool
    {
        $source = $this->indexer->sourceKey();
        if (! config()->boolean('wazuh.enabled') || $source === null) {
            return false;
        }

        return Cache::lock('wazuh-sync-'.$source, 60)->get(fn (): bool => $this->syncPages($source)) ?? false;
    }

    private function syncPages(string $source): bool
    {
        $agents = Server::query()->where('wazuh_source_key', $source)->whereNull('archived_at')
            ->whereNotNull('wazuh_agent_id')->pluck('wazuh_agent_id')->all();
        if ($agents === []) {
            return true;
        }

        $state = WazuhCheckpoint::query()->firstOrCreate(['source_key' => $source]);
        $end = $state->window_end ?? now()->toImmutable()->subSeconds(30)->startOfSecond();
        $from = ($state->completed_through ?? $end)->subMinutes(self::FRESHNESS_MINUTES);
        $state->update(['window_end' => $end]);

        for ($page = 0; $page < 5; $page++) {
            $response = $this->indexer->search([
                'size' => self::PAGE_SIZE,
                'track_total_hits' => false,
                '_source' => ['@timestamp', 'wazuh.agent.id', 'wazuh.event.id', 'wazuh.rule.id', 'wazuh.rule.level'],
                'query' => ['bool' => ['filter' => [
                    ['terms' => ['wazuh.agent.id' => $agents]],
                    ['exists' => ['field' => 'wazuh.event.id']],
                    ['exists' => ['field' => 'wazuh.rule.id']],
                    ['range' => ['@timestamp' => ['gte' => $from->toIso8601String(), 'lte' => $end->toIso8601String()]]],
                ]]],
                'sort' => [['@timestamp' => 'asc'], ['wazuh.event.id' => 'asc'], ['wazuh.rule.id' => 'asc']],
                ...($state->cursor === null ? [] : ['search_after' => $state->cursor]),
            ]);

            $hits = $response['hits']['hits'] ?? null;
            if (($response['timed_out'] ?? true) !== false || ($response['_shards']['failed'] ?? null) !== 0
                || ($response['_shards']['total'] ?? 0) < 1
                || ! is_array($hits) || ! array_is_list($hits) || count($hits) > self::PAGE_SIZE) {
                $state->update(['last_failure_at' => now()]);

                return false;
            }

            $findings = [];
            $cursor = $state->cursor;
            foreach ($hits as $hit) {
                $finding = $this->parseHit($hit);
                if ($finding === null || $finding['cursor'] === $cursor
                    || $finding['observed_at']->lt($from) || $finding['observed_at']->gt($end)) {
                    $state->update(['last_failure_at' => now()]);

                    return false;
                }
                $cursor = $finding['cursor'];
                $findings[] = $finding;
            }

            $complete = count($hits) < self::PAGE_SIZE;
            DB::transaction(static function () use ($state, $findings, $source, $cursor, $complete, $end): void {
                foreach ($findings as $finding) {
                    $server = Server::query()->where('wazuh_source_key', $source)
                        ->where('wazuh_agent_id', $finding['agent_id'])->whereNull('archived_at')
                        ->where('wazuh_mapped_at', '<=', $finding['observed_at'])->lockForUpdate()->first(['id']);
                    if ($server !== null) {
                        $created = SecurityFinding::query()->firstOrCreate([
                            'source_key' => $source,
                            'event_id' => $finding['event_id'],
                            'rule_id' => $finding['rule_id'],
                        ], [
                            'server_id' => $server->id,
                            'agent_id' => $finding['agent_id'],
                            'severity' => $finding['severity'],
                            'observed_at' => $finding['observed_at'],
                            'received_at' => now(),
                        ]);
                        if ($created->wasRecentlyCreated && $created->severity === 'critical') {
                            // A critical finding opens at once and only a person closes it (docs 06 and 08).
                            IncidentLifecycle::open(
                                'security_finding', 'security_finding:'.$created->id, ['server_id' => $created->server_id], 'critical',
                                ['source' => 'security_finding', 'rule_id' => $created->rule_id, 'finding_id' => $created->id],
                                $created->received_at,
                            );
                        }
                    }
                }
                $state->update($complete ? [
                    'window_end' => null,
                    'cursor' => null,
                    'completed_through' => $end,
                    'last_success_at' => now(),
                    'last_failure_at' => null,
                ] : ['cursor' => $cursor]);
            }, 3);

            if ($complete) {
                return true;
            }
        }

        return true;
    }

    /** @return array{agent_id: string, event_id: string, rule_id: string, severity: string, observed_at: CarbonImmutable, cursor: list<int|string>}|null */
    private function parseHit(mixed $hit): ?array
    {
        if (! is_array($hit)) {
            return null;
        }
        $data = $hit['_source'] ?? null;
        $cursor = $hit['sort'] ?? null;
        $agent = data_get($data, 'wazuh.agent.id');
        $event = data_get($data, 'wazuh.event.id');
        $rule = data_get($data, 'wazuh.rule.id');
        $severity = data_get($data, 'wazuh.rule.level');
        $timestamp = data_get($data, '@timestamp');
        if (! is_string($agent) || preg_match('/\A[0-9]{1,24}\z/', $agent) !== 1
            || ! is_string($event) || preg_match('/\A[a-zA-Z0-9_.:-]{1,128}\z/', $event) !== 1
            || ! is_string($rule) || preg_match('/\A[a-zA-Z0-9_.:-]{1,128}\z/', $rule) !== 1
            || ! is_string($severity) || ! in_array($severity, ['informational', 'low', 'medium', 'high', 'critical'], true)
            || ! is_string($timestamp) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,9})?(?:Z|\+00:?00)\z/', $timestamp) !== 1
            || ! is_array($cursor) || ! array_is_list($cursor) || count($cursor) !== 3
            || (! is_int($cursor[0]) && (! is_string($cursor[0]) || strlen($cursor[0]) > 40))
            || $cursor[1] !== $event || $cursor[2] !== $rule) {
            return null;
        }

        $parsed = date_parse($timestamp);
        if ($parsed['error_count'] !== 0 || $parsed['warning_count'] !== 0) {
            return null;
        }

        return [
            'agent_id' => $agent,
            'event_id' => $event,
            'rule_id' => $rule,
            'severity' => $severity,
            'observed_at' => CarbonImmutable::parse($timestamp),
            'cursor' => $cursor,
        ];
    }
}
