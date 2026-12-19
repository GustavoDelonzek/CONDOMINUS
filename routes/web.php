<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Public privacy policy (#6), linked from the bot's privacy notice (#44).
// Shows the same version the resident acknowledges (config/privacy.php).
Route::get('/privacidade', function () {
    return view('privacy', [
        'version' => config('privacy.notice_version'),
        'updatedAt' => Carbon::parse(config('privacy.policy_updated_at'))->format('d/m/Y'),
        'messageRetentionMonths' => max(1, (int) config('privacy.message_log_retention_months')),
    ]);
})->name('privacy');
