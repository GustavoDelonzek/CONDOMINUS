<?php

namespace App\Http\Services;

use App\Bot\BotFlow;
use App\Enums\OccurrenceStatus;
use App\Enums\ReservationStatus;
use App\Models\BotConversation;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\WhatsappInstance;
use App\Support\ListingFilters;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The home of the panel (#32): what needs the syndic now (pending block),
 * a few numbers of the period (KPIs) and the state of the WhatsApp
 * connection, in one response. One aggregate query per table.
 *
 * Cached for CACHE_SECONDS per condominium, period and limit: the home is
 * "almost live" and nothing needs to be invalidated.
 */
class DashboardService
{
    public const CACHE_SECONDS = 60;

    public const DEFAULT_DAYS = 30;

    public const DEFAULT_LIMIT = 5;

    public function summary(Membership $membership, array $filters): array
    {
        $condominiumId = $membership->condominium_id;
        $days = (int) (data_get($filters, 'days') ?? self::DEFAULT_DAYS);
        $limit = (int) (data_get($filters, 'limit') ?? self::DEFAULT_LIMIT);

        return Cache::remember(
            self::cacheKey($condominiumId, $days, $limit),
            self::CACHE_SECONDS,
            fn () => $this->build($condominiumId, $days, $limit),
        );
    }

    public static function cacheKey(string $condominiumId, int $days, int $limit): string
    {
        return "dashboard:summary:{$condominiumId}:{$days}:{$limit}";
    }

    private function build(string $condominiumId, int $days, int $limit): array
    {
        $now = CarbonImmutable::now();
        $timezone = ListingFilters::timezone($condominiumId);
        // Whole days in the condominium's time zone, today included, as the
        // listing filters read date_from (#53): the panel can link a KPI to
        // the listing with date_from = period.date_from.
        $from = $now->setTimezone($timezone)
            ->startOfDay()
            ->subDays($days - 1);

        $occurrences = $this->occurrenceNumbers($condominiumId, $from);
        $pendingReservations = $this->pendingReservationsQuery($condominiumId)->count();

        return [
            'period' => [
                'days' => $days,
                'from' => $from->toJSON(),
                'to' => $now->toJSON(),
                // The first day in the condominium's calendar (Y-m-d), the
                // value the listings take as date_from.
                'date_from' => $from->toDateString(),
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
                ],
                'bot' => $this->botNumbers($condominiumId, $from),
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
    private function occurrenceNumbers(string $condominiumId, CarbonImmutable $from): array
    {
        $row = Occurrence::query()
            ->where('condominium_id', $condominiumId)
            ->selectRaw(
                'count(*) filter (where status = ?) as open,
                 count(*) filter (where status = ?) as in_progress,
                 count(*) filter (where status = ? and first_response_at is null) as unanswered,
                 count(*) filter (where status in (?, ?) and resolved_at >= ?) as resolved_in_period,
                 count(*) filter (where first_response_at >= ?) as responded_in_period,
                 percentile_cont(0.5) within group (order by extract(epoch from first_response_at - created_at))
                     filter (where first_response_at >= ?) as median_first_response_seconds,
                 count(*) filter (where rating_requested_at >= ?) as rating_requested,
                 count(*) filter (where rated_at >= ?) as rating_count,
                 count(*) filter (where rated_at >= ? and rating >= 4) as rating_satisfied,
                 avg(rating) filter (where rated_at >= ?) as rating_average',
                [
                    OccurrenceStatus::OPEN->value,
                    OccurrenceStatus::IN_PROGRESS->value,
                    OccurrenceStatus::OPEN->value,
                    OccurrenceStatus::RESOLVED->value,
                    OccurrenceStatus::CLOSED->value,
                    $from,
                    $from,
                    $from,
                    $from,
                    $from,
                    $from,
                    $from,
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
    private function botNumbers(string $condominiumId, CarbonImmutable $from): array
    {
        $conversations = BotConversation::query()
            ->where('condominium_id', $condominiumId)
            ->where('started_at', '>=', $from)
            ->whereNotNull('flow')
            // The rating (#29) is a question of the bot's, not a task of the resident's.
            ->where('flow', '!=', BotFlow::RATING->value)
            ->selectRaw("count(*) as conversations, count(*) filter (where outcome = 'completed') as completed")
            ->toBase()
            ->first();

        return [
            'conversations' => (int) $conversations->conversations,
            'completed' => (int) $conversations->completed,
            'messages_received' => MessageLog::query()
                ->where('condominium_id', $condominiumId)
                ->where('created_at', '>=', $from)
                ->where('direction', 'inbound')
                ->count(),
        ];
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
            ->get(['id', 'number', 'title', 'category', 'priority', 'created_at'])
            ->map(fn (Occurrence $occurrence) => [
                'id' => $occurrence->id,
                'protocol' => $occurrence->protocol,
                'title' => $occurrence->title,
                'category' => $occurrence->category->value,
                'priority' => $occurrence->priority,
                'created_at' => $occurrence->created_at->toJSON(),
                'age_seconds' => self::age($occurrence->created_at, $now),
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
            ->with('commonArea:id,name')
            ->orderBy('start_time')
            ->orderBy('number')
            ->limit($limit)
            ->get(['id', 'number', 'common_area_id', 'start_time', 'end_time', 'created_at'])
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
            ])
            ->all();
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

    private static function age(DateTimeInterface $since, CarbonImmutable $now): int
    {
        return max(0, $now->getTimestamp() - $since->getTimestamp());
    }
}
