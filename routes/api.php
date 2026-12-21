<?php

use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BlockController;
use App\Http\Controllers\CommonAreaController;
use App\Http\Controllers\CondominiumController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OccurrenceController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\ResidentController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\WhatsAppInstanceController;
use App\Http\Enums\EnumRoleUser;
use App\Http\Middleware\CheckMembership;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\ResponseMiddleware;
use App\Http\Middleware\VerifyWhatsAppWebhook;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware([
    ResponseMiddleware::class,
])->group(function () {
    Route::get('/', function () {
        return response()->json([
            'message' => 'ok',
        ]);
    });

    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:login');

    // Outside `auth:api`: an expired token is accepted inside the refresh window (#21).
    Route::post('refresh', [AuthController::class, 'refresh'])
        ->middleware('throttle:refresh');

    // The provider can burst many events per minute: own limiter instead of `api` (#46).
    Route::post('whatsapp/webhook/{instance}', [WhatsAppController::class, 'handleWebhook'])
        ->withoutMiddleware('throttle:api')
        ->middleware(['throttle:whatsapp-webhook', VerifyWhatsAppWebhook::class]);

    Route::middleware(['auth:api'])->group(function () {

        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::post('user/create', [AuthController::class, 'createUser']);

        Route::apiResource('condominiums', CondominiumController::class)->except(['destroy']);

        // Panel routes: residents, landlords and porters use only WhatsApp (#9).
        Route::middleware([
            CheckMembership::class,
            RequireRole::using(EnumRoleUser::SYNDIC, EnumRoleUser::COMPANY_ADMIN),
        ])->group(function () {
            // Home of the panel: pending block, KPIs and WhatsApp state (#32).
            Route::get('dashboard/summary', [DashboardController::class, 'summary']);
            // What happened lately, for "Atividade recente" (FRONTEND#61).
            Route::get('dashboard/activity', [DashboardController::class, 'activity']);
            // Global search (⌘K): residents, units, occurrences and reservations (FRONTEND#62).
            Route::get('search', [SearchController::class, 'index']);
            // The bell (FRONTEND#58): the user's notifications about this condominium.
            Route::get('notifications', [NotificationController::class, 'index']);
            Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
            Route::patch('notifications/{notification}/read', [NotificationController::class, 'markRead']);
            // Report of a period: per category and status, medians, rating (#32).
            Route::get('reports/occurrences', [ReportController::class, 'occurrences']);

            // The syndic's own settings, e.g. the warning of new occurrences (#73).
            Route::patch('memberships/{membership}', [MembershipController::class, 'update']);

            Route::apiResource('blocks', BlockController::class);

            Route::apiResource('units', UnitController::class);

            // Residents and porters (#15): {resident} is a membership; DELETE deactivates.
            Route::post('residents/import/preview', [ResidentController::class, 'importPreview']);
            Route::post('residents/import/commit', [ResidentController::class, 'importCommit']);
            Route::apiResource('residents', ResidentController::class);

            Route::apiResource('common-areas', CommonAreaController::class);
            Route::get('common-areas/{common_area}/availability', [CommonAreaController::class, 'availability']);
            Route::post('common-areas/{common_area}/blocks', [ReservationController::class, 'block']);

            Route::get('reservations', [ReservationController::class, 'index']);
            Route::post('reservations', [ReservationController::class, 'store']);
            Route::patch('reservations/{reservation}', [ReservationController::class, 'updateStatus']);

            Route::get('occurrences', [OccurrenceController::class, 'index']);
            Route::patch('occurrences/{occurrence}', [OccurrenceController::class, 'updateStatus']);
            Route::get('occurrences/{occurrence}/events', [OccurrenceController::class, 'events']);
            Route::post('occurrences/{occurrence}/events', [OccurrenceController::class, 'storeEvent']);
            Route::get('occurrences/{occurrence}/media/{media}', [OccurrenceController::class, 'media'])
                ->name('occurrences.media');

            // Announcements on WhatsApp (#17): sent gradually, one person at a time.
            Route::get('announcements', [AnnouncementController::class, 'index']);
            Route::post('announcements', [AnnouncementController::class, 'store']);
            Route::get('announcements/{announcement}', [AnnouncementController::class, 'show']);

            Route::get('whatsapp/instance', [WhatsAppInstanceController::class, 'show']);
            Route::post('whatsapp/instance', [WhatsAppInstanceController::class, 'connect']);
            // wa.me link of the bot, for the poster's QR code (#44).
            Route::get('whatsapp/invite-link', [WhatsAppInstanceController::class, 'inviteLink']);
            Route::get('whatsapp/messages', [WhatsAppInstanceController::class, 'messages'])
                ->middleware(RequireRole::using(EnumRoleUser::SYNDIC));
        });

    });
});
