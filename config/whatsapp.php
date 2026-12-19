<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Provider
    |--------------------------------------------------------------------------
    |
    | Which WhatsApp provider the application uses ("evolution" or "zapi").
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

    'zapi' => [
        'instance' => env('ZAPI_INSTANCE'),
        'token' => env('ZAPI_TOKEN'),
    ],

];
