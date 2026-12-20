<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Telemetry export (#48)
    |--------------------------------------------------------------------------
    |
    | telemetry:export writes the bot telemetry of the evaluation as CSV with
    | each participant replaced by a pseudonym: an HMAC of the participant
    | keyed by this salt. Keep it secret (whoever has it and the database can
    | link a pseudonym back to a person) and fixed during the evaluation, so
    | the same participant keeps the same pseudonym across exports. When it
    | is empty, each export draws a random one: pseudonyms are then stable
    | only within that export.
    |
    */

    'export_salt' => env('TELEMETRY_EXPORT_SALT'),

    // Folder on the private "local" disk (storage/app/private).
    'export_directory' => 'exports',

];
