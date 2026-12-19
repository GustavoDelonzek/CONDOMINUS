<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Privacy notice (#44, #6)
    |--------------------------------------------------------------------------
    |
    | The bot shows a short privacy notice on first contact and records the
    | resident's acknowledgment with this version. Changing the version
    | shows the notice again to everyone. The public policy page (#6,
    | GET /privacidade) shows this same version, so what the resident
    | acknowledged is the policy that was online.
    |
    | The policy text lives in resources/views/privacy.blade.php and is not
    | versioned with it: whenever that text changes, bump notice_version
    | AND policy_updated_at in the same commit (and keep the old text in
    | git history), or the recorded acknowledgment points to a text the
    | resident never saw.
    |
    */

    'notice_version' => env('PRIVACY_NOTICE_VERSION', '2026-12-v1'),

    // Date of the policy text shown with its version on the page.
    'policy_updated_at' => env('PRIVACY_POLICY_UPDATED_AT', '2026-12-19'),

    'policy_url' => env('PRIVACY_POLICY_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/privacidade'),

    /*
    |--------------------------------------------------------------------------
    | Retention (#6)
    |--------------------------------------------------------------------------
    |
    | Bot messages (message_logs) are deleted after this many months by the
    | daily model:prune. 12 months is the proposal of the research; still to
    | be validated with the advisor.
    |
    */

    'message_log_retention_months' => (int) env('MESSAGE_LOG_RETENTION_MONTHS', 12),

];
