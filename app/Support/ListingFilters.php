<?php

namespace App\Support;

use App\Models\Condominium;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pieces shared by the panel listings with server-side filters (#53).
 */
final class ListingFilters
{
    /**
     * Keep $column inside the days date_from..date_to (Y-m-d, both
     * inclusive), read in the condominium's time zone: "19/12" in São Paulo
     * starts at 03:00 UTC.
     */
    public static function period(Builder $query, string $column, string $condominiumId, ?string $from, ?string $to): void
    {
        if (! $from && ! $to) {
            return;
        }

        $timezone = self::timezone($condominiumId);

        if ($from) {
            $query->where($column, '>=', CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone));
        }

        if ($to) {
            $query->where($column, '<', CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)->addDay());
        }
    }

    /**
     * Keep the rows whose $start..$end period touches the days from..to
     * (Y-m-d, both inclusive, condominium time zone): a block from 09/05 to
     * 12/05 is kept for 10/05 (FRONT#16). The end is exclusive, so a period
     * that ends at 00:00 does not reach that day.
     */
    public static function overlapping(Builder $query, string $start, string $end, string $condominiumId, ?string $from, ?string $to): void
    {
        if (! $from && ! $to) {
            return;
        }

        $timezone = self::timezone($condominiumId);

        if ($from) {
            $query->where($end, '>', CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone));
        }

        if ($to) {
            $query->where($start, '<', CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)->addDay());
        }
    }

    /** The condominium's time zone, São Paulo when unset. */
    public static function timezone(string $condominiumId): string
    {
        return Condominium::whereKey($condominiumId)->value('timezone') ?? 'America/Sao_Paulo';
    }

    /**
     * "%text%" for ILIKE, with the wildcards typed by the user escaped.
     */
    public static function contains(string $text): string
    {
        return '%'.addcslashes($text, '\\%_').'%';
    }

    /**
     * The protocol number the search asks for, if it is one of $kind:
     * "OC-42", "oc42", "#42" and "42" give 42 for OC; "RS-42" gives null.
     */
    public static function protocolNumber(string $search, string $kind): ?int
    {
        $parsed = ProtocolNumber::parse($search);

        if (! $parsed || ($parsed[0] !== null && $parsed[0] !== $kind)) {
            return null;
        }

        return $parsed[1];
    }

    /**
     * Rows per status for the tabs, with every status present (zero when
     * there are none). $query carries the scope and the other filters.
     *
     * @param  list<string>  $statuses
     * @return array<string, int>
     */
    public static function countsByStatus(Builder $query, array $statuses): array
    {
        $counts = $query->toBase()
            ->reorder()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return collect($statuses)
            ->mapWithKeys(fn (string $status) => [$status => (int) ($counts[$status] ?? 0)])
            ->all();
    }
}
