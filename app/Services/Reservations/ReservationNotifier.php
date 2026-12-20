<?php

namespace App\Services\Reservations;

use App\Enums\MessageStatus;
use App\Enums\ReservationStatus;
use App\Http\Enums\EnumRoleUser;
use App\Jobs\SendWhatsAppMessages;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\MessageLog;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\OutgoingMessage;
use App\Support\LocalDate;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the resident on WhatsApp what happened to their reservation (#16):
 * approved, denied, canceled by the syndic or expired. Same template as
 * the occurrences: protocol, status in Portuguese and the reason.
 *
 * Reservations have no timeline, so the record of the notice is its
 * message_logs row (reservation_id), with the delivery status kept by the
 * reliable sending (#36). Callers decide when to tell: the syndic's
 * decision in the panel and the scheduler do; the resident's own
 * cancellation in the bot does not, since the bot already answers it.
 */
class ReservationNotifier
{
    /** Statuses the resident is told about. */
    public const NOTIFIED = [
        ReservationStatus::CONFIRMED,
        ReservationStatus::DENIED,
        ReservationStatus::CANCELED,
        ReservationStatus::EXPIRED,
    ];

    /** message_logs.error when the condominium has no WhatsApp instance. */
    public const NO_INSTANCE_ERROR = 'Condominium has no WhatsApp instance.';

    public function __construct(private readonly ReservationBookingService $booking) {}

    /**
     * Notice of the reservation's current status, when it is one the
     * resident is told about. $previous is the status before the change:
     * a lifted block (blocked -> canceled) tells no one.
     *
     * The status has already changed: a failure here is reported and
     * never undoes it nor fails the request.
     */
    public function statusChanged(Reservation $reservation, ReservationStatus $previous): void
    {
        $status = $reservation->statusEnum();

        if ($previous === ReservationStatus::BLOCKED || ! in_array($status, self::NOTIFIED, true)) {
            return;
        }

        try {
            $this->send($reservation);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Tell the condominium's syndics on WhatsApp of a reservation waiting
     * for their approval (#84), like a new occurrence (#51): every active
     * syndic membership with a phone and notify_new_occurrences on (the
     * same opt-out, kept under its name). Through the reliable sending
     * (#36), once the caller's transaction commits.
     *
     * The message_logs row is not tied to the reservation: reservation_id
     * marks the notice to the resident (latestNotification, #16).
     *
     * The reservation is already registered: with no one to tell, no
     * WhatsApp instance or an error, it is logged and the syndic still
     * sees it in the panel. Returns how many syndics it was queued for.
     *
     * A savepoint inside the caller's transaction: a database error here
     * rolls back only the notice, never aborts the transaction that holds
     * the reservation.
     */
    public function pendingToSyndics(Reservation $reservation): int
    {
        try {
            return DB::transaction(fn () => $this->sendToSyndics($reservation));
        } catch (DeadlockException $e) {
            // Not rolled back to the savepoint: the whole transaction is
            // aborted, so the caller cannot go on with it.
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    private function sendToSyndics(Reservation $reservation): int
    {
        if ($reservation->statusEnum() !== ReservationStatus::PENDING) {
            return 0;
        }

        // The requester is not told of their own request (a syndic who is also a resident).
        $syndics = User::whereNotNull('phone_number')
            ->when($reservation->user_id, fn ($query, $userId) => $query->whereKeyNot($userId))
            ->whereHas('memberships', fn ($query) => $query
                ->where('condominium_id', $reservation->condominium_id)
                ->where('role', EnumRoleUser::SYNDIC->value)
                ->where('is_active', true)
                ->where('notify_new_occurrences', true))
            ->get();

        if ($syndics->isEmpty()) {
            Log::warning('No syndic to tell of a pending reservation', [
                'reservation_id' => $reservation->id,
                'condominium_id' => $reservation->condominium_id,
            ]);

            return 0;
        }

        $instanceName = WhatsappInstance::where('condominium_id', $reservation->condominium_id)
            ->value('instance_id');

        if (! $instanceName) {
            Log::warning('Syndic not told of a pending reservation: condominium has no WhatsApp instance', [
                'reservation_id' => $reservation->id,
                'condominium_id' => $reservation->condominium_id,
            ]);

            return 0;
        }

        $text = $this->syndicText($reservation);

        foreach ($syndics as $syndic) {
            $to = $syndic->wa_jid ?? ltrim($syndic->phone_number, '+');
            $message = OutgoingMessage::logged($reservation->condominium_id, $syndic->id, $to, $text);

            // One job per syndic: a number that fails does not hold the others back.
            SendWhatsAppMessages::dispatch($instanceName, [$message])
                ->onQueue('notifications')
                ->afterCommit();
        }

        return $syndics->count();
    }

    private function send(Reservation $reservation): void
    {
        $user = $reservation->user_id ? User::find($reservation->user_id) : null;

        if (! $user?->phone_number) {
            // message_logs needs a user and a number: nothing to record there.
            Log::warning('Resident not told of a reservation: no one to write to', [
                'reservation_id' => $reservation->id,
                'status' => $reservation->status,
            ]);

            return;
        }

        // The JID seen on WhatsApp if known; else the number without "+".
        $to = $user->wa_jid ?? ltrim($user->phone_number, '+');
        $message = OutgoingMessage::logged(
            $reservation->condominium_id,
            $user->id,
            $to,
            $this->text($reservation),
            $reservation->id,
        );

        $instanceName = WhatsappInstance::where('condominium_id', $reservation->condominium_id)
            ->value('instance_id');

        if (! $instanceName) {
            MessageLog::whereKey($message->messageLogId)->update([
                'status' => MessageStatus::FAILED,
                'error' => self::NO_INSTANCE_ERROR,
            ]);

            return;
        }

        SendWhatsAppMessages::dispatch($instanceName, [$message])
            ->onQueue('notifications')
            ->afterCommit();
    }

    /**
     * *Reserva RS-17* — Salão de Festas
     * Data: 27/12/2026, 18:00–23:00
     * Status: *Recusada*
     * Motivo: "Salão em manutenção."
     */
    public function text(Reservation $reservation): string
    {
        $area = CommonArea::withTrashed()->find($reservation->common_area_id);
        $status = $reservation->statusEnum();

        $lines = [
            "*Reserva {$reservation->protocol}*".($area ? " — {$area->name}" : ''),
            'Data: '.$this->period($reservation),
            "Status: *{$status->label()}*".($status === ReservationStatus::CANCELED ? ' pelo síndico' : ''),
        ];

        $reason = match ($status) {
            ReservationStatus::CANCELED => $reservation->cancel_reason,
            default => $reservation->decision_reason,
        };

        if ($reason !== null && $reason !== '') {
            $lines[] = $status === ReservationStatus::CONFIRMED
                ? "Síndico: \"{$reason}\""
                : "Motivo: \"{$reason}\"";
        }

        if ($status === ReservationStatus::CONFIRMED && $area
            && ($hours = $this->booking->rules($area)->cancelUntilHours) > 0) {
            $lines[] = "Cancelamento: até {$hours}h antes do início.";
        }

        if ($status === ReservationStatus::EXPIRED) {
            // Once the period has started, a new request makes no sense.
            $lines[] = $reservation->start_time?->isFuture()
                ? 'O pedido não foi analisado a tempo. Se ainda quiser a área, faça um novo pedido.'
                : 'O pedido não foi analisado a tempo.';
        }

        return implode("\n", $lines);
    }

    /**
     * *Nova reserva para aprovar RS-17*
     * Espaço: Salão de Festas
     * Data: 27/12/2026, 18:00–23:00
     * Unidade: Bloco A - 101
     *
     * Aprove ou recuse pelo painel.
     */
    public function syndicText(Reservation $reservation): string
    {
        $area = CommonArea::withTrashed()->find($reservation->common_area_id);
        $unit = $reservation->unit_id ? Unit::with('block')->find($reservation->unit_id) : null;
        $unitLabel = match (true) {
            $unit === null => '—',
            $unit->block !== null => "{$unit->block->name} - {$unit->number}",
            default => "Unidade {$unit->number}",
        };

        return implode("\n", [
            "*Nova reserva para aprovar {$reservation->protocol}*",
            'Espaço: '.($area->name ?? '—'),
            'Data: '.$this->period($reservation),
            "Unidade: {$unitLabel}",
            '',
            'Aprove ou recuse pelo painel.',
        ]);
    }

    /** 27/12/2026, 18:00–23:00 in the condominium's zone. */
    private function period(Reservation $reservation): string
    {
        $timezone = Condominium::whereKey($reservation->condominium_id)->value('timezone') ?? 'America/Sao_Paulo';

        // A period that ends on another local day shows the end date too.
        $sameDay = LocalDate::format($reservation->start_time, $timezone, 'Y-m-d')
            === LocalDate::format($reservation->end_time, $timezone, 'Y-m-d');

        return LocalDate::format($reservation->start_time, $timezone, 'd/m/Y, H:i')
            .'–'.LocalDate::format($reservation->end_time, $timezone, $sameDay ? 'H:i' : 'd/m/Y, H:i');
    }
}
