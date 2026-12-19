<?php

namespace App\Bot;

/**
 * How a bot conversation ended (#48).
 */
enum ConversationOutcome: string
{
    /** The task was done: occurrence or reservation registered, protocol answered. */
    case COMPLETED = 'completed';

    /** The resident typed "cancelar", "sair" or "menu". */
    case CANCELLED = 'cancelled';

    /** No message for 30 minutes. */
    case ABANDONED = 'abandoned';

    /** The resident asked for a person. */
    case HANDOFF = 'handoff';

    /** The bot failed while handling the task. */
    case ERROR = 'error';
}
