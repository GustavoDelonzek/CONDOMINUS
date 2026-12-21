<?php

namespace App\Services\Notifications;

use App\Enums\AnnouncementRecipientStatus;
use App\Enums\OccurrenceEventType;
use App\Enums\ReservationStatus;
use App\Http\Enums\EnumRoleUser;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\PanelNotification;
use App\Support\ListingFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * The notifications of the panel's bell (FRONTEND#58), written from the
 * events the system already has:
 *
 * - a new occurrence (its "created" event) and information the resident
 *   adds to one (resident_info, #28);
 * - a reservation asked by a resident that waits for approval;
 * - a reservation completed (scheduler) or canceled (by the resident, or
 *   by another syndic);
 * - an announcement whose sending is over, with how many it reached.
 *
 * Who gets them: every active management link (syndic, company admin) of
 * the condominium, except the person who did it. One row per user, with
 * its own read state.
 *
 * Written inside the caller's transaction, in a savepoint: rolled back with
 * what it tells about, and a failure here never undoes the occurrence or the
 * reservation (it is reported and the panel still shows them).
 */
class PanelNotifier
{
    /** Characters of a resident's text kept in the summary. */
    public const EXCERPT = 120;

    public function occurrenceEvent(OccurrenceEvent $event): void
    {
        // The raw value: the enum cast is not applied the same way by every caller's instance.
        $kind = match (OccurrenceEventType::tryFrom((string) ($event->getAttributes()['type'] ?? ''))) {
            OccurrenceEventType::CREATED => PanelNotification::OCCURRENCE_CREATED,
            OccurrenceEventType::RESIDENT_INFO => PanelNotification::OCCURRENCE_RESIDENT_REPLIED,
            default => null,
        };

        if ($kind === null) {
            return;
        }

        $this->safely(function () use ($event, $kind) {
            /** @var Occurrence|null $occurrence */
            $occurrence = Occurrence::withoutGlobalScopes()->withTrashed()->find($event->occurrence_id);
            if (! $occurrence) {
                return;
            }

            $name = $this->nameOf($occurrence->user_id, $occurrence->condominium_id) ?? 'Morador';
            $subject = ['type' => 'occurrence', 'id' => $occurrence->id, 'protocol' => $occurrence->protocol];

            $notification = $kind === PanelNotification::OCCURRENCE_CREATED
                ? new PanelNotification(
                    $occurrence->condominium_id,
                    $kind,
                    trim("Nova ocorrência {$occurrence->protocol}"),
                    "{$name} · {$occurrence->locationLabel()}: {$occurrence->title}",
                    $subject,
                )
                : new PanelNotification(
                    $occurrence->condominium_id,
                    $kind,
                    trim("{$name} respondeu {$occurrence->protocol}"),
                    '“'.Str::limit(Str::squish((string) $event->body), self::EXCERPT, '…', preserveWords: true).'”',
                    $subject,
                );

            $this->send($occurrence->condominium_id, $event->actor_user_id, $notification);
        });
    }

    /** A reservation asked by a resident, waiting for the syndic's decision. */
    public function reservationRequested(Reservation $reservation): void
    {
        if ($reservation->statusEnum() !== ReservationStatus::PENDING || $reservation->user_id === null) {
            return;
        }

        $this->safely(function () use ($reservation) {
            $name = $this->nameOf($reservation->user_id, $reservation->condominium_id) ?? 'Morador';

            $this->send($reservation->condominium_id, $reservation->user_id, new PanelNotification(
                $reservation->condominium_id,
                PanelNotification::RESERVATION_REQUESTED,
                "Reserva pedida: {$this->areaName($reservation)}",
                "{$name} pediu {$this->period($reservation)}.",
                $this->reservationSubject($reservation),
            ));
        });
    }

    /**
     * A reservation completed (after its period) or canceled. Lifting a
     * block is a cancellation too, of nobody's reservation: not told.
     */
    public function reservationStatusChanged(Reservation $reservation, ReservationStatus $previous): void
    {
        $status = $reservation->statusEnum();

        if ($previous === ReservationStatus::BLOCKED || $reservation->user_id === null
            || ! in_array($status, [ReservationStatus::COMPLETED, ReservationStatus::CANCELED], true)) {
            return;
        }

        $this->safely(function () use ($reservation, $status) {
            $name = $this->nameOf($reservation->user_id, $reservation->condominium_id) ?? 'Morador';
            $area = $this->areaName($reservation);
            $completed = $status === ReservationStatus::COMPLETED;

            $this->send($reservation->condominium_id, $completed ? null : $reservation->canceled_by, new PanelNotification(
                $reservation->condominium_id,
                $completed ? PanelNotification::RESERVATION_COMPLETED : PanelNotification::RESERVATION_CANCELED,
                trim('Reserva '.($reservation->protocol ?? '').($completed ? ' concluída' : ' cancelada')),
                $completed
                    ? "{$area} · {$name} · {$this->unitLabel($reservation->unit_id)}."
                    : ($reservation->canceled_by === $reservation->user_id
                        ? "{$name} cancelou {$area}, {$this->period($reservation)}."
                        : "{$area}, {$this->period($reservation)} ({$name})."),
                $this->reservationSubject($reservation),
            ));
        });
    }

    /**
     * Called after each recipient of $announcement leaves pending: once
     * none is left, the management learns how many it reached. The sending
     * runs one person at a time in one chain per condominium
     * (AnnouncementSender), so the last one is seen once.
     */
    public function announcementProgress(Announcement $announcement): void
    {
        $this->safely(function () use ($announcement) {
            $counts = AnnouncementRecipient::query()
                ->where('announcement_id', $announcement->id)
                ->selectRaw('count(*) as total, count(*) filter (where status = ?) as pending, count(*) filter (where status = ?) as sent', [
                    AnnouncementRecipientStatus::PENDING->value,
                    AnnouncementRecipientStatus::SENT->value,
                ])
                ->first();

            $total = (int) $counts->getAttribute('total');
            $sent = (int) $counts->getAttribute('sent');

            if ($total === 0 || (int) $counts->getAttribute('pending') > 0) {
                return;
            }

            $missed = $total - $sent;
            $people = $total === 1 ? 'morador' : 'moradores';
            $body = "“{$announcement->title}” chegou a {$sent} de {$total} {$people}."
                .($missed > 0 ? ' '.($missed === 1 ? '1 não recebeu.' : "{$missed} não receberam.") : '');

            $this->send($announcement->condominium_id, null, new PanelNotification(
                $announcement->condominium_id,
                PanelNotification::ANNOUNCEMENT_SENT,
                'Comunicado entregue',
                $body,
                ['type' => 'announcement', 'id' => $announcement->id],
                ['sent' => $sent, 'total' => $total],
            ));
        });
    }

    /** Active management links of the condominium, but $exceptUserId. */
    private function send(string $condominiumId, ?string $exceptUserId, PanelNotification $notification): void
    {
        $users = User::query()
            ->when($exceptUserId, fn ($query, $userId) => $query->whereKeyNot($userId))
            ->whereHas('memberships', fn ($query) => $query
                ->where('condominium_id', $condominiumId)
                ->whereIn('role', [EnumRoleUser::SYNDIC->value, EnumRoleUser::COMPANY_ADMIN->value])
                ->where('is_active', true))
            ->get();

        if ($users->isNotEmpty()) {
            Notification::sendNow($users, $notification);
        }
    }

    /**
     * In a savepoint: a database error rolls back only the notification.
     * A deadlock aborts the whole transaction, so it goes up.
     */
    private function safely(callable $write): void
    {
        try {
            DB::transaction(fn () => $write());
        } catch (DeadlockException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function nameOf(?string $userId, string $condominiumId): ?string
    {
        if ($userId === null) {
            return null;
        }

        return User::withTrashed()->find($userId)?->displayNameIn($condominiumId);
    }

    private function areaName(Reservation $reservation): string
    {
        return CommonArea::withoutGlobalScopes()->withTrashed()->find($reservation->common_area_id)->name ?? 'Área comum';
    }

    /** "02/01, das 11:00 às 16:00", in the condominium's time zone. */
    private function period(Reservation $reservation): string
    {
        $timezone = ListingFilters::timezone($reservation->condominium_id);
        $start = CarbonImmutable::parse($reservation->start_time)->setTimezone($timezone);
        $end = CarbonImmutable::parse($reservation->end_time)->setTimezone($timezone);

        return $start->format('d/m').", das {$start->format('H:i')} às {$end->format('H:i')}";
    }

    private function unitLabel(?string $unitId): string
    {
        /** @var Unit|null $unit */
        $unit = $unitId ? Unit::withoutGlobalScopes()->withTrashed()->find($unitId) : null;
        /** @var Block|null $block */
        $block = $unit ? Block::withoutGlobalScopes()->withTrashed()->find($unit->block_id) : null;

        return match (true) {
            $unit === null => 'Sem unidade',
            $block !== null => "{$block->name} - {$unit->number}",
            default => "Unidade {$unit->number}",
        };
    }

    /** @return array{type: string, id: string, protocol: string|null} */
    private function reservationSubject(Reservation $reservation): array
    {
        return ['type' => 'reservation', 'id' => $reservation->id, 'protocol' => $reservation->protocol];
    }
}
