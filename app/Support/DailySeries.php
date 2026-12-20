<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Day-by-day numbers of a period, for the sparklines of the panel's KPIs
 * (FRONTEND#51). Days are the condominium's calendar days; a day without
 * records is present with a count of 0 and no median.
 */
class DailySeries
{
    /**
     * The days from $first (00:00 in the condominium's time zone), $count
     * of them, as Y-m-d.
     *
     * @return list<string>
     */
    public static function days(CarbonImmutable $first, int $count): array
    {
        $days = [];
        for ($i = 0; $i < $count; $i++) {
            $days[] = $first->addDays($i)->toDateString();
        }

        return $days;
    }

    /**
     * Per day of $column in [$start, $end): how many rows, and the median of
     * $seconds (an SQL expression in seconds) when given.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query  already scoped to the condominium and to any extra condition
     * @return array<string, array{count: int, median_seconds: ?int}> keyed by Y-m-d
     */
    public static function perDay(
        Builder $query,
        string $column,
        string $timezone,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?string $seconds = null,
    ): array {
        $median = $seconds === null
            ? 'null'
            : "percentile_cont(0.5) within group (order by {$seconds})";

        return $query
            ->where($column, '>=', $start)
            ->where($column, '<', $end)
            ->toBase()
            ->selectRaw("to_char({$column} at time zone ?, 'YYYY-MM-DD') as day, count(*) as aggregate, {$median} as median", [$timezone])
            ->groupBy('day')
            ->get()
            ->mapWithKeys(fn (object $row) => [$row->day => [
                'count' => (int) $row->aggregate,
                'median_seconds' => $row->median === null ? null : (int) round((float) $row->median),
            ]])
            ->all();
    }
}
