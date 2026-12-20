<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Announcements of the syndic (#17)
    |--------------------------------------------------------------------------
    |
    | The WhatsApp number is not an official API (#5): a burst of messages
    | risks a ban. Each condominium sends at most daily_messages a day, one
    | person at a time, 20 to 45 seconds apart, between 08:00 and 20:00 in
    | its zone; what is left goes on the next day. A syndic creates at most
    | daily_announcements a day.
    |
    | Never send an announcement to many people from the number used in the
    | test with users (TESTE-USUARIOS.md).
    |
    */

    'daily_messages' => (int) env('ANNOUNCEMENTS_DAILY_MESSAGES', 50),

    'daily_announcements' => (int) env('ANNOUNCEMENTS_DAILY_LIMIT', 5),

];
