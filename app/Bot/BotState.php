<?php

namespace App\Bot;

/**
 * Step of a bot conversation (#43), stored in bot_conversations.state.
 */
enum BotState: string
{
    case MENU = 'menu';
    case UNIT_CHOICE = 'unit_choice';
    case OCCURRENCE_CATEGORY = 'occurrence_category';
    case OCCURRENCE_DESCRIPTION = 'occurrence_description';
    /** Ready for the photo of #11; not in the flow yet. */
    case OCCURRENCE_PHOTO = 'occurrence_photo';
    case OCCURRENCE_CONFIRM = 'occurrence_confirm';
    case RESERVATION_AREA = 'reservation_area';
    case RESERVATION_DATE = 'reservation_date';
    case RESERVATION_TIME = 'reservation_time';
    case PROTOCOL_QUERY = 'protocol_query';
    /** "Falar com o síndico" (#12): the message, then its confirmation. */
    case SYNDIC_MESSAGE = 'syndic_message';
    case SYNDIC_CONFIRM = 'syndic_confirm';
    case ANYTHING_ELSE = 'anything_else';
}
