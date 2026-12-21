<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Data fix for #95: before it, a public reply counted as the answer
     * (first_response_at, responded_at, admin_response) as soon as it was
     * written, even when its WhatsApp message then failed. Recomputes the
     * three columns, from the timeline, of the occurrences that have such a
     * reply, with the rule of OccurrenceService::countReply():
     *
     * - a reply counts at the first notification_sent that carried it;
     * - one never sent (notice switched off, backfilled answers) or with no
     *   one to send it to (no_recipient) counts when it was written;
     * - one whose only outcome is another failure does not count.
     *
     * Only occurrences with a failed reply are touched, and the result
     * depends on the timeline only (append-only): running it again changes
     * nothing. Nothing to undo: down() keeps the corrected values.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            WITH reply AS (
                SELECT r.occurrence_id, r.body, r.seq, r.created_at,
                       (SELECT min(n.created_at) FROM occurrence_events n
                         WHERE n.occurrence_id = r.occurrence_id
                           AND n.type = 'notification_sent'
                           AND n.payload->'events' @> jsonb_build_array(r.id::text)) AS sent_at,
                       EXISTS (SELECT 1 FROM occurrence_events n
                         WHERE n.occurrence_id = r.occurrence_id
                           AND n.type = 'notification_failed'
                           AND COALESCE(n.payload->>'reason', '') <> 'no_recipient'
                           AND n.payload->'events' @> jsonb_build_array(r.id::text)) AS failed
                FROM occurrence_events r
                WHERE r.type = 'public_reply'
            ),
            counted AS (
                SELECT occurrence_id, body, seq, failed AND sent_at IS NULL AS lost,
                       CASE WHEN sent_at IS NOT NULL THEN sent_at
                            WHEN failed THEN NULL
                            ELSE created_at END AS counted_at
                FROM reply
            ),
            answer AS (
                SELECT occurrence_id,
                       min(counted_at) AS first_at,
                       max(counted_at) AS last_at,
                       (array_agg(body ORDER BY counted_at DESC, seq DESC) FILTER (WHERE counted_at IS NOT NULL))[1] AS last_body
                FROM counted
                GROUP BY occurrence_id
                HAVING bool_or(lost)
            )
            UPDATE occurrences o
            SET first_response_at = a.first_at,
                responded_at = a.last_at,
                admin_response = a.last_body
            FROM answer a
            WHERE o.id = a.occurrence_id
            SQL);
    }

    public function down(): void
    {
        // A data fix: the old values were wrong, nothing to restore.
    }
};
