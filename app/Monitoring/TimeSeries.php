<?php

namespace App\Monitoring;

use Carbon\CarbonImmutable;

/** Thins a few days of readings into evenly spaced points for a chart. */
final class TimeSeries
{
    /** Three days of 15-minute points is 288 points per line. */
    public const int BUCKET_SECONDS = 900;

    /**
     * The chart payload: the window it covers (from the first reading, at most as far back as $since) and its points.
     *
     * @param  list<array<string, int|null>>  $points
     * @return array{since: int, until: int, bucket: int, points: list<array<string, int|null>>}
     */
    public static function chart(CarbonImmutable $since, array $points, int $seconds = self::BUCKET_SECONDS): array
    {
        $until = now()->getTimestamp();
        // The window starts at the first reading when that is later, so a young history fills the chart.
        $start = min(max($since->getTimestamp(), $points[0]['t'] ?? 0), $until - $seconds);

        return ['since' => $start, 'until' => $until, 'bucket' => $seconds, 'points' => $points];
    }

    /**
     * The highest value of each column in each time bucket, oldest first. The maximum, not the average,
     * so a short spike stays visible. A bucket with no reading for a column gives null. Empty buckets are
     * left out, so a gap in reporting shows as a gap.
     *
     * @param  iterable<object>  $rows  Rows with a time column and the numeric columns.
     * @param  list<string>  $columns
     * @return list<array<string, int|null>>
     */
    public static function maxPerBucket(iterable $rows, string $timeColumn, array $columns, int $seconds = self::BUCKET_SECONDS): array
    {
        $buckets = [];
        foreach ($rows as $row) {
            $start = intdiv(CarbonImmutable::parse($row->{$timeColumn})->getTimestamp(), $seconds) * $seconds;
            foreach ($columns as $column) {
                $value = $row->{$column};
                $buckets[$start][$column] ??= null;
                if ($value !== null && ($buckets[$start][$column] === null || (int) $value > $buckets[$start][$column])) {
                    $buckets[$start][$column] = (int) $value;
                }
            }
        }
        ksort($buckets);

        $points = [];
        foreach ($buckets as $start => $values) {
            $points[] = ['t' => $start, ...$values];
        }

        return $points;
    }
}
