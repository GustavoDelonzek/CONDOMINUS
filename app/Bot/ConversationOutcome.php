<?php

namespace App\Bot;

/**
 * How a bot conversation ended (#48).
 */
enum ConversationOutcome: string
{
    /** The task was done: occurrence or reservation registered, status of a request shown. */
    case COMPLETED = 'completed';

    /** A rule refused the task, e.g. the monthly reservation limit. */
    case REFUSED = 'refused';

    /**
     * The resident gave up: "cancelar", "sair" or "menu" in a flow, or
     * "não" to "anything else?" in a conversation with no task.
     */
    case CANCELLED = 'cancelled';

    /** No message for 30 minutes. */
    case ABANDONED = 'abandoned';

    /**
     * The resident left a task in progress to write to the syndic
     * ("Falar com o síndico", #12). Not a live handoff: the message is
     * registered as an occurrence in a new conversation.
     */
    case HANDOFF = 'handoff';

    /** The bot failed while handling the task. */
    case ERROR = 'error';
}
