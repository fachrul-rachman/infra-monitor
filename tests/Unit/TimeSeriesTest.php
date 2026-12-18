<?php

use App\Monitoring\TimeSeries;
use Carbon\CarbonImmutable;

function seriesRow(string $at, ?int $cpu, ?int $memory = 100): object
{
    return (object) ['at' => $at, 'cpu' => $cpu, 'memory' => $memory];
}

it('keeps the highest reading of each 15-minute bucket, oldest first, and leaves gaps empty', function (): void {
    $points = TimeSeries::maxPerBucket([
        seriesRow('2026-12-18 08:20:00', 4000),
        seriesRow('2026-12-18 08:01:00', 1000),
        seriesRow('2026-12-18 08:14:59', 9000),
        seriesRow('2026-12-18 08:16:00', null, 300),
        seriesRow('2026-12-18 09:45:00', 2000, null),
    ], 'at', ['cpu', 'memory']);

    $bucket = static fn (string $at): int => CarbonImmutable::parse($at)->getTimestamp();
    expect($points)->toBe([
        ['t' => $bucket('2026-12-18 08:00:00'), 'cpu' => 9000, 'memory' => 100],
        ['t' => $bucket('2026-12-18 08:15:00'), 'cpu' => 4000, 'memory' => 300],
        ['t' => $bucket('2026-12-18 09:45:00'), 'cpu' => 2000, 'memory' => null],
    ]);
});
