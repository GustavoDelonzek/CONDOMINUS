<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Provider
    |--------------------------------------------------------------------------
    |
    | Which WhatsApp provider the application uses ("evolution", or "fake" to run
    | the bot without a phone).
    |
    */

    'provider' => env('WHATSAPP_PROVIDER', 'evolution'),

    /*
    |--------------------------------------------------------------------------
    | Internal URL
    |--------------------------------------------------------------------------
    |
    | Base URL the WhatsApp provider uses to reach this application's
    | webhook from inside the Docker network.
    |
    */

    'internal_url' => env('APP_INTERNAL_URL', 'http://nginx'),

    'evolution' => [
        'url' => env('EVOLUTION_API_URL', 'http://evolution_api:8080'),
        'key' => env('EVOLUTION_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connection monitoring (#47)
    |--------------------------------------------------------------------------
    |
    | The syndics are e-mailed once a connected instance has been down this
    | long. WhatsApp restarts the connection on its own now and then; a drop
    | of a few seconds is no news. whatsapp:health runs every 5 minutes and
    | the comparison has 30 seconds of leeway for its jitter, so the alert
    | comes between this and 5 minutes more after the drop is seen.
    |
    */

    'monitor' => [
        'alert_after_minutes' => (int) env('WHATSAPP_ALERT_AFTER_MINUTES', 5),
    ],

];
