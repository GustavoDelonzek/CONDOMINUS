<?php

namespace App\Services\Reservations;

use App\Enums\ReservationStatus;
use App\Jobs\SendWhatsAppMessages;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Reservation;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\OutgoingMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reminder of a reservation on the day before, on WhatsApp (#89). The
 * scheduler runs it every hour (reservations:remind).
 *
 * A confirmed reservation of a resident with a phone is reminded once,
 * when it starts between 20h and 28h ahead, only between 08:00 and 21:00
 * in the condominium's zone. A window that falls entirely in the night is
 * caught by the first run of the morning, while the reservation has not
 * started. Blocks of the syndic (status blocked), canceled and pending
 * reservations are never reminded.
 *
 * Through the reliable sending (#36), on the notifications queue. The
 * message_logs row is not tied to the reservation: reservation_id marks
 * the notice of its status (latestNotification, #16).
 */
class ReservationReminder
{
    /** The reservation starts between these many hours ahead. */
    public const WINDOW_FROM_HOURS = 20;

    public const WINDOW_TO_HOURS = 28;

    /** Local times between which a reminder may be sent (both included). */
    public const SEND_FROM = '08:00';

    public const SEND_UNTIL = '21:00';

    public function __construct(
        private readonly ReservationBookingService $booking,
        private readonly ReservationLifecycleService $lifecycle,
    ) {}

    /** @return int how many reminders were queued */
    public function sendDue(): int
    {
        $sent = 0;

        foreach (Condominium::query()->get(['id', 'timezone']) as $condominium) {
            try {
                $sent += $this->sendDueIn($condominium->id, $condominium->timezone ?? 'America/Sao_Paulo');
            } catch (Throwable $e) {
                // One condominium failing does not hold the others back.
                report($e);
            }
        }

        return $sent;
    }

    /** Whether $now, in $timezone, is between SEND_FROM and SEND_UNTIL. */
    public static function isSendingTime(CarbonImmutable $now, string $timezone): bool
    {
        $time = $now->setTimezone($timezone)->format('H:i');

        return $time >= self::SEND_FROM && $time <= self::SEND_UNTIL;
    }

    private function sendDueIn(string $condominiumId, string $timezone): int
    {
        $now = CarbonImmutable::now();

        if (! self::isSendingTime($now, $timezone)) {
            return 0;
        }

        // The first run after the night also takes the reservations whose
        // whole window fell in it: anything not started yet.
        $catchUp = ! self::isSendingTime($now->subHour(), $timezone);

        $reservations = Reservation::query()
            ->where('condominium_id', $condominiumId)
            ->where('status', ReservationStatus::CONFIRMED->value)
            ->whereNull('reminder_sent_at')
            ->when(
                $catchUp,
                fn ($query) => $query->where('start_time', '>', $now),
                fn ($query) => $query->where('start_time', '>=', $now->addHours(self::WINDOW_FROM_HOURS)),
            )
            ->where('start_time', '<=', $now->addHours(self::WINDOW_TO_HOURS))
            ->whereHas('user', fn ($query) => $query
                ->whereNotNull('phone_number')
                // A resident who left the condominium is not written to.
                ->whereHas('memberships', fn ($query) => $query
                    ->where('condominium_id', $condominiumId)
                    ->where('is_active', true)))
            ->with('user')
            ->orderBy('start_time')
            ->get();

        if ($reservations->isEmpty()) {
            return 0;
        }

        $instanceName = WhatsappInstance::where('condominium_id', $condominiumId)->value('instance_id');

        if (! $instanceName) {
            // Not marked: a later run still reminds, if an instance comes.
            Log::warning('Reservation reminders not sent: condominium has no WhatsApp instance', [
                'condominium_id' => $condominiumId,
                'reservations' => $reservations->count(),
            ]);

            return 0;
        }

        $sent = 0;

        foreach ($reservations as $reservation) {
            try {
                $sent += $this->remind($reservation, $instanceName, $timezone) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    /**
     * Marks the reservation and queues its reminder, in one transaction.
     * The update only matches a confirmed row still without the mark: of
     * two runs at once, the second waits for the first's row lock and then
     * matches nothing.
     */
    private function remind(Reservation $reservation, string $instanceName, string $timezone): bool
    {
        /** @var User $user */
        $user = $reservation->user;
        $text = $this->text($reservation, $user, $timezone);

        return DB::transaction(function () use ($reservation, $user, $instanceName, $text) {
            $claimed = Reservation::whereKey($reservation->id)
                ->where('status', ReservationStatus::CONFIRMED->value)
                ->whereNull('reminder_sent_at')
                ->update(['reminder_sent_at' => now()]);

            if ($claimed === 0) {
                return false;
            }

            // The JID seen on WhatsApp if known; else the number without "+".
            $to = $user->wa_jid ?? ltrim((string) $user->phone_number, '+');
            $message = OutgoingMessage::logged($reservation->condominium_id, $user->id, $to, $text);

            SendWhatsAppMessages::dispatch($instanceName, [$message])
                ->onQueue('notifications')
                ->afterCommit();

            return true;
        });
    }

    /**
     * *Lembrete: RS-17* — Salão de Festas
     * Amanhã (25/12), 18:00–23:00.
     * Se não puder ir, cancele até 23/12 às 18:00: envie *menu* e escolha *Meus Pedidos*.
     *
     * The option is named, not numbered: "Meus Pedidos" is 3 in the
     * resident menu and 2 in the porter one (#90).
     *
     * The cancellation line follows the real rule of the area
     * (ReservationLifecycleService::assertCancelableByResident): past the
     * deadline, cancelling is not offered.
     */
    public function text(Reservation $reservation, User $resident, string $timezone): string
    {
        $area = CommonArea::withTrashed()->find($reservation->common_area_id);
        $now = CarbonImmutable::now()->setTimezone($timezone);
        $start = CarbonImmutable::parse($reservation->start_time)->setTimezone($timezone);
        $end = CarbonImmutable::parse($reservation->end_time)->setTimezone($timezone);

        $day = match ($start->toDateString()) {
            $now->toDateString() => 'Hoje ('.$start->format('d/m').')',
            $now->addDay()->toDateString() => 'Amanhã ('.$start->format('d/m').')',
            default => 'Dia '.$start->format('d/m'),
        };
        // A period that ends on another local day shows the end date too.
        $until = $end->toDateString() === $start->toDateString()
            ? $end->format('H:i')
            : $end->format('H:i').' ('.$end->format('d/m').')';

        $lines = [
            "*Lembrete: {$reservation->protocol}*".($area ? " — {$area->name}" : ''),
            "{$day}, {$start->format('H:i')}–{$until}.",
        ];

        $hours = $area ? $this->booking->rules($area)->cancelUntilHours : 0;

        try {
            $this->lifecycle->assertCancelableByResident($reservation, $resident);

            $deadline = $start->subHours($hours);
            $cancelBy = $hours > 0
                ? 'até '.$deadline->format('d/m').' às '.$deadline->format('H:i')
                : 'antes do início';
            $lines[] = "Se não puder ir, cancele {$cancelBy}: envie *menu* e escolha *Meus Pedidos*.";
        } catch (BookingRuleViolation) {
            $lines[] = $hours > 0
                ? "O prazo para cancelar pelo WhatsApp (até {$hours}h antes) já passou. Se não puder ir, avise o síndico."
                : 'Se não puder ir, avise o síndico.';
        }

        return implode("\n", $lines);
    }
}
