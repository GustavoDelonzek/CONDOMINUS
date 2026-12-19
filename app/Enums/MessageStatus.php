<?php

namespace App\Enums;

/**
 * Delivery state of a message_logs row (#36).
 */
enum MessageStatus: string
{
    /** Outbound, waiting for the sending job. */
    case QUEUED = 'queued';

    /** Outbound, accepted by the provider. */
    case SENT = 'sent';

    /** Outbound, given up after the retries (see message_logs.error). */
    case FAILED = 'failed';

    /** Inbound, received from the resident. */
    case RECEIVED = 'received';
}
