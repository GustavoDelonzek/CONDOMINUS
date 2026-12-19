<?php

namespace App\Bot;

/**
 * Step of a bot conversation (#43), stored in bot_conversations.state.
 */
enum BotState: string
{
    case MENU = 'menu';
    case UNIT_CHOICE = 'unit_choice';
    case OCCURRENCE_TITLE = 'occurrence_title';
    case OCCURRENCE_DESCRIPTION = 'occurrence_description';
    case OCCURRENCE_PHOTO = 'occurrence_photo';
    case RESERVATION_AREA = 'reservation_area';
    case RESERVATION_DATE = 'reservation_date';
    case RESERVATION_TIME = 'reservation_time';
    case PROTOCOL_QUERY = 'protocol_query';
    case ANYTHING_ELSE = 'anything_else';
}
