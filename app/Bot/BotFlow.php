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
    /**
     * "Falar com o síndico" (#12): a message registered as an Atendimento
     * occurrence. The value predates it, when the option was a live handoff.
     */
    case HANDOFF = 'handoff';
}
