<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Privacy notice (#44, #6)
    |--------------------------------------------------------------------------
    |
    | The bot shows a short privacy notice on first contact and records the
    | resident's acknowledgment with this version. Changing the version
    | shows the notice again to everyone. The policy page itself comes with
    | #6; until then the URL is configurable.
    |
    */

    'notice_version' => env('PRIVACY_NOTICE_VERSION', '2026-12-v1'),

    'policy_url' => env('PRIVACY_POLICY_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/privacidade'),

];
