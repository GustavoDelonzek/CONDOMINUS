<?php

namespace App\Http\Services;

use App\Enums\OccurrenceCategory;
use App\Enums\OccurrenceStatus;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Support\ListingFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Occurrence report of a period (#32), for the "Relatório" screen and the
 * figures of the TCC. Aggregates only: no phone, name or free text.
 *
 * Definitions (to be stated as such in the text):
 * - opened: occurrences created in the period, by category and by their
 *   status now;
 * - first response: first_response_at - created_at, of the occurrences
 *   first answered in the period;
 * - resolution: resolved_at - created_at, of the occurrences resolved in
 *   the period (also when closed after). A reopened one loses resolved_at;
 *   one closed without being resolved does not count;
 * - rating (#29): questions sent, scores given, of which 4 or 5, and their
 *   mean, by when each happened.
 *
 * The times and the rating follow the same rules as the KPIs of
 * /dashboard/summary, so the same 30 days give the same numbers. Median
 * (percentile_cont) and mean side by side: one occurrence forgotten for
 * weeks pulls the mean, not the median.
 *
 * Cached for CACHE_SECONDS per condominium and period, as the summary.
 */
class OccurrenceReportService
{
    public const CACHE_SECONDS = 60;

    public const DEFAULT_DAYS = 30;

    /** Longest period, in days (a leap year). */
    public const MAX_DAYS = 366;

    public function report(Membership $membership, array $filters): array
    {
        $condominiumId = $membership->condominium_id;
        $timezone = ListingFilters::timezone($condominiumId);
        [$from, $to] = $this->period($timezone, data_get($filters, 'from'), data_get($filters, 'to'));

        return Cache::remember(
            self::cacheKey($condominiumId, $from->toDateString(), $to->toDateString()),
            self::CACHE_SECONDS,
            fn () => $this->build($condominiumId, $timezone, $from, $to),
        );
    }

    public static function cacheKey(string $condominiumId, string $from, string $to): string
    {
        return "reports:occurrences:{$condominiumId}:{$from}:{$to}";
    }

    /**
     * The first and the last day (both at 00:00 in $timezone).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(string $timezone, ?string $from, ?string $to): array
    {
        $last = $to
            ? CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)
            : CarbonImmutable::now($timezone)->startOfDay();
        $first = $from
            ? CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone)
            : $last->subDays(self::DEFAULT_DAYS - 1);

        // `to` defaults to today, so a future `from` alone would invert it.
        if ($first->gt($last)) {
            throw ValidationException::withMessages([
                'from' => 'A data inicial não pode ser depois da final.',
            ]);
        }

        if (self::days($first, $last) > self::MAX_DAYS) {
            throw ValidationException::withMessages([
                'from' => 'O período pode ter no máximo '.self::MAX_DAYS.' dias.',
            ]);
        }

        return [$first, $last];
    }

    private function build(string $condominiumId, string $timezone, CarbonImmutable $first, CarbonImmutable $last): array
    {
        $start = $first;
        // Exclusive: 00:00 of the day after the last one.
        $end = $last->addDay();
        $times = $this->times($condominiumId, $start, $end);

        return [
            'period' => [
                'from' => $first->toDateString(),
                'to' => $last->toDateString(),
                'days' => self::days($first, $last),
                'timezone' => $timezone,
                'starts_at' => $start->toJSON(),
                'ends_at' => $end->toJSON(),
            ],
            'opened' => $this->opened($condominiumId, $start, $end),
            'first_response' => $times['first_response'],
            'resolution' => $times['resolution'],
            'rating' => $times['rating'],
            'generated_at' => CarbonImmutable::now()->toJSON(),
        ];
    }

    /**
     * Occurrences created in the period: total, per category and per status
     * now, every category and status present (zero when there are none).
     *
     * @return array{total: int, by_category: array<string, int>, by_status: array<string, int>}
     */
    private function opened(string $condominiumId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $rows = Occurrence::query()
            ->where('condominium_id', $condominiumId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->toBase()
            ->selectRaw('category, status, count(*) as aggregate')
            ->groupBy('category', 'status')
            ->get();

        $count = fn (string $column, string $value) => (int) $rows->where($column, $value)->sum('aggregate');

        return [
            'total' => (int) $rows->sum('aggregate'),
            'by_category' => collect(OccurrenceCategory::cases())
                ->mapWithKeys(fn (OccurrenceCategory $category) => [$category->value => $count('category', $category->value)])
                ->all(),
            'by_status' => collect(OccurrenceStatus::cases())
                ->mapWithKeys(fn (OccurrenceStatus $status) => [$status->value => $count('status', $status->value)])
                ->all(),
        ];
    }

    /**
     * Times to the first reply and to the resolution, and the rating, in
     * one query.
     *
     * @return array<string, array<string, int|float|null>>
     */
    private function times(string $condominiumId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $firstResponse = 'extract(epoch from first_response_at - created_at)';
        $resolution = 'extract(epoch from resolved_at - created_at)';
        $responded = 'first_response_at >= ? and first_response_at < ?';
        $resolved = 'status in (?, ?) and resolved_at >= ? and resolved_at < ?';
        $rated = 'rated_at >= ? and rated_at < ?';

        $period = [$start, $end];
        $resolvedBindings = [OccurrenceStatus::RESOLVED->value, OccurrenceStatus::CLOSED->value, $start, $end];

        $row = Occurrence::query()
            ->where('condominium_id', $condominiumId)
            ->selectRaw(
                "count(*) filter (where {$responded}) as first_response_count,
                 percentile_cont(0.5) within group (order by {$firstResponse}) filter (where {$responded}) as first_response_median,
                 avg({$firstResponse}) filter (where {$responded}) as first_response_average,
                 count(*) filter (where {$resolved}) as resolution_count,
                 percentile_cont(0.5) within group (order by {$resolution}) filter (where {$resolved}) as resolution_median,
                 avg({$resolution}) filter (where {$resolved}) as resolution_average,
                 count(*) filter (where rating_requested_at >= ? and rating_requested_at < ?) as rating_requested,
                 count(*) filter (where {$rated}) as rating_count,
                 count(*) filter (where {$rated} and rating >= 4) as rating_satisfied,
                 avg(rating) filter (where {$rated}) as rating_average",
                [
                    ...$period, ...$period, ...$period,
                    ...$resolvedBindings, ...$resolvedBindings, ...$resolvedBindings,
                    ...$period, ...$period, ...$period, ...$period,
                ],
            )
            ->toBase()
            ->first();

        return [
            'first_response' => [
                'count' => (int) $row->first_response_count,
                'median_seconds' => self::seconds($row->first_response_median),
                'average_seconds' => self::seconds($row->first_response_average),
            ],
            'resolution' => [
                'count' => (int) $row->resolution_count,
                'median_seconds' => self::seconds($row->resolution_median),
                'average_seconds' => self::seconds($row->resolution_average),
            ],
            'rating' => [
                'requested' => (int) $row->rating_requested,
                'count' => (int) $row->rating_count,
                'satisfied' => (int) $row->rating_satisfied,
                'average' => $row->rating_average === null ? null : round((float) $row->rating_average, 2),
            ],
        ];
    }

    /** Days from $first to $last, both included; round() absorbs a DST hour. */
    private static function days(CarbonImmutable $first, CarbonImmutable $last): int
    {
        return (int) round($first->diffInDays($last)) + 1;
    }

    private static function seconds(mixed $value): ?int
    {
        return $value === null ? null : (int) round((float) $value);
    }
}
