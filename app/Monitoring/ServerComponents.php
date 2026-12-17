<?php

namespace App\Monitoring;

use App\Models\Server;
use App\Models\ServerComponent;
use App\Models\ServerComponentSample;
use Carbon\CarbonImmutable;

/** Stores the per-service readings that come with a server report. Only services the owner registered are kept. */
final class ServerComponents
{
    /** A gap longer than this between two samples gives no CPU figure, because the average would hide any spike. */
    private const int MAX_GAP_SECONDS = 600;

    /**
     * What a page shows for one tracked service. Load `latestSample` first. A reading older than the heartbeat
     * window is "stale" and a fresh sample without memory means the service was not running.
     *
     * @return array{id: int, unit: string, label: string|null, cpu: int|null, memory_bytes: int|null, observed_at: string|null, state: string}
     */
    public static function summary(ServerComponent $component, CarbonImmutable $now): array
    {
        $sample = $component->latestSample;
        $base = ['id' => $component->id, 'unit' => $component->unit, 'label' => $component->label];
        if ($sample === null) {
            return [...$base, 'cpu' => null, 'memory_bytes' => null, 'observed_at' => null, 'state' => 'waiting'];
        }

        $state = match (true) {
            $sample->observed_at->lte($now->subMinutes(ServerHeartbeat::FRESHNESS_MINUTES)) => 'stale',
            $sample->memory_bytes === null => 'stopped',
            default => 'running',
        };

        return [
            ...$base,
            'cpu' => $state === 'running' ? $sample->cpu : null,
            'memory_bytes' => $state === 'running' ? $sample->memory_bytes : null,
            'observed_at' => $sample->observed_at->toIso8601String(),
            'state' => $state,
        ];
    }

    /**
     * Call inside the transaction that accepted a new report. A null reading means the service was not running.
     *
     * @param  list<array{name: string, cpu_usec: int|null, memory_bytes: int|null}>  $services
     */
    public static function record(Server $server, CarbonImmutable $at, array $services): void
    {
        if ($services === []) {
            return;
        }

        $components = $server->components()->whereIn('unit', array_column($services, 'name'))->get()->keyBy('unit');
        foreach ($services as $service) {
            $component = $components->get($service['name']);
            if ($component === null) {
                continue;
            }

            $previous = $component->samples()->where('observed_at', '<', $at)->orderByDesc('observed_at')->first();
            $seconds = $previous === null ? 0 : $previous->observed_at->diffInSeconds($at);
            $cpu = null;
            if ($previous?->cpu_usec !== null && $service['cpu_usec'] !== null && $service['cpu_usec'] >= $previous->cpu_usec
                && $seconds > 0 && $seconds <= self::MAX_GAP_SECONDS) {
                $cpu = (int) round(($service['cpu_usec'] - $previous->cpu_usec) / ($seconds * 1_000_000) * 10_000);
            }

            ServerComponentSample::query()->firstOrCreate(
                ['server_component_id' => $component->id, 'observed_at' => $at],
                ['cpu_usec' => $service['cpu_usec'], 'memory_bytes' => $service['memory_bytes'], 'cpu' => $cpu],
            );
        }
    }
}
