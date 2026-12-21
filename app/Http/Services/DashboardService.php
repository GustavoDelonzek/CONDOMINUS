<?php

namespace App\Http\Services;

use App\Bot\BotFlow;
use App\Enums\OccurrenceStatus;
use App\Enums\ReservationStatus;
use App\Models\Block;
use App\Models\BotConversation;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Support\DailySeries;
use App\Support\ListingFilters;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The home of the panel (#32): what needs the syndic now (pending block),
 * a few numbers of the period (KPIs) and the state of the WhatsApp
 * connection, in one response. One aggregate query per table.
 *
 * The KPIs of the period also come for the period of the same length
 * right before (kpis.previous) and day by day (kpis.series), for the
 * variation and the sparklines of the cards (FRONTEND#51).
 *
 * Cached for CACHE_SECONDS per condominium, period and limit: the home is
 * "almost live". A reservation decided or an occurrence answered drops the
 * cache of its condominium (forget(), FRONTEND#61), so the pending list and
 * the menu counters follow the syndic's action at once.
 */
class DashboardService
{
    public const CACHE_SECONDS = 60;

    public const DEFAULT_DAYS = 30;

    public const DEFAULT_LIMIT = 5;

    /** Longest chosen period (from/to), in days: a leap year, as the report. */
    public const MAX_DAYS = 366;

    public function summary(Membership $membership, array $filters): array
    {
        $condominiumId = $membership->condominium_id;
        $limit = (int) (data_get($filters, 'limit') ?? self::DEFAULT_LIMIT);
        $dateFrom = data_get($filters, 'from');
        $dateTo = data_get($filters, 'to');

        // A chosen period (FRONTEND#61) is its own entry; otherwise the last
        // `days` days, today included.
        $period = $dateFrom !== null && $dateTo !== null
            ? "{$dateFrom}:{$dateTo}"
            : (string) (int) (data_get($filters, 'days') ?? self::DEFAULT_DAYS);

        return Cache::remember(
            self::cacheKey($condominiumId, $period, $limit),
            self::CACHE_SECONDS,
            fn () => $this->build($condominiumId, $limit, data_get($filters, 'days'), $dateFrom, $dateTo),
        );
    }

    /**
     * The entry of a condominium carries its version: forget() moves it,
     * so every period and limit cached for it is left behind at once.
     */
    public static function cacheKey(string $condominiumId, int|string $period, int $limit): string
    {
        $version = Cache::get(self::versionKey($condominiumId), '0');

        return "dashboard:summary:{$condominiumId}:v{$version}:{$period}:{$limit}";
    }

    /**
     * Drops the cached summaries of a condominium (FRONTEND#61): after the
     * syndic decides a reservation or answers an occurrence, the pending
     * list and the menu counters show it at once, not up to 60 s later.
     */
    public static function forget(string $condominiumId): void
    {
        // After the commit: a summary built before it would be cached
        // under the new version with the old numbers.
        DB::afterCommit(fn () => Cache::forever(self::versionKey($condominiumId), (string) Str::uuid()));
    }

    private static function versionKey(string $condominiumId): string
    {
        return "dashboard:summary:{$condominiumId}:version";
    }

    private function build(string $condominiumId, int $limit, mixed $days, ?string $dateFrom, ?string $dateTo): array
    {
        $now = CarbonImmutable::now();
        $timezone = ListingFilters::timezone($condominiumId);

        if ($dateFrom !== null && $dateTo !== null) {
            // Both days inclusive, at 00:00 in the condominium's time zone,
            // as the report and the listings read them (#53).
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $dateFrom, $timezone);
            $last = CarbonImmutable::createFromFormat('!Y-m-d', $dateTo, $timezone);
            $days = (int) round($from->diffInDays($last)) + 1;
        } else {
            $days = (int) ($days ?? self::DEFAULT_DAYS);
            // Whole days in the condominium's time zone, today included, as
            // the listing filters read date_from (#53): the panel can link a
            // KPI to the listing with date_from = period.date_from.
            $from = $now->setTimezone($timezone)
                ->startOfDay()
                ->subDays($days - 1);
            $last = $now->setTimezone($timezone)->startOfDay();
        }
        // Exclusive: 00:00 of the day after the last one. For a period that
        // ends today it is still ahead, so everything up to now counts.
        $end = $last->addDay();

        $occurrences = $this->occurrenceNumbers($condominiumId, $from, $end);
        $pendingReservations = $this->pendingReservationsQuery($condominiumId)->count();

        return [
            'period' => [
                'days' => $days,
                'from' => $from->toJSON(),
                'to' => $end->min($now)->toJSON(),
                // The first and the last day in the condominium's calendar
                // (Y-m-d), the values the listings take as date_from/date_to.
                'date_from' => $from->toDateString(),
                'date_to' => $last->toDateString(),
                'timezone' => $timezone,
            ],
            'kpis' => [
                'occurrences' => [
                    'open' => $occurrences['open'],
                    'in_progress' => $occurrences['in_progress'],
                    'resolved_in_period' => $occurrences['resolved_in_period'],
                    'median_first_response_seconds' => $occurrences['median_first_response_seconds'],
                    'responded_in_period' => $occurrences['responded_in_period'],
                    'rating' => $occurrences['rating'],
                ],
                'reservations' => [
                    'pending' => $pendingReservations,
                    // When the oldest pending request was made, for "a mais
                    // antiga espera há 18 h" (FRONTEND#61); null without any.
                    'oldest_pending_at' => $this->oldestPendingReservationAt($condominiumId),
                ],
                'bot' => $this->botNumbers($condominiumId, $from, $end),
                'previous' => $this->previous($condominiumId, $from, $days),
                'series' => $this->series($condominiumId, $timezone, $from, $days),
            ],
            'pending' => [
                'occurrences' => [
                    'total' => $occurrences['unanswered'],
                    'items' => $this->unansweredOccurrences($condominiumId, $limit, $now),
                ],
                'reservations' => [
                    'total' => $pendingReservations,
                    'items' => $this->pendingReservations($condominiumId, $limit, $now),
                ],
            ],
            'whatsapp' => $this->whatsapp($condominiumId),
            'condominium' => $this->structure($condominiumId),
            'generated_at' => $now->toJSON(),
        ];
    }

    /**
     * Counts and the median time to the first reply, in one query. The
     * median (percentile_cont with FILTER, checked on Postgres) is not
     * pulled by one occurrence forgotten for weeks, as a mean would be.
     * It covers the occurrences first answered in the period.
     *
     * Resolved in the period: resolved_at in the period, also when it was
     * closed after; one closed without being resolved does not count.
     *
     * Rating of the service (#29), by when it happened: questions sent
     * (requested), scores given (count), of which 4 or 5 (satisfied: CSAT
     * = satisfied / count) and their mean. The response rate is count /
     * requested, roughly: a score may come in the period after its question.
     *
     * @return array<string, mixed>
     */
    private function occurrenceNumbers(string $condominiumId, CarbonImmutable $from, CarbonImmutable $end): array
    {
        // [$from, $end): $end is the day after the last one of the period.
        $period = [$from, $end];

        $row = Occurrence::query()
            ->where('condominium_id', $condominiumId)
            ->selectRaw(
                'count(*) filter (where status = ?) as open,
                 count(*) filter (where status = ?) as in_progress,
                 count(*) filter (where status = ? and first_response_at is null) as unanswered,
                 count(*) filter (where status in (?, ?) and resolved_at >= ? and resolved_at < ?) as resolved_in_period,
                 count(*) filter (where first_response_at >= ? and first_response_at < ?) as responded_in_period,
                 percentile_cont(0.5) within group (order by extract(epoch from first_response_at - created_at))
                     filter (where first_response_at >= ? and first_response_at < ?) as median_first_response_seconds,
                 count(*) filter (where rating_requested_at >= ? and rating_requested_at < ?) as rating_requested,
                 count(*) filter (where rated_at >= ? and rated_at < ?) as rating_count,
                 count(*) filter (where rated_at >= ? and rated_at < ? and rating >= 4) as rating_satisfied,
                 avg(rating) filter (where rated_at >= ? and rated_at < ?) as rating_average',
                [
                    OccurrenceStatus::OPEN->value,
                    OccurrenceStatus::IN_PROGRESS->value,
                    OccurrenceStatus::OPEN->value,
                    OccurrenceStatus::RESOLVED->value,
                    OccurrenceStatus::CLOSED->value,
                    ...$period, ...$period, ...$period, ...$period, ...$period, ...$period, ...$period,
                ],
            )
            ->toBase()
            ->first();

        return [
            'open' => (int) $row->open,
            'in_progress' => (int) $row->in_progress,
            'unanswered' => (int) $row->unanswered,
            'resolved_in_period' => (int) $row->resolved_in_period,
            'responded_in_period' => (int) $row->responded_in_period,
            'median_first_response_seconds' => $row->median_first_response_seconds === null
                ? null
                : (int) round((float) $row->median_first_response_seconds),
            'rating' => [
                'requested' => (int) $row->rating_requested,
                'count' => (int) $row->rating_count,
                'satisfied' => (int) $row->rating_satisfied,
                'average' => $row->rating_average === null ? null : round((float) $row->rating_average, 2),
            ],
        ];
    }

    /**
     * Bot use in the period: conversations with a task (rows without a
     * flow are time in the menu, #48), how many were completed, and the
     * messages residents sent.
     *
     * @return array{conversations: int, completed: int, messages_received: int}
     */
    private function botNumbers(string $condominiumId, CarbonImmutable $from, ?CarbonImmutable $until = null): array
    {
        $conversations = $this->botConversationsQuery($condominiumId)
            ->where('started_at', '>=', $from)
            ->when($until, fn (Builder $query) => $query->where('started_at', '<', $until))
            ->selectRaw("count(*) as conversations, count(*) filter (where outcome = 'completed') as completed")
            ->toBase()
            ->first();

        return [
            'conversations' => (int) $conversations->conversations,
            'completed' => (int) $conversations->completed,
            'messages_received' => MessageLog::query()
                ->where('condominium_id', $condominiumId)
                ->where('created_at', '>=', $from)
                ->when($until, fn (Builder $query) => $query->where('created_at', '<', $until))
                ->where('direction', 'inbound')
                ->count(),
        ];
    }

    /**
     * Bot conversations with a task: rows without a flow are time in the
     * menu (#48), and the rating (#29) is a question of the bot's, not a
     * task of the resident's.
     *
     * @return Builder<BotConversation>
     */
    private function botConversationsQuery(string $condominiumId): Builder
    {
        return BotConversation::query()
            ->where('condominium_id', $condominiumId)
            ->whereNotNull('flow')
            ->where('flow', '!=', BotFlow::RATING->value);
    }

    /**
     * The numbers of the period for the $days whole days right before $from,
     * by the same rules (open, in progress and pending are now, so they have
     * no previous). Null when the condominium has no occurrence and no bot
     * conversation before $from: there is nothing to compare.
     *
     * @return array<string, mixed>|null
     */
    private function previous(string $condominiumId, CarbonImmutable $from, int $days): ?array
    {
        $hasHistory = Occurrence::query()
            ->where('condominium_id', $condominiumId)
            ->where('created_at', '<', $from)
            ->exists()
            || BotConversation::query()
                ->where('condominium_id', $condominiumId)
                ->where('started_at', '<', $from)
                ->exists();

        if (! $hasHistory) {
            return null;
        }

        $start = $from->subDays($days);
        $resolved = 'status in (?, ?) and resolved_at >= ? and resolved_at < ?';
        $responded = 'first_response_at >= ? and first_response_at < ?';
        $rated = 'rated_at >= ? and rated_at < ?';
        $period = [$start, $from];

        $row = Occurrence::query()
            ->where('condominium_id', $condominiumId)
            ->selectRaw(
                "count(*) filter (where {$resolved}) as resolved_in_period,
                 count(*) filter (where {$responded}) as responded_in_period,
                 percentile_cont(0.5) within group (order by extract(epoch from first_response_at - created_at))
                     filter (where {$responded}) as median_first_response_seconds,
                 count(*) filter (where rating_requested_at >= ? and rating_requested_at < ?) as rating_requested,
                 count(*) filter (where {$rated}) as rating_count,
                 count(*) filter (where {$rated} and rating >= 4) as rating_satisfied,
                 avg(rating) filter (where {$rated}) as rating_average",
                [
                    OccurrenceStatus::RESOLVED->value,
                    OccurrenceStatus::CLOSED->value,
                    ...$period, ...$period, ...$period, ...$period, ...$period, ...$period, ...$period,
                ],
            )
            ->toBase()
            ->first();

        return [
            'period' => [
                'days' => $days,
                'from' => $start->toJSON(),
                'to' => $from->toJSON(),
                'date_from' => $start->toDateString(),
                'date_to' => $from->subDay()->toDateString(),
            ],
            'occurrences' => [
                'resolved_in_period' => (int) $row->resolved_in_period,
                'median_first_response_seconds' => $row->median_first_response_seconds === null
                    ? null
                    : (int) round((float) $row->median_first_response_seconds),
                'responded_in_period' => (int) $row->responded_in_period,
                'rating' => [
                    'requested' => (int) $row->rating_requested,
                    'count' => (int) $row->rating_count,
                    'satisfied' => (int) $row->rating_satisfied,
                    'average' => $row->rating_average === null ? null : round((float) $row->rating_average, 2),
                ],
            ],
            'bot' => $this->botNumbers($condominiumId, $start, $from),
        ];
    }

    /**
     * Day by day of the period, today included: occurrences first answered
     * (with the median time to the first reply), resolved, and bot
     * conversations with a task, by the same rules as the KPIs.
     *
     * @return list<array<string, int|string|null>>
     */
    private function series(string $condominiumId, string $timezone, CarbonImmutable $from, int $days): array
    {
        $end = $from->addDays($days);
        $occurrences = fn () => Occurrence::query()->where('condominium_id', $condominiumId);

        $responded = DailySeries::perDay(
            $occurrences(), 'first_response_at', $timezone, $from, $end,
            'extract(epoch from first_response_at - created_at)',
        );
        $resolved = DailySeries::perDay(
            $occurrences()->whereIn('status', [OccurrenceStatus::RESOLVED->value, OccurrenceStatus::CLOSED->value]),
            'resolved_at', $timezone, $from, $end,
        );
        $conversations = DailySeries::perDay(
            $this->botConversationsQuery($condominiumId), 'started_at', $timezone, $from, $end,
        );

        return array_map(fn (string $day) => [
            'date' => $day,
            'responded' => $responded[$day]['count'] ?? 0,
            'median_first_response_seconds' => $responded[$day]['median_seconds'] ?? null,
            'resolved' => $resolved[$day]['count'] ?? 0,
            'bot_conversations' => $conversations[$day]['count'] ?? 0,
        ], DailySeries::days($from, $days));
    }

    /**
     * Open occurrences nobody has answered yet, the oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function unansweredOccurrences(string $condominiumId, int $limit, CarbonImmutable $now): array
    {
        return Occurrence::query()
            ->where('condominium_id', $condominiumId)
            ->where('status', OccurrenceStatus::OPEN->value)
            ->whereNull('first_response_at')
            ->orderBy('created_at')
            ->orderBy('number')
            ->limit($limit)
            ->with(['user:id,full_name', 'unit:id,number,block_id', 'unit.block:id,name', ...User::withMembershipsIn($condominiumId)])
            ->get(['id', 'condominium_id', 'number', 'title', 'category', 'priority', 'user_id', 'unit_id', 'created_at'])
            ->map(fn (Occurrence $occurrence) => [
                'id' => $occurrence->id,
                'protocol' => $occurrence->protocol,
                'title' => $occurrence->title,
                'category' => $occurrence->category->value,
                'priority' => $occurrence->priority,
                'created_at' => $occurrence->created_at->toJSON(),
                'age_seconds' => self::age($occurrence->created_at, $now),
                // Who asked and where, for the line of the pending list
                // (FRONTEND#61): "João Teixeira · Bloco B - 402".
                'resident' => self::resident($occurrence->user, $condominiumId, $occurrence->unit_id),
                'location' => $occurrence->locationLabel(),
            ])
            ->all();
    }

    /**
     * Reservations waiting for the syndic, the soonest event first: the
     * one about to happen is the most urgent (pesquisa 6).
     *
     * @return list<array<string, mixed>>
     */
    private function pendingReservations(string $condominiumId, int $limit, CarbonImmutable $now): array
    {
        return $this->pendingReservationsQuery($condominiumId)
            ->with(['commonArea:id,name', 'user:id,full_name', 'unit:id,number,block_id', 'unit.block:id,name', ...User::withMembershipsIn($condominiumId)])
            ->orderBy('start_time')
            ->orderBy('number')
            ->limit($limit)
            ->get(['id', 'condominium_id', 'number', 'common_area_id', 'user_id', 'unit_id', 'start_time', 'end_time', 'created_at'])
            ->map(fn (Reservation $reservation) => [
                'id' => $reservation->id,
                'protocol' => $reservation->protocol,
                'title' => $reservation->commonArea?->name,
                'common_area' => $reservation->commonArea ? [
                    'id' => $reservation->commonArea->id,
                    'name' => $reservation->commonArea->name,
                ] : null,
                'start_time' => $reservation->start_time?->toJSON(),
                'end_time' => $reservation->end_time?->toJSON(),
                'created_at' => $reservation->created_at->toJSON(),
                'age_seconds' => self::age($reservation->created_at, $now),
                // FRONTEND#61, as for the occurrences.
                'resident' => self::resident($reservation->user, $condominiumId, $reservation->unit_id),
                'location' => self::unitLabel($reservation->unit),
            ])
            ->all();
    }

    private function oldestPendingReservationAt(string $condominiumId): ?string
    {
        $oldest = $this->pendingReservationsQuery($condominiumId)->min('created_at');

        return $oldest === null ? null : CarbonImmutable::parse($oldest)->toJSON();
    }

    /** @return Builder<Reservation> */
    private function pendingReservationsQuery(string $condominiumId): Builder
    {
        return Reservation::query()
            ->where('condominium_id', $condominiumId)
            ->where('status', ReservationStatus::PENDING->value);
    }

    /**
     * The last state of the connection stored for the instance, without
     * asking the provider: the CONNECTION_UPDATE webhook, the whatsapp:health
     * command (every 5 minutes) and the WhatsApp screen keep it (#47).
     * "open" is connected. disconnected_since: when a connected instance
     * went down, null while connected (and for one that never connected).
     * checked_at: when the state was last received or asked.
     *
     * @return array{status: string, connected: bool, disconnected_since: ?string, checked_at: ?string}
     */
    private function whatsapp(string $condominiumId): array
    {
        $instance = WhatsappInstance::where('condominium_id', $condominiumId)
            ->first(['status', 'status_checked_at', 'disconnected_at']);

        return [
            'status' => $instance?->status ?? 'not_configured',
            'connected' => $instance?->isConnected() ?? false,
            'disconnected_since' => $instance?->disconnected_at?->toJSON(),
            'checked_at' => $instance?->status_checked_at?->toJSON(),
        ];
    }

    /**
     * Size of the condominium, under its name in the panel's menu
     * ("48 unidades · 2 blocos", FRONTEND#60). Soft-deleted ones are out.
     *
     * @return array{units: int, blocks: int}
     */
    private function structure(string $condominiumId): array
    {
        return [
            'units' => Unit::where('condominium_id', $condominiumId)->count(),
            'blocks' => Block::where('condominium_id', $condominiumId)->count(),
        ];
    }

    /**
     * The resident of a pending item, by the name this condominium gave
     * (#80); null when there is none (a porter's occurrence, a removed user).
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

    private static function age(DateTimeInterface $since, CarbonImmutable $now): int
    {
        return max(0, $now->getTimestamp() - $since->getTimestamp());
    }
}
