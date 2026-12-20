<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Transition;
use App\Enums\MessageStatus;
use App\Models\AnnouncementRecipient;
use App\Models\BotConversation;
use App\Services\Announcements\AnnouncementConfirmation;

/**
 * The answer to an announcement of the syndic (#17); see
 * AnnouncementConfirmation, which opens ANNOUNCEMENT before it is sent.
 *
 * "1" confirms the reading; "SAIR" (or "PARAR", which also works at any
 * time as a global command) stops the announcements of the condominium. Anything else (a greeting, a menu word, a photo)
 * lets go of the conversation and is handled as the first message of a
 * new one. "sair" is a global command elsewhere (back to the menu): here
 * the state reads it first.
 *
 * Data: recipient_id, looked up among the person's own.
 */
class AnnouncementHandler implements StateHandler
{
    private const CONFIRM = ['1'];

    private const OPT_OUT = ['sair', 'parar'];

    public function __construct(private readonly AnnouncementConfirmation $confirmation) {}

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $recipient = $this->recipient($conversation);

        // The announcement never arrived (the reliable sending gave up):
        // a "1" now is a menu option, not a confirmation.
        if (! $recipient || ! $input->isText() || $recipient->messageLog?->getAttribute('status') === MessageStatus::FAILED) {
            return Transition::letGo();
        }

        // "1." or "Sair!" is still the answer.
        $answer = rtrim($input->normalized(), '!.?,;: ');

        if (in_array($answer, self::CONFIRM, true)) {
            $this->confirmation->confirm($recipient);

            return Transition::reply(AnnouncementConfirmation::CONFIRMED)->end(ConversationOutcome::COMPLETED);
        }

        if (in_array($answer, self::OPT_OUT, true)) {
            $this->confirmation->optOut($conversation->condominium_id, $conversation->user_id);

            return Transition::reply(AnnouncementConfirmation::OPTED_OUT)->end(ConversationOutcome::COMPLETED);
        }

        return Transition::letGo();
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return null;
    }

    private function recipient(BotConversation $conversation): ?AnnouncementRecipient
    {
        $id = $conversation->data['recipient_id'] ?? null;

        return $id === null ? null : AnnouncementRecipient::query()
            ->whereKey($id)
            ->where('user_id', $conversation->user_id)
            ->whereHas('announcement', fn ($query) => $query->where('condominium_id', $conversation->condominium_id))
            ->first();
    }
}
