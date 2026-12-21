<?php

namespace App\Http\Services;

use App\Enums\MessageStatus;
use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceCategory;
use App\Enums\OccurrenceCloseReason;
use App\Enums\OccurrenceEventType;
use App\Enums\OccurrenceStatus;
use App\Exceptions\ApiErrorCode;
use App\Exceptions\CodedUnprocessableEntityHttpException;
use App\Http\Enums\EnumRoleUser;
use App\Jobs\SendOccurrenceNotification;
use App\Jobs\SendWhatsAppMessages;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\OccurrenceMedia;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Occurrences\OccurrenceRating;
use App\Services\WhatsApp\OutgoingMessage;
use App\Support\ListingFilters;
use App\Support\ProtocolNumber;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class OccurrenceService
{
    /** Characters of the description repeated in the message to the syndic. */
    private const SYNDIC_EXCERPT = 200;

    /** Failure reason of a notice with no one to send it to: no channel (#95). */
    public const NO_RECIPIENT = 'no_recipient';

    public function __construct(private readonly OccurrenceRating $rating) {}

    public function getAllOccurrences(array $filters): LengthAwarePaginator
    {
        $query = $this->filteredQuery($filters)
            ->with($this->relations(data_get($filters, 'membership')->condominium_id));

        if ($status = data_get($filters, 'status')) {
            $query->where('status', $status);
        }

        // "Ordenação por idade": newest first by default, oldest first to
        // work the queue. The number breaks ties for a stable pagination.
        $direction = data_get($filters, 'sort') === 'oldest' ? 'asc' : 'desc';

        return $query->orderBy('created_at', $direction)
            ->orderBy('number', $direction)
            ->paginate((int) data_get($filters, 'per_page', 15));
    }

    /**
     * Occurrences per status for the inbox tabs (#53): every filter but
     * the status itself, so each tab shows what it would list.
     *
     * @return array<string, int>
     */
    public function countsByStatus(array $filters): array
    {
        return ListingFilters::countsByStatus(
            $this->filteredQuery($filters),
            array_map(fn (OccurrenceStatus $status) => $status->value, OccurrenceStatus::cases()),
        );
    }

    /**
     * The condominium of the session and the filters of the listing,
     * except status and order (#53).
     */
    private function filteredQuery(array $filters): Builder
    {
        $condominiumId = data_get($filters, 'membership')->condominium_id;

        $query = Occurrence::query()->where('condominium_id', $condominiumId);

        foreach (['category', 'priority', 'unit_id'] as $field) {
            if ($value = data_get($filters, $field)) {
                $query->where($field, $value);
            }
        }

        ListingFilters::period($query, 'created_at', $condominiumId, data_get($filters, 'date_from'), data_get($filters, 'date_to'));

        if (($search = trim((string) data_get($filters, 'search'))) !== '') {
            $number = ListingFilters::protocolNumber($search, ProtocolNumber::OCCURRENCE);
            $like = ListingFilters::contains($search);

            $query->where(function (Builder $query) use ($number, $like) {
                $query->where('title', 'ilike', $like)
                    ->orWhere('description', 'ilike', $like);

                if ($number !== null) {
                    $query->orWhere('number', $number);
                }
            });
        }

        return $query;
    }

    /**
     * PATCH from the panel: status, priority and an optional answer in
     * admin_response (#39). A non-empty answer always becomes a public reply:
     * the inbox (FRONTEND #9) only sends text the syndic typed in this save.
     */
    public function updateStatus(Occurrence $occurrence, array $data): Occurrence
    {
        $membership = data_get($data, 'membership');
        $this->authorizeManage($membership);

        $actor = $membership->user_id ? User::find($membership->user_id) : null;
        $nextStatus = OccurrenceStatus::from(data_get($data, 'status'));
        $answer = trim((string) data_get($data, 'admin_response'));
        $closeReason = OccurrenceCloseReason::tryFrom((string) data_get($data, 'close_reason'));
        $closeNote = data_get($data, 'close_reason_note');

        [$statusEvent, $reply] = DB::transaction(function () use ($occurrence, $data, $actor, $nextStatus, $answer, $closeReason, $closeNote) {
            $this->lock($occurrence);
            $wasClosed = $occurrence->statusEnum() === OccurrenceStatus::CLOSED;

            $statusEvent = $nextStatus !== $occurrence->statusEnum()
                ? $this->transition($occurrence, $nextStatus, $actor, $closeReason, $closeNote)
                : null;

            if (array_key_exists('priority', $data)) {
                $occurrence->update(['priority' => $data['priority']]);
            }

            $reply = null;

            if ($answer !== '') {
                $this->assertAcceptsReplies($wasClosed);
                $reply = $this->addPublicReply($occurrence, $answer, $actor, countsNow: ! $this->wantsNotification($data));
            }

            return [$statusEvent, $reply];
        });

        // Status change and answer of the same save: one message (#16).
        if (($statusEvent || $reply) && $this->wantsNotification($data)) {
            $this->notifyResident($occurrence, array_values(array_filter([$statusEvent, $reply])), $reply?->body);
        }

        return $occurrence->fresh($this->relations($occurrence->condominium_id));
    }

    /** Loaded for OccurrenceResource; the user's links give the name this condominium uses (#80). */
    private function relations(string $condominiumId): array
    {
        return ['unit.block', 'occurrenceMedias', ...User::withMembershipsIn($condominiumId)];
    }

    /**
     * The only way to change an occurrence's status (#39). Checks the
     * transition against OccurrenceStatus, stamps resolved_at/closed_at and
     * records the change in the timeline. Callers hold the row lock.
     *
     * A direct close (#74) needs $reason, and "other" a $note too; both go
     * into the event's payload. On other transitions they are ignored.
     *
     * @throws ValidationException a direct close without its reason
     */
    public function transition(Occurrence $occurrence, OccurrenceStatus $next, ?User $actor = null, ?OccurrenceCloseReason $reason = null, ?string $note = null, ?OccurrenceActor $actorType = null): OccurrenceEvent
    {
        $current = $occurrence->statusEnum();

        if (! $current->canTransitionTo($next)) {
            throw new CodedUnprocessableEntityHttpException(
                ApiErrorCode::INVALID_STATUS_TRANSITION,
                "Invalid status transition from \"{$current->value}\" to \"{$next->value}\"."
            );
        }

        $closing = [];

        if ($current->requiresReasonTo($next)) {
            $note = ($note = trim((string) $note)) === '' ? null : $note;

            if ($reason === null) {
                throw ValidationException::withMessages(['close_reason' => 'Informe o motivo do encerramento.']);
            }

            if ($reason->requiresNote() && $note === null) {
                throw ValidationException::withMessages(['close_reason_note' => 'Descreva o motivo.']);
            }

            $closing = ['reason' => $reason->value, ...($note === null ? [] : ['reason_note' => $note])];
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
            ...$closing,
        ], actorType: $actorType);
    }

    /**
     * Timeline of the occurrence, oldest first, internal notes included:
     * only management reaches the panel (#9).
     */
    public function events(Occurrence $occurrence): Collection
    {
        return $occurrence->events()->with('actor')->get();
    }

    /**
     * A public reply or an internal note written in the panel (#39).
     */
    public function addEvent(Occurrence $occurrence, array $data): OccurrenceEvent
    {
        $membership = data_get($data, 'membership');
        $this->authorizeManage($membership);

        $actor = $membership->user_id ? User::find($membership->user_id) : null;
        $type = OccurrenceEventType::from($data['type']);
        $body = trim($data['body']);

        $notify = $this->wantsNotification($data);

        $event = DB::transaction(function () use ($occurrence, $type, $body, $actor, $notify) {
            $this->lock($occurrence);

            if ($type === OccurrenceEventType::PUBLIC_REPLY) {
                $this->assertAcceptsReplies($occurrence->statusEnum() === OccurrenceStatus::CLOSED);
            }

            return $type === OccurrenceEventType::PUBLIC_REPLY
                ? $this->addPublicReply($occurrence, $body, $actor, countsNow: ! $notify)
                : $this->record($occurrence, OccurrenceEventType::INTERNAL_NOTE, $actor, $body);
        });

        if ($type === OccurrenceEventType::PUBLIC_REPLY && $notify) {
            $this->notifyResident($occurrence, [$event], $body);
        }

        return $event->load('actor');
    }

    /**
     * Information the resident adds from "Meus pedidos" in the bot (#28):
     * a resident_info event, credited to the resident. closed is final, as
     * for public replies; any other status takes it, a resolved one too
     * ("ainda está vazando").
     *
     * @throws UnprocessableEntityHttpException the occurrence is closed
     */
    public function addResidentInfo(Occurrence $occurrence, string $body): OccurrenceEvent
    {
        return DB::transaction(function () use ($occurrence, $body) {
            $this->lock($occurrence);

            if ($occurrence->statusEnum() === OccurrenceStatus::CLOSED) {
                throw new CodedUnprocessableEntityHttpException(ApiErrorCode::OCCURRENCE_CLOSED, 'The occurrence is closed and no longer accepts information.');
            }

            return $occurrence->events()->create([
                'condominium_id' => $occurrence->condominium_id,
                'type' => OccurrenceEventType::RESIDENT_INFO,
                'actor_type' => OccurrenceActor::RESIDENT,
                'actor_user_id' => $occurrence->user_id,
                'body' => trim($body),
            ]);
        });
    }

    /**
     * The resident answered "não" to "Seu problema foi resolvido?" (#29):
     * a resolved occurrence goes back to in_progress, credited to the
     * resident, and the answer is kept. Returns the status_changed event,
     * or null when it was no longer resolved (the syndic moved it in the
     * meantime): only the answer is kept then.
     */
    public function reopenByResident(Occurrence $occurrence): ?OccurrenceEvent
    {
        return DB::transaction(function () use ($occurrence) {
            $this->lock($occurrence);
            $occurrence->forceFill(['resolution_confirmed' => false])->save();

            if ($occurrence->statusEnum() !== OccurrenceStatus::RESOLVED) {
                return null;
            }

            $resident = User::find($occurrence->user_id);

            return $this->transition($occurrence, OccurrenceStatus::IN_PROGRESS, $resident, actorType: OccurrenceActor::RESIDENT);
        });
    }

    /**
     * A photo the resident sent, already stored on the private disk (#11),
     * and its attachment_added event, credited to the resident. The
     * caption, if any, is the event's text.
     */
    public function attachMedia(Occurrence $occurrence, string $path, string $mimeType, int $size, ?string $providerMessageId, ?string $caption = null): OccurrenceMedia
    {
        return DB::transaction(function () use ($occurrence, $path, $mimeType, $size, $providerMessageId, $caption) {
            $media = $occurrence->occurrenceMedias()->create([
                'path' => $path,
                'media_type' => 'image',
                'mime_type' => $mimeType,
                'size_bytes' => $size,
                'provider_message_id' => $providerMessageId,
                'uploaded_at' => now(),
            ]);

            $caption = trim((string) $caption);

            $occurrence->events()->create([
                'condominium_id' => $occurrence->condominium_id,
                'type' => OccurrenceEventType::ATTACHMENT_ADDED,
                'actor_type' => OccurrenceActor::RESIDENT,
                'actor_user_id' => $occurrence->user_id,
                'body' => $caption === '' ? null : $caption,
                'payload' => [
                    'media_id' => $media->id,
                    'media_type' => 'image',
                    'mime_type' => $mimeType,
                    'size_bytes' => $size,
                ],
            ]);

            return $media;
        });
    }

    /**
     * A note the system writes in the timeline for the management (#69):
     * an internal_note with no user, never shown to the resident. The
     * payload says what it is about, for whoever reads the data later.
     */
    public function addSystemNote(Occurrence $occurrence, string $body, array $payload = []): OccurrenceEvent
    {
        return $this->record($occurrence, OccurrenceEventType::INTERNAL_NOTE, null, $body, $payload, OccurrenceActor::SYSTEM);
    }

    /**
     * A file of the occurrence, for the panel: looked up among this
     * occurrence's files only (404 for any other id). The occurrence is of
     * the panel's condominium (route binding, #45).
     */
    public function media(Occurrence $occurrence, string $mediaId): OccurrenceMedia
    {
        $media = Str::isUuid($mediaId) ? $occurrence->occurrenceMedias()->find($mediaId) : null;

        return $media ?? throw new NotFoundHttpException('Media not found.');
    }

    /**
     * The reply goes into the timeline at once. It only counts as an answer
     * (admin_response/responded_at = last answer, first_response_at written
     * once, for the response time) when the resident gets it (#95): see
     * countReply(). With the notice switched off there is nothing to wait
     * for, so $countsNow counts it right away.
     */
    private function addPublicReply(Occurrence $occurrence, string $body, ?User $actor, bool $countsNow): OccurrenceEvent
    {
        $reply = $this->record($occurrence, OccurrenceEventType::PUBLIC_REPLY, $actor, $body);

        if ($countsNow) {
            $this->countReply($occurrence, $reply, $reply->created_at);
        }

        return $reply;
    }

    /**
     * A public reply becomes the occurrence's answer (#95): when the
     * message to the resident was accepted by WhatsApp, when there is no
     * one to send it to (no_recipient: no channel, nothing to wait for) or
     * when the syndic chose not to send it. A reply whose message failed
     * leaves the occurrence awaiting an answer: unanswered counters,
     * "Sem resposta" filter, deadline and response-time report.
     *
     * first_response_at keeps the first time it counted; responded_at and
     * admin_response follow the reply that counted last.
     */
    private function countReply(Occurrence $occurrence, OccurrenceEvent $reply, DateTimeInterface $at): void
    {
        $occurrence->update([
            'first_response_at' => $occurrence->first_response_at ?? $at,
            'admin_response' => $reply->body,
            'responded_at' => $at,
        ]);
    }

    /**
     * closed is final: no new public reply (nor a message to the resident).
     * Checked against the status before the request, so closing with a
     * final answer still works. Internal notes stay allowed.
     */
    private function assertAcceptsReplies(bool $closed): void
    {
        if ($closed) {
            throw new CodedUnprocessableEntityHttpException(ApiErrorCode::OCCURRENCE_CLOSED, 'The occurrence is closed and no longer accepts public replies.');
        }
    }

    private function record(Occurrence $occurrence, OccurrenceEventType $type, ?User $actor, ?string $body = null, array $payload = [], ?OccurrenceActor $actorType = null): OccurrenceEvent
    {
        return $occurrence->events()->create([
            'condominium_id' => $occurrence->condominium_id,
            'type' => $type,
            'actor_type' => $actorType ?? ($actor ? OccurrenceActor::SYNDIC : OccurrenceActor::SYSTEM),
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
        // withTrashed: the outcome of a notice still lands on a deleted occurrence.
        $locked = Occurrence::withTrashed()->whereKey($occurrence->id)->lockForUpdate()->firstOrFail();
        $occurrence->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Writing on an occurrence is for the syndic of its condominium (super
     * admins come in with a syndic membership from CheckMembership). The
     * occurrence is of the panel's condominium (route binding, #45).
     */
    private function authorizeManage(?Membership $membership): void
    {
        if (! $membership || $membership->role !== EnumRoleUser::SYNDIC->value) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }
    }

    /**
     * Records in the timeline whether the resident was told about
     * the events in $triggerIds (#16). Called by SendOccurrenceNotification once the
     * provider answers, or right away when there is nothing to send with.
     *
     * A failure keeps only its code in the timeline (no_recipient,
     * no_instance, send_failed): the error itself, which may be an
     * exception's text, goes to the log only (#70).
     *
     * @param  list<string>  $triggerIds  events the message was about
     */
    public function recordNotification(Occurrence $occurrence, bool $sent, array $triggerIds, ?string $messageLogId = null, ?string $reason = null, ?string $error = null): OccurrenceEvent
    {
        if (! $sent) {
            Log::warning('Resident not told of an occurrence update', [
                'occurrence_id' => $occurrence->id,
                'message_log_id' => $messageLogId,
                'reason' => $reason,
                'error' => $error,
            ]);
        }

        return DB::transaction(function () use ($occurrence, $sent, $triggerIds, $messageLogId, $reason) {
            $this->lock($occurrence);

            $event = $this->record(
                $occurrence,
                $sent ? OccurrenceEventType::NOTIFICATION_SENT : OccurrenceEventType::NOTIFICATION_FAILED,
                null,
                payload: array_filter([
                    'events' => $triggerIds,
                    'message_log_id' => $messageLogId,
                    'reason' => $reason,
                ], fn ($value) => $value !== null),
            );

            // The answer counts now, at the time it was accepted (#95).
            $replyIds = array_values(array_filter($triggerIds, fn ($id) => Str::isUuid($id)));

            if (($sent || $reason === self::NO_RECIPIENT) && $replyIds !== []) {
                $replies = OccurrenceEvent::query()
                    ->where('occurrence_id', $occurrence->id)
                    ->whereKey($replyIds)
                    ->where('type', OccurrenceEventType::PUBLIC_REPLY)
                    ->get();

                foreach ($replies as $reply) {
                    $this->countReply($occurrence, $reply, $event->created_at);
                }
            }

            return $event;
        });
    }

    /**
     * The resident is told by default (#16); the panel can opt out per save
     * with notify_resident=false. A null value keeps the default.
     */
    private function wantsNotification(array $data): bool
    {
        return (bool) (data_get($data, 'notify_resident') ?? true);
    }

    /**
     * Tell the resident about a status change and/or a public reply (#16):
     * protocol, status in Portuguese and the syndic's text, in one message.
     * Goes through the reliable sending (#36); the result lands in the
     * timeline as notification_sent or notification_failed.
     *
     * @param  list<OccurrenceEvent>  $triggers
     */
    private function notifyResident(Occurrence $occurrence, array $triggers, ?string $answer): void
    {
        $triggerIds = array_map(fn (OccurrenceEvent $event) => $event->id, $triggers);
        $user = $occurrence->user()->first();

        if (! $user?->phone_number) {
            $this->recordNotification($occurrence, false, $triggerIds, reason: self::NO_RECIPIENT, error: 'Resident not found or without a phone number.');

            return;
        }

        $reopened = collect($triggers)->contains(fn (OccurrenceEvent $event) => data_get($event->payload, 'reopened') === true);
        $text = self::notificationText($occurrence, $answer, $reopened);

        // Just resolved: once the notice is out, a second message asks whether
        // it was (#29), only if the bot is then waiting for the answer.
        $resolved = collect($triggers)->contains(fn (OccurrenceEvent $event) => data_get($event->payload, 'to') === OccurrenceStatus::RESOLVED->value);
        $asksRating = $resolved && $this->rating->canAsk($occurrence);

        // The JID seen on WhatsApp if known; else the number without "+".
        $to = $user->wa_jid ?? ltrim($user->phone_number, '+');
        $message = OutgoingMessage::logged($occurrence->condominium_id, $user->id, $to, $text);

        $instanceName = WhatsappInstance::where('condominium_id', $occurrence->condominium_id)
            ->value('instance_id');

        if (! $instanceName) {
            $error = 'Condominium has no WhatsApp instance.';
            MessageLog::whereKey($message->messageLogId)->update([
                'status' => MessageStatus::FAILED,
                'error' => $error,
            ]);
            $this->recordNotification($occurrence, false, $triggerIds, $message->messageLogId, 'no_instance', $error);

            return;
        }

        SendOccurrenceNotification::dispatch($instanceName, $message, $occurrence->id, $triggerIds, $asksRating)
            ->onQueue('notifications');
    }

    /**
     * Tell the condominium's syndics on WhatsApp of a new occurrence,
     * "Falar com o síndico" (category Atendimento) included (#51): every
     * active syndic membership with a phone and the notice on. Goes through
     * the reliable sending (#36), once the caller's transaction commits.
     * With no one to tell, or no WhatsApp instance, it is logged and the
     * occurrence stays registered: the syndic still sees it in the panel.
     *
     * $text replaces the "new occurrence" message, e.g. for information
     * the resident added (#28).
     *
     * Returns how many syndics the message was queued for.
     */
    public function notifySyndics(Occurrence $occurrence, ?string $text = null): int
    {
        // The author is not told of their own occurrence (a syndic who is also a resident).
        $syndics = User::whereNotNull('phone_number')
            ->whereKeyNot($occurrence->user_id)
            ->whereHas('memberships', fn ($query) => $query
                ->where('condominium_id', $occurrence->condominium_id)
                ->where('role', EnumRoleUser::SYNDIC->value)
                ->where('is_active', true)
                ->where('notify_new_occurrences', true))
            ->get();

        if ($syndics->isEmpty()) {
            Log::warning('No syndic to tell of a new occurrence', [
                'occurrence_id' => $occurrence->id,
                'condominium_id' => $occurrence->condominium_id,
            ]);

            return 0;
        }

        $instanceName = WhatsappInstance::where('condominium_id', $occurrence->condominium_id)
            ->value('instance_id');

        if (! $instanceName) {
            Log::warning('Syndic not told of a new occurrence: condominium has no WhatsApp instance', [
                'occurrence_id' => $occurrence->id,
                'condominium_id' => $occurrence->condominium_id,
            ]);

            return 0;
        }

        $text ??= self::syndicNotificationText($occurrence);

        foreach ($syndics as $syndic) {
            $to = $syndic->wa_jid ?? ltrim($syndic->phone_number, '+');
            $message = OutgoingMessage::logged($occurrence->condominium_id, $syndic->id, $to, $text);

            // One job per syndic: a number that fails does not hold the others back.
            SendWhatsAppMessages::dispatch($instanceName, [$message])
                ->onQueue('notifications')
                ->afterCommit();
        }

        return $syndics->count();
    }

    /**
     * *Nova ocorrência OC-42*
     * Assunto: Vazamento
     * Unidade: Bloco A - 101
     * "Água pingando no teto da garagem"
     *
     * Responda pelo painel.
     */
    public static function syndicNotificationText(Occurrence $occurrence): string
    {
        $heading = $occurrence->category === OccurrenceCategory::SERVICE
            ? 'Nova mensagem ao síndico'
            : 'Nova ocorrência';

        return self::syndicText($heading, $occurrence, (string) $occurrence->description);
    }

    /**
     * *Nova informação na ocorrência OC-42*
     * Assunto: Vazamento
     * Unidade: Bloco A - 101
     * "Continua pingando, agora na vaga 12"
     *
     * Responda pelo painel.
     */
    public static function residentInfoText(Occurrence $occurrence, string $info): string
    {
        return self::syndicText('Nova informação na ocorrência', $occurrence, $info);
    }

    /**
     * *Ocorrência reaberta pelo morador OC-42*
     * Assunto: Vazamento
     * Unidade: Bloco A - 101
     * O morador respondeu que o problema não foi resolvido.
     *
     * Responda pelo painel.
     */
    public static function reopenedByResidentText(Occurrence $occurrence): string
    {
        // With no unit it was the porter's (#90): neutral wording.
        return $occurrence->unit_id === null
            ? self::syndicText('Ocorrência reaberta', $occurrence, 'Quem registrou respondeu que o problema não foi resolvido.', quote: false)
            : self::syndicText('Ocorrência reaberta pelo morador', $occurrence, 'O morador respondeu que o problema não foi resolvido.', quote: false);
    }

    /** $body is the resident's text, quoted; or, with $quote false, a line of the bot's. */
    private static function syndicText(string $heading, Occurrence $occurrence, string $body, bool $quote = true): string
    {
        $excerpt = Str::limit(Str::squish($body), self::SYNDIC_EXCERPT, '…');

        if ($occurrence->unit_id !== null) {
            $occurrence->loadMissing('unit.block');
        }

        return implode("\n", [
            "*{$heading} {$occurrence->protocol}*",
            "Assunto: {$occurrence->category->label()}",
            // A porter's occurrence has no unit (#90): where it comes from instead.
            ($occurrence->unit_id === null ? 'Local: ' : 'Unidade: ').$occurrence->locationLabel(),
            $quote ? "\"{$excerpt}\"" : $body,
            '',
            'Responda pelo painel.',
        ]);
    }

    /**
     * *Ocorrência OC-42* — Vazamento: água no teto
     * Status: *Em andamento* (reaberta)
     * Síndico: "O encanador vem amanhã às 9h."
     */
    public static function notificationText(Occurrence $occurrence, ?string $answer, bool $reopened = false): string
    {
        $lines = [
            "*Ocorrência {$occurrence->protocol}*".($occurrence->title ? " — {$occurrence->title}" : ''),
            "Status: *{$occurrence->statusEnum()->label()}*".($reopened ? ' (reaberta)' : ''),
        ];

        if ($answer !== null && $answer !== '') {
            $lines[] = "Síndico: \"{$answer}\"";
        }

        return implode("\n", $lines);
    }
}
