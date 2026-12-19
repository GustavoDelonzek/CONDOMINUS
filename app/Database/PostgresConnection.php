<?php

namespace App\Database;

use Illuminate\Database\PostgresConnection as BaseConnection;

/**
 * Postgres connection whose query grammar keeps the UTC offset of dates.
 * Registered for the pgsql driver in AppServiceProvider.
 */
class PostgresConnection extends BaseConnection
{
    protected function getDefaultQueryGrammar()
    {
        return new PostgresGrammar($this);
    }
}
