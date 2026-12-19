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
}
