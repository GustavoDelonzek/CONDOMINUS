<?php

namespace App\Http\Services;

use App\Enums\MembershipRelationship;
use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Support\ListingFilters;
use App\Support\Phone;
use App\Support\ProtocolNumber;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Global search of the panel (⌘K, FRONTEND#62): residents, units,
 * occurrences and reservations of the session's condominium, a few of each.
 *
 * - Residents by name (any order of the words, without accents) or by the
 *   digits of the phone; the phone goes back masked.
 * - Units by number and block, in any form the syndic types: "B 402",
 *   "Bloco B - 402", "b402", "402". "Bloco", "apto" and the like are noise.
 * - Occurrences by protocol ("OC-12", "12") or words of the title and the
 *   description.
 * - Reservations by protocol ("RS-4", "4") or words of the area, the notes
 *   and the resident's name.
 *
 * Every group brings at most `limit` rows and says whether there is more,
 * so the panel offers the page with the full search.
 */
class SearchService
{
    public const SCOPES = ['residents', 'units', 'occurrences', 'reservations'];

    /** Rows per group when every group is searched. */
    public const LIMIT = 5;

    /** Rows when only one group is searched. */
    public const SCOPED_LIMIT = 10;

    /** Accented letters and their plain form, for `translate()` in SQL. */
    private const ACCENTED = 'ÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑáàâãäéèêëíìîïóòôõöúùûüçñ';

    private const PLAIN = 'AAAAAEEEEIIIIOOOOOUUUUCNaaaaaeeeeiiiiooooouuuucn';

    /** The name shown for a membership: the condominium's, else the person's. */
    private const NAME_SQL = 'COALESCE(memberships.display_name, (SELECT users.full_name FROM users WHERE users.id = memberships.user_id))';

    /** Words that only say what kind of place it is ("Bloco B, apto 402"). */
    private const UNIT_NOISE = ['bloco', 'bl', 'blc', 'torre', 'apto', 'apt', 'ap', 'apartamento', 'unidade', 'un', 'casa', 'sala', 'n', 'no'];

    /**
     * @return array{query: string, residents: array, units: array, occurrences: array, reservations: array}
     */
    public function search(Membership $membership, string $query, ?string $scope): array
    {
        $condominiumId = $membership->condominium_id;
        $query = Str::squish($query);
        $scopes = $scope && in_array($scope, self::SCOPES, true) ? [$scope] : self::SCOPES;
        $limit = count($scopes) === 1 ? self::SCOPED_LIMIT : self::LIMIT;

        $result = ['query' => $query];

        foreach (self::SCOPES as $group) {
            $result[$group] = in_array($group, $scopes, true) && $query !== ''
                ? $this->{$group}($condominiumId, $query, $limit)
                : ['items' => [], 'has_more' => false];
        }

        return $result;
    }

    /**
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    private function residents(string $condominiumId, string $query, int $limit): array
    {
        $words = self::words($query);
        $digits = preg_replace('/\D/', '', $query) ?? '';
        // "(11) 9876-0101", "0101": the phone; a protocol-like "12" is not.
        $isPhone = strlen($digits) >= 4 && preg_match('/^[\d\s().+\-]+$/', $query) === 1;

        if ($words === [] && ! $isPhone) {
            return ['items' => [], 'has_more' => false];
        }

        $rows = Membership::query()
            ->where('memberships.condominium_id', $condominiumId)
            ->whereIn('memberships.role', ResidentService::ROLES)
            ->where(function (Builder $q) use ($words, $isPhone, $digits) {
                if ($words !== []) {
                    $q->where(function (Builder $q) use ($words) {
                        foreach ($words as $word) {
                            $q->whereRaw(self::plain(self::NAME_SQL).' ilike ?', [ListingFilters::contains($word)]);
                        }
                    });
                }

                if ($isPhone) {
                    $q->orWhereHas('user', fn (Builder $user) => $user->where('phone_number', 'like', ListingFilters::contains($digits)));
                }
            })
            ->with(['user:id,full_name,phone_number', 'unit:id,number,floor,block_id', 'unit.block:id,name'])
            ->orderByDesc('memberships.is_active')
            ->orderByRaw(self::NAME_SQL)
            ->orderBy('memberships.id')
            ->limit($limit + 1)
            ->get();

        return self::group($rows, $limit, function (Membership $resident) {
            $relationship = $resident->relationship ? MembershipRelationship::tryFrom($resident->relationship) : null;
            /** @var Unit|null $unit */
            $unit = $resident->unit;

            return [
                'id' => $resident->id,
                'user_id' => $resident->user_id,
                'name' => $resident->displayName(),
                'role' => $resident->role,
                'relationship' => $resident->relationship,
                'relationship_label' => $relationship?->label(),
                'status' => $resident->is_active ? 'active' : 'inactive',
                // Masked, as in the list of residents (#15).
                'phone_masked' => Phone::mask($resident->user?->getAttribute('phone_number')),
                'unit' => self::unit($unit),
                'location' => self::unitLabel($unit),
            ];
        });
    }

    /**
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    private function units(string $condominiumId, string $query, int $limit): array
    {
        $tokens = self::unitTokens($query);

        if ($tokens === []) {
            return ['items' => [], 'has_more' => false];
        }

        // The block's name without "Bloco"/"Torre": "B" for "Bloco B", so "B" does not find "Bloco A".
        $blockName = "regexp_replace(blocks.name, '^\\s*(bloco|torre|bl)\\.?\\s+', '', 'i')";

        $rows = Unit::query()
            ->where('units.condominium_id', $condominiumId)
            ->leftJoin('blocks', 'blocks.id', '=', 'units.block_id')
            ->where(function (Builder $q) use ($tokens, $blockName) {
                foreach ($tokens as $token) {
                    $q->where(function (Builder $q) use ($token, $blockName) {
                        $q->where('units.number', 'ilike', ListingFilters::contains($token))
                            // Start of a word of the block's name; the token is only letters and digits.
                            ->orWhereRaw("{$blockName} ~* ?", ['\\m'.$token]);
                    });
                }
            })
            ->select('units.*')
            ->with([
                'block:id,name',
                'memberships' => fn ($q) => $q->where('is_active', true)
                    ->whereIn('role', ResidentService::ROLES)
                    ->with('user:id,full_name')
                    ->orderBy('created_at'),
            ])
            ->orderByRaw('blocks.name nulls first')
            ->orderByRaw('length(units.number), units.number')
            ->limit($limit + 1)
            ->get();

        return self::group($rows, $limit, function (Unit $unit) {
            /** @var Collection<int, Membership> $memberships */
            $memberships = $unit->memberships;

            return [
                ...self::unit($unit),
                'location' => self::unitLabel($unit),
                'residents_count' => $memberships->count(),
                // The first names, for the line under the unit.
                'residents' => $memberships->take(3)->map(fn (Membership $m) => $m->displayName())->values()->all(),
            ];
        });
    }

    /**
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    private function occurrences(string $condominiumId, string $query, int $limit): array
    {
        $number = ListingFilters::protocolNumber($query, ProtocolNumber::OCCURRENCE);
        $words = ProtocolNumber::parse($query) ? [] : self::words($query);

        if ($number === null && $words === []) {
            return ['items' => [], 'has_more' => false];
        }

        $rows = Occurrence::query()
            ->where('condominium_id', $condominiumId)
            ->where(function (Builder $q) use ($number, $words) {
                if ($number !== null) {
                    $q->where('number', $number);
                }

                if ($words !== []) {
                    $q->orWhere(function (Builder $q) use ($words) {
                        foreach ($words as $word) {
                            $like = ListingFilters::contains($word);
                            $q->where(fn (Builder $q) => $q->whereRaw(self::plain('title').' ilike ?', [$like])
                                ->orWhereRaw(self::plain('description').' ilike ?', [$like]));
                        }
                    });
                }
            })
            ->with(['user:id,full_name', 'unit:id,number,block_id', 'unit.block:id,name', ...User::withMembershipsIn($condominiumId)])
            ->orderByDesc('created_at')
            ->orderByDesc('number')
            ->limit($limit + 1)
            ->get();

        return self::group($rows, $limit, fn (Occurrence $occurrence) => [
            'id' => $occurrence->id,
            'protocol' => $occurrence->protocol,
            'title' => $occurrence->title,
            'category' => $occurrence->getAttribute('category')?->value,
            'status' => $occurrence->status,
            'priority' => $occurrence->priority,
            'created_at' => $occurrence->created_at?->toJSON(),
            'resident' => self::resident($occurrence->user, $condominiumId, $occurrence->unit_id),
            'location' => $occurrence->locationLabel(),
        ]);
    }

    /**
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    private function reservations(string $condominiumId, string $query, int $limit): array
    {
        $number = ListingFilters::protocolNumber($query, ProtocolNumber::RESERVATION);
        $words = ProtocolNumber::parse($query) ? [] : self::words($query);

        if ($number === null && $words === []) {
            return ['items' => [], 'has_more' => false];
        }

        $rows = Reservation::query()
            ->where('condominium_id', $condominiumId)
            ->where(function (Builder $q) use ($number, $words) {
                if ($number !== null) {
                    $q->where('number', $number);
                }

                if ($words !== []) {
                    $q->orWhere(function (Builder $q) use ($words) {
                        foreach ($words as $word) {
                            $like = ListingFilters::contains($word);
                            $q->where(fn (Builder $q) => $q
                                ->whereHas('commonArea', fn (Builder $area) => $area->whereRaw(self::plain('common_areas.name').' ilike ?', [$like]))
                                ->orWhereRaw(self::plain("coalesce(reservations.notes, '')").' ilike ?', [$like])
                                ->orWhereHas('user', fn (Builder $user) => $user->whereRaw(self::plain('users.full_name').' ilike ?', [$like])));
                        }
                    });
                }
            })
            ->with(['commonArea:id,name', 'user:id,full_name', 'unit:id,number,block_id', 'unit.block:id,name', ...User::withMembershipsIn($condominiumId)])
            ->orderByDesc('start_time')
            ->orderByDesc('number')
            ->limit($limit + 1)
            ->get();

        return self::group($rows, $limit, function (Reservation $reservation) use ($condominiumId) {
            /** @var CommonArea|null $area */
            $area = $reservation->getRelation('commonArea');

            return [
                'id' => $reservation->id,
                'protocol' => $reservation->protocol,
                'status' => $reservation->status,
                'start_time' => self::json($reservation->getAttribute('start_time')),
                'end_time' => self::json($reservation->getAttribute('end_time')),
                'common_area' => $area ? ['id' => $area->id, 'name' => $area->name] : null,
                'resident' => self::resident($reservation->user, $condominiumId, $reservation->unit_id),
                'location' => self::unitLabel($reservation->unit),
            ];
        });
    }

    /** An instant of a model (a date cast) as the API writes it. */
    private static function json(mixed $at): ?string
    {
        return $at instanceof CarbonInterface ? $at->toJSON() : null;
    }

    /**
     * The first `limit` rows mapped, and whether there was one more.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $rows
     * @param  callable(T): array<string, mixed>  $map
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    private static function group(Collection $rows, int $limit, callable $map): array
    {
        return [
            'items' => $rows->take($limit)->map($map)->values()->all(),
            'has_more' => $rows->count() > $limit,
        ];
    }

    /** A column with the accents taken off, for an accent-blind ILIKE. */
    private static function plain(string $sql): string
    {
        return "translate({$sql}, '".self::ACCENTED."', '".self::PLAIN."')";
    }

    /**
     * The words of the search, without accents: "João  Ribeiro" → ["joao", "ribeiro"].
     *
     * @return list<string>
     */
    private static function words(string $query): array
    {
        $plain = Str::lower(Str::ascii($query));

        return array_values(array_filter(preg_split('/\s+/', $plain) ?: [], fn (string $word) => $word !== ''));
    }

    /**
     * Letters and digits of a unit search, split where a letter meets a
     * digit ("B402" → ["b", "402"]), without the noise words.
     *
     * @return list<string>
     */
    private static function unitTokens(string $query): array
    {
        $plain = Str::lower(Str::ascii($query));
        $tokens = preg_split('/[^a-z0-9]+|(?<=[a-z])(?=\d)|(?<=\d)(?=[a-z])/', $plain) ?: [];

        return array_values(array_filter($tokens, fn (string $token) => $token !== '' && ! in_array($token, self::UNIT_NOISE, true)));
    }

    /**
     * @return array{id: string, number: string, floor: mixed, block: array{id: string, name: string}|null}|null
     */
    private static function unit(?Unit $unit): ?array
    {
        if ($unit === null) {
            return null;
        }
        /** @var Block|null $block */
        $block = $unit->block;

        return [
            'id' => $unit->id,
            'number' => $unit->number,
            'floor' => $unit->floor,
            'block' => $block ? ['id' => $block->id, 'name' => $block->name] : null,
        ];
    }

    /** "Bloco A - 101", "Unidade 101", or null without a unit. */
    private static function unitLabel(mixed $unit): ?string
    {
        if (! $unit instanceof Unit) {
            return null;
        }
        /** @var Block|null $block */
        $block = $unit->block;

        return $block !== null ? "{$block->name} - {$unit->number}" : "Unidade {$unit->number}";
    }

    /**
     * Who asked, by the name this condominium gave (#80).
     *
     * @return array{id: string, name: ?string}|null
     */
    private static function resident(mixed $user, string $condominiumId, ?string $unitId): ?array
    {
        return ! $user instanceof User ? null : [
            'id' => $user->id,
            'name' => $user->displayNameIn($condominiumId, $unitId),
        ];
    }
}
