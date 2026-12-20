<?php

namespace App\Bot;

/**
 * Step of a bot conversation (#43), stored in bot_conversations.state.
 */
enum BotState: string
{
    case MENU = 'menu';
    /**
     * First contact (#44): "Você é da unidade X?" before the bot uses any
     * name. Leads to PRIVACY_NOTICE, or ends the conversation on "não".
     */
    case UNIT_CONFIRM = 'unit_confirm';
    /** The privacy notice (#6), until the resident acknowledges it. */
    case PRIVACY_NOTICE = 'privacy_notice';
    case UNIT_CHOICE = 'unit_choice';
    case OCCURRENCE_CATEGORY = 'occurrence_category';
    case OCCURRENCE_DESCRIPTION = 'occurrence_description';
    /** One optional photo, or "pular" (#11). */
    case OCCURRENCE_PHOTO = 'occurrence_photo';
    case OCCURRENCE_CONFIRM = 'occurrence_confirm';
    case RESERVATION_AREA = 'reservation_area';
    /** One of the free dates offered (#41). */
    case RESERVATION_DATE = 'reservation_date';
    /** One of the free periods of the date (#41); the value predates periods. */
    case RESERVATION_TIME = 'reservation_time';
    case RESERVATION_CONFIRM = 'reservation_confirm';
    /**
     * "Meus pedidos" (#28): the resident's latest occurrences and next
     * reservations, numbered; a protocol may be typed instead.
     */
    case MY_REQUESTS = 'my_requests';
    /** One request chosen in "Meus pedidos", with its actions. */
    case MY_REQUESTS_ITEM = 'my_requests_item';
    /** The text added to an occurrence (resident_info). */
    case MY_REQUESTS_INFO = 'my_requests_info';
    /** Confirmation before cancelling a reservation. */
    case MY_REQUESTS_CANCEL = 'my_requests_cancel';
    /**
     * "Consultar protocolo", replaced by MY_REQUESTS (#28). Kept for the
     * conversations saved in it, handled as MY_REQUESTS.
     */
    case PROTOCOL_QUERY = 'protocol_query';
    /** "Falar com o síndico" (#12): the message, then its confirmation. */
    case SYNDIC_MESSAGE = 'syndic_message';
    case SYNDIC_CONFIRM = 'syndic_confirm';
    case ANYTHING_ELSE = 'anything_else';
    /**
     * Rating of the service (#29), opened by the bot when the syndic
     * resolves an occurrence: "Seu problema foi resolvido? 1-Sim 2-Não".
     * Waits 24 hours; anything else is not an answer, and the message
     * goes on as if the question had not been asked.
     */
    case RATING_RESOLVED = 'rating_resolved';
    /** The score, 1 to 5, after "sim". Anything else lets go, as above. */
    case RATING_SCORE = 'rating_score';
    /** Optional comment after a low score, or "pular". */
    case RATING_COMMENT = 'rating_comment';
    /** After "não" (reopened): what is still missing, or "pular". */
    case RATING_REOPEN_REASON = 'rating_reopen_reason';
    /**
     * An announcement of the syndic was sent (#17): "1" confirms the
     * reading and "SAIR" stops the announcements. Opened by the bot, like
     * RATING_RESOLVED; anything else is not an answer and goes on as the
     * first message of a new conversation. Not a task of the evaluation.
     */
    case ANNOUNCEMENT = 'announcement';

    /**
     * Steps that wait for one answer to a question the bot asked on its
     * own: any other message is not an answer, global commands included,
     * and goes on as the first message of a new conversation.
     */
    public function letsGoOfOtherMessages(): bool
    {
        return in_array($this, [self::RATING_RESOLVED, self::RATING_SCORE, self::ANNOUNCEMENT], true);
    }
}
