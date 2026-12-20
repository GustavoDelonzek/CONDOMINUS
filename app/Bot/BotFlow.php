<?php

namespace App\Bot;

/**
 * Task the resident chose from the menu (#48). Null while still in it.
 */
enum BotFlow: string
{
    case OCCURRENCE = 'occurrence';
    case RESERVATION = 'reservation';
    /** "Consultar protocolo", before "Meus pedidos" replaced it (#28): old rows only. */
    case PROTOCOL = 'protocol';
    /** "Meus pedidos" (#28): looking up, adding information, cancelling a reservation. */
    case MY_REQUESTS = 'my_requests';
    /**
     * "Falar com o síndico" (#12): a message registered as an Atendimento
     * occurrence. The value predates it, when the option was a live handoff.
     */
    case HANDOFF = 'handoff';
    /**
     * Rating of the service after an occurrence is resolved (#29): the
     * resident answered the bot's question. Started by the bot, not from
     * the menu: kept apart from the tasks of the evaluation.
     */
    case RATING = 'rating';
}
