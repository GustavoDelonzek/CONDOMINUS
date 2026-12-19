<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Short protocol numbers per condominium: OC-42, RS-17 (#35).
 *
 * The UUID stays the primary key; residents type the short form.
 */
final class ProtocolNumber
{
    public const OCCURRENCE = 'OC';

    public const RESERVATION = 'RS';

    /**
     * Next number for $kind in the condominium.
     *
     * One INSERT ... ON CONFLICT DO UPDATE ... RETURNING: Postgres locks the
     * counter row, so concurrent calls get distinct numbers (MAX(number) + 1
     * would hand the same number to both). Inside a transaction that rolls
     * back, the counter rolls back too.
     */
    public static function next(string $condominiumId, string $kind): int
    {
        $row = DB::selectOne(
            'INSERT INTO protocol_counters (condominium_id, kind, last_number)
             VALUES (?, ?, 1)
             ON CONFLICT (condominium_id, kind)
             DO UPDATE SET last_number = protocol_counters.last_number + 1
             RETURNING last_number',
            [$condominiumId, $kind],
        );

        return (int) $row->last_number;
    }

    public static function format(string $kind, int $number): string
    {
        return "{$kind}-{$number}";
    }

    /**
     * Read what a resident typed: "OC-42", "oc42", "#RS-17", "rs 17" or a
     * bare "42". Returns [kind or null, number], or null if it is not a
     * protocol.
     *
     * @return array{0: ?string, 1: int}|null
     */
    public static function parse(string $text): ?array
    {
        $text = strtoupper(trim($text));

        if (! preg_match('/^#?\s*(?:(OC|RS)\s*-?\s*)?0*(\d{1,9})$/', $text, $m)) {
            return null;
        }

        $number = (int) $m[2];

        return $number > 0 ? [$m[1] !== '' ? $m[1] : null, $number] : null;
    }
}
