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
    /** One optional photo, or "pular" (#11). */
    case OCCURRENCE_PHOTO = 'occurrence_photo';
    case OCCURRENCE_CONFIRM = 'occurrence_confirm';
    case RESERVATION_AREA = 'reservation_area';
    /** One of the free dates offered (#41). */
    case RESERVATION_DATE = 'reservation_date';
    /** One of the free periods of the date (#41); the value predates periods. */
    case RESERVATION_TIME = 'reservation_time';
    case RESERVATION_CONFIRM = 'reservation_confirm';
    case PROTOCOL_QUERY = 'protocol_query';
    /** "Falar com o síndico" (#12): the message, then its confirmation. */
    case SYNDIC_MESSAGE = 'syndic_message';
    case SYNDIC_CONFIRM = 'syndic_confirm';
    case ANYTHING_ELSE = 'anything_else';
}
