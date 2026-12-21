<?php

namespace App\Http\Services;

use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceCategory;
use App\Enums\OccurrenceEventType;
use App\Enums\ReservationStatus;
use App\Models\Announcement;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Atividade recente" of the panel's home (FRONTEND#61): the last things
 * that happened in the condominium, newest first, from the records that
 * already exist (no table of its own):
 *
 * - occurrence_events: opened, answered to the resident, status changed;
 * - reservations: requested by a resident, approved or denied, canceled,
 *   completed (blocks of an area are the syndic's own and stay out);
 * - announcements: sent, with how many received it.
 *
 * Each source gives at most `limit` rows and the merge keeps the newest
 * `limit`. Internal notes and the record of the notices stay out: the feed
 * says what happened, not the notes about it. Structured, not text: the
 * panel writes the sentence ("Ana Ribeiro abriu OC-12").
 */
class DashboardActivityService
{
    public const DEFAULT_LIMIT = 8;

    public function __construct(
        private readonly AnnouncementService $announcementService
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(Membership $membership, int $limit): array
    {
        $condominiumId = $membership->condominium_id;
        $me = $membership->user_id;

        $items = [
            ...$this->occurrenceEvents($condominiumId, $limit, $me),
            ...$this->reservations($condominiumId, $limit, $me),
            ...$this->announcements($condominiumId, $limit, $me),
        ];

        usort($items, fn (array $a, array $b) => [$b['occurred_at'], $b['id']] <=> [$a['occurred_at'], $a['id']]);

        return array_slice($items, 0, $limit);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function occurrenceEvents(string $condominiumId, int $limit, string $me): array
    {
        $types = [
            OccurrenceEventType::CREATED->value => 'occurrence_created',
            OccurrenceEventType::PUBLIC_REPLY->value => 'occurrence_replied',
            OccurrenceEventType::STATUS_CHANGED->value => 'occurrence_status_changed',
        ];

        return OccurrenceEvent::query()
            ->where('condominium_id', $condominiumId)
            ->whereIn('type', array_keys($types))
            // A removed occurrence (soft-deleted) leaves the feed.
            ->whereHas('occurrence')
            ->with(['occurrence:id,condominium_id,number,title,category,unit_id', 'actor:id,full_name', 'actor.memberships' => fn ($query) => $query->where('condominium_id', $condominiumId)])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(function (OccurrenceEvent $event) use ($types, $condominiumId, $me): array {
                /** @var Occurrence|null $occurrence */
                $occurrence = $event->getRelation('occurrence');
                /** @var OccurrenceEventType $type */
                $type = $event->getAttribute('type');
                /** @var OccurrenceActor $actorType */
                $actorType = $event->getAttribute('actor_type');
                /** @var array<string, mixed> $payload */
                $payload = $event->getAttribute('payload');
                /** @var OccurrenceCategory|null $category */
                $category = $occurrence?->getAttribute('category');

                return [
                    'id' => "occurrence_event:{$event->getKey()}",
                    'type' => $types[$type->value],
                    'occurred_at' => self::json($event->getAttribute('created_at')),
                    'actor' => $actorType === OccurrenceActor::SYSTEM
                        ? null
                        : self::actor($event->getRelation('actor'), $condominiumId, $me, $occurrence?->unit_id),
                    // How it was opened: "whatsapp" or "panel".
                    'channel' => $type === OccurrenceEventType::CREATED
                        ? ($payload['channel'] ?? null)
                        : null,
                    // The new status, for status_changed.
                    'status' => $type === OccurrenceEventType::STATUS_CHANGED
                        ? ($payload['to'] ?? null)
                        : null,
                    'subject' => [
                        'kind' => 'occurrence',
                        'id' => $occurrence?->id,
                        'protocol' => $occurrence?->protocol,
                        'title' => $occurrence?->title,
                        // The front takes the category's prefix off the title.
                        'category' => $category?->value,
                    ],
                ];
            })
            ->all();
    }

    /**
     * One row of the feed per moment of a reservation: requested, decided,
     * canceled, completed. Each kind is its own query, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function reservations(string $condominiumId, int $limit, string $me): array
    {
        $query = fn () => Reservation::query()
            ->where('condominium_id', $condominiumId)
            // Blocks of an area have no resident: the syndic's own.
            ->whereNotNull('user_id')
            ->with(['commonArea:id,name', 'user:id,full_name', ...User::withMembershipsIn($condominiumId)])
            ->limit($limit);

        $rows = [];

        foreach ($query()->orderByDesc('created_at')->get() as $reservation) {
            $rows[] = self::reservationRow($reservation, 'reservation_requested', $reservation->created_at,
                self::actor($reservation->user, $condominiumId, $me, $reservation->unit_id));
        }

        $decided = $query()
            ->whereNotNull('decided_at')
            ->whereIn('status', ReservationStatus::values([ReservationStatus::CONFIRMED, ReservationStatus::DENIED, ReservationStatus::COMPLETED, ReservationStatus::CANCELED]))
            ->orderByDesc('decided_at')
            ->get();
        $canceled = $query()
            ->where('status', ReservationStatus::CANCELED->value)
            ->whereNotNull('canceled_at')
            ->orderByDesc('canceled_at')
            ->get();

        $people = User::query()
            ->whereIn('id', $decided->pluck('decided_by')->merge($canceled->pluck('canceled_by'))->filter()->unique()->values())
            ->with(['memberships' => fn ($q) => $q->where('condominium_id', $condominiumId)])
            ->get(['id', 'full_name'])
            ->keyBy('id');

        foreach ($decided as $reservation) {
            // Denied, or approved (also when canceled or completed later).
            $type = $reservation->status === ReservationStatus::DENIED->value ? 'reservation_denied' : 'reservation_confirmed';
            $rows[] = self::reservationRow($reservation, $type, $reservation->decided_at,
                self::actor($people->get($reservation->decided_by), $condominiumId, $me, null));
        }

        foreach ($canceled as $reservation) {
            $rows[] = self::reservationRow($reservation, 'reservation_canceled', $reservation->canceled_at,
                self::actor($people->get($reservation->canceled_by), $condominiumId, $me, null));
        }

        // Completed by the scheduler after the end: the end is the moment.
        foreach ($query()->where('status', ReservationStatus::COMPLETED->value)->orderByDesc('end_time')->get() as $reservation) {
            $rows[] = self::reservationRow($reservation, 'reservation_completed', $reservation->end_time, null);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $actor
     * @return array<string, mixed>
     */
    private static function reservationRow(Reservation $reservation, string $type, mixed $at, ?array $actor): array
    {
        return [
            'id' => "{$type}:{$reservation->id}",
            'type' => $type,
            'occurred_at' => self::json($at),
            'actor' => $actor,
            'channel' => null,
            'status' => null,
            'subject' => [
                'kind' => 'reservation',
                'id' => $reservation->id,
                'protocol' => $reservation->protocol,
                // The common area.
                'title' => $reservation->getRelation('commonArea')?->getAttribute('name'),
                'start_time' => self::json($reservation->start_time),
            ],
        ];
    }

    /**
     * Announcements, newest first, with how many received it (sent and not
     * failed) out of how many it was meant for.
     *
     * @return list<array<string, mixed>>
     */
    private function announcements(string $condominiumId, int $limit, string $me): array
    {
        /** @var Builder<Announcement> $query */
        $query = Announcement::query()->where('condominium_id', $condominiumId);

        return $this->announcementService->withCounts($query)
            ->with(['author:id,full_name', 'author.memberships' => fn ($q) => $q->where('condominium_id', $condominiumId)])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Announcement $announcement) => [
                'id' => "announcement:{$announcement->id}",
                'type' => 'announcement_sent',
                'occurred_at' => self::json($announcement->created_at),
                'actor' => self::actor($announcement->author, $condominiumId, $me, null),
                'channel' => null,
                'status' => null,
                'subject' => [
                    'kind' => 'announcement',
                    'id' => $announcement->id,
                    'protocol' => null,
                    'title' => $announcement->title,
                ],
                'recipients' => [
                    'total' => (int) $announcement->recipients_total,
                    'sent' => (int) $announcement->recipients_sent,
                    'pending' => (int) $announcement->recipients_pending,
                ],
            ])
            ->all();
    }

    /**
     * Who did it, by the name this condominium gave (#80); `is_me` when it
     * was the syndic asking ("Você respondeu OC-7").
     *
     * @return array{id: string, name: ?string, is_me: bool}|null
     */
    private static function actor(mixed $user, string $condominiumId, string $me, ?string $unitId): ?array
    {
        return ! $user instanceof User ? null : [
            'id' => $user->id,
            'name' => $user->displayNameIn($condominiumId, $unitId),
            'is_me' => $user->id === $me,
        ];
    }

    /** An instant of a model (a date cast) as the API writes it. */
    private static function json(mixed $at): ?string
    {
        return match (true) {
            $at instanceof CarbonInterface => $at->toJSON(),
            is_string($at) => CarbonImmutable::parse($at)->toJSON(),
            default => null,
        };
    }
}
