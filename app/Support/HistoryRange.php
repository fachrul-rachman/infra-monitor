<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Request;

/** The optional date filter of a history table: ?from=YYYY-MM-DD&to=YYYY-MM-DD, as days in the operating time zone. */
final class HistoryRange
{
    public const string ZONE = 'Asia/Jakarta';

    /**
     * Limits a query to the chosen days and returns the dates to show back in the filter. A missing or
     * malformed date is ignored.
     *
     * @return array{from: string|null, to: string|null}
     */
    public static function apply(Builder $query, string $column, Request $request): array
    {
        $from = self::day($request->query('from'));
        $to = self::day($request->query('to'));
        if ($from !== null) {
            $query->where($column, '>=', $from->startOfDay()->utc());
        }
        if ($to !== null) {
            $query->where($column, '<', $to->addDay()->startOfDay()->utc());
        }

        return ['from' => $from?->toDateString(), 'to' => $to?->toDateString()];
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return null;
        }
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, self::ZONE);

        return $day?->toDateString() === $value ? $day : null;
    }
}
