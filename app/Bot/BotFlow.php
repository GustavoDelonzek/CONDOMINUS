<?php

namespace App\Bot;

/**
 * Task the resident chose from the menu (#48). Null while still in it.
 */
enum BotFlow: string
{
    case OCCURRENCE = 'occurrence';
    case RESERVATION = 'reservation';
    case PROTOCOL = 'protocol';
    case HANDOFF = 'handoff';
}
