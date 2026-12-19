<?php

namespace App\Http\Services;

use App\Enums\MessageStatus;
use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceEventType;
use App\Enums\OccurrenceStatus;
use App\Http\Enums\EnumRoleUser;
use App\Jobs\SendWhatsAppMessages;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\OutgoingMessage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class OccurrenceService
{
    public function getAllOccurrences(array $filters): LengthAwarePaginator
    {
        $membership = data_get($filters, 'membership');

        $query = Occurrence::query()
            ->with(['unit.block', 'user', 'occurrenceMedias'])
            ->where('condominium_id', $membership->condominium_id);

        if ($status = data_get($filters, 'status')) {
            $query->where('status', $status);
        }

        if ($priority = data_get($filters, 'priority')) {
            $query->where('priority', $priority);
        }

        return $query->orderBy('created_at', 'desc')
            ->paginate((int) data_get($filters, 'per_page', 15));
    }

    /**
     * PATCH from the panel: status, priority and, for compatibility with
     * the current inbox, an answer in admin_response (#39). The answer
     * becomes a public reply, unless it repeats the last one (the inbox
     * sends the previous text back on every save).
     */
    public function updateStatus(Occurrence $occurrence, array $data): Occurrence
    {
        $membership = data_get($data, 'membership');
        $this->authorizeManage($occurrence, $membership);

        $actor = $membership->user_id ? User::find($membership->user_id) : null;
        $nextStatus = OccurrenceStatus::from(data_get($data, 'status'));
        $answer = trim((string) data_get($data, 'admin_response'));

        $reply = DB::transaction(function () use ($occurrence, $data, $actor, $nextStatus, $answer) {
            $this->lock($occurrence);
            $wasClosed = $occurrence->statusEnum() === OccurrenceStatus::CLOSED;

            if ($nextStatus !== $occurrence->statusEnum()) {
                $this->transition($occurrence, $nextStatus, $actor);
            }

            if (array_key_exists('priority', $data)) {
                $occurrence->update(['priority' => $data['priority']]);
            }

            if ($answer !== '' && $answer !== $occurrence->admin_response) {
                $this->assertAcceptsReplies($wasClosed);

                return $this->addPublicReply($occurrence, $answer, $actor);
            }

            return null;
        });

        if ($reply && data_get($data, 'notify_resident')) {
            $this->notifyResident($occurrence, $answer);
        }

        return $occurrence->fresh(['unit.block', 'user', 'occurrenceMedias']);
    }

    /**
     * The only way to change an occurrence's status (#39). Checks the
     * transition against OccurrenceStatus, stamps resolved_at/closed_at and
     * records the change in the timeline. Callers hold the row lock.
     */
    public function transition(Occurrence $occurrence, OccurrenceStatus $next, ?User $actor = null): OccurrenceEvent
    {
        $current = $occurrence->statusEnum();

        if (! $current->canTransitionTo($next)) {
            throw new UnprocessableEntityHttpException(
                "Invalid status transition from \"{$current->value}\" to \"{$next->value}\"."
            );
        }

        $stamps = match ($next) {
            OccurrenceStatus::RESOLVED => ['resolved_at' => now()],
            OccurrenceStatus::CLOSED => ['closed_at' => now()],
            // Reopened: no longer resolved. The timeline keeps the old date.
            OccurrenceStatus::IN_PROGRESS => $current === OccurrenceStatus::RESOLVED ? ['resolved_at' => null] : [],
            default => [],
        };

        $occurrence->update(['status' => $next->value, ...$stamps]);

        return $this->record($occurrence, OccurrenceEventType::STATUS_CHANGED, $actor, payload: [
            'from' => $current->value,
            'to' => $next->value,
            'reopened' => $current === OccurrenceStatus::RESOLVED && $next === OccurrenceStatus::IN_PROGRESS,
        ]);
    }

    /**
     * Timeline of the occurrence, oldest first, internal notes included:
     * only management reaches the panel (#9).
     */
    public function events(Occurrence $occurrence, Membership $membership): Collection
    {
        $this->assertSameCondominium($occurrence, $membership);

        return $occurrence->events()->with('actor')->get();
    }

    /**
     * A public reply or an internal note written in the panel (#39).
     */
    public function addEvent(Occurrence $occurrence, array $data): OccurrenceEvent
    {
        $membership = data_get($data, 'membership');
        $this->authorizeManage($occurrence, $membership);

        $actor = $membership->user_id ? User::find($membership->user_id) : null;
        $type = OccurrenceEventType::from($data['type']);
        $body = trim($data['body']);

        $event = DB::transaction(function () use ($occurrence, $type, $body, $actor) {
            $this->lock($occurrence);

            if ($type === OccurrenceEventType::PUBLIC_REPLY) {
                $this->assertAcceptsReplies($occurrence->statusEnum() === OccurrenceStatus::CLOSED);
            }

            return $type === OccurrenceEventType::PUBLIC_REPLY
                ? $this->addPublicReply($occurrence, $body, $actor)
                : $this->record($occurrence, OccurrenceEventType::INTERNAL_NOTE, $actor, $body);
        });

        if ($type === OccurrenceEventType::PUBLIC_REPLY && data_get($data, 'notify_resident')) {
            $this->notifyResident($occurrence, $body);
        }

        return $event->load('actor');
    }

    /**
     * admin_response/responded_at stay as "last public reply" for the
     * current inbox; first_response_at is written once (response time).
     */
    private function addPublicReply(Occurrence $occurrence, string $body, ?User $actor): OccurrenceEvent
    {
        $now = now();

        $occurrence->update([
            'admin_response' => $body,
            'responded_at' => $now,
            'first_response_at' => $occurrence->first_response_at ?? $now,
        ]);

        return $this->record($occurrence, OccurrenceEventType::PUBLIC_REPLY, $actor, $body);
    }

    /**
     * closed is final: no new public reply (nor a message to the resident).
     * Checked against the status before the request, so closing with a
     * final answer still works. Internal notes stay allowed.
     */
    private function assertAcceptsReplies(bool $closed): void
    {
        if ($closed) {
            throw new UnprocessableEntityHttpException('The occurrence is closed and no longer accepts public replies.');
        }
    }

    private function record(Occurrence $occurrence, OccurrenceEventType $type, ?User $actor, ?string $body = null, array $payload = []): OccurrenceEvent
    {
        return $occurrence->events()->create([
            'condominium_id' => $occurrence->condominium_id,
            'type' => $type,
            'actor_type' => $actor ? OccurrenceActor::SYNDIC : OccurrenceActor::SYSTEM,
            'actor_user_id' => $actor?->id,
            'body' => $body,
            // Left out when empty: [] would be stored as a JSON array.
            ...($payload === [] ? [] : ['payload' => $payload]),
        ]);
    }

    /**
     * Serialises concurrent changes and reloads the row read under the lock.
     */
    private function lock(Occurrence $occurrence): void
    {
        $locked = Occurrence::whereKey($occurrence->id)->lockForUpdate()->firstOrFail();
        $occurrence->setRawAttributes($locked->getAttributes(), true);
    }

    private function assertSameCondominium(Occurrence $occurrence, ?Membership $membership): void
    {
        if (! $membership || $membership->condominium_id !== $occurrence->condominium_id) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }
    }

    /**
     * Writing on an occurrence is for the syndic of its condominium (super
     * admins come in with a syndic membership from CheckMembership).
     */
    private function authorizeManage(Occurrence $occurrence, ?Membership $membership): void
    {
        $this->assertSameCondominium($occurrence, $membership);

        if ($membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }
    }

    /**
     * Send the syndic's answer to the resident (#36), with the protocol and
     * the status in Portuguese. The log starts as queued; without a
     * WhatsApp instance it is failed right away, so the panel never shows a
     * message that was not sent.
     */
    private function notifyResident(Occurrence $occurrence, string $answer): void
    {
        $user = $occurrence->user()->first();

        if (! $user?->phone_number) {
            return;
        }

        $text = "*Ocorrência {$occurrence->protocol}*\nStatus: *{$occurrence->statusEnum()->label()}*\nSíndico: \"{$answer}\"";

        // The JID seen on WhatsApp if known; else the number without "+".
        $to = $user->wa_jid ?? ltrim($user->phone_number, '+');
        $message = OutgoingMessage::logged($occurrence->condominium_id, $user->id, $to, $text);

        $instanceName = WhatsappInstance::where('condominium_id', $occurrence->condominium_id)
            ->value('instance_id');

        if (! $instanceName) {
            MessageLog::whereKey($message->messageLogId)->update([
                'status' => MessageStatus::FAILED,
                'error' => 'Condominium has no WhatsApp instance.',
            ]);

            return;
        }

        SendWhatsAppMessages::dispatch($instanceName, [$message])->onQueue('notifications');
    }
}
