<?php

namespace App\Database;

use Illuminate\Database\Query\Grammars\PostgresGrammar as BaseGrammar;

/**
 * Formats dates with their UTC offset (#37).
 *
 * Laravel's default format, Y-m-d H:i:s, drops the offset: a Carbon at 14:00
 * in America/Sao_Paulo becomes "14:00:00" and timestamptz reads it as 14:00
 * UTC. With the offset the database stores the right instant. The same format
 * serves Eloquent attributes and query bindings, and parses the "+00" values
 * Postgres returns.
 */
class PostgresGrammar extends BaseGrammar
{
    public function getDateFormat()
    {
        return 'Y-m-d H:i:sP';
    }
}
