<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardActivityRequest;
use App\Http\Requests\DashboardSummaryRequest;
use App\Http\Services\DashboardActivityService;
use App\Http\Services\DashboardService;
use App\Http\Services\NotificationService;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboardService,
        private readonly DashboardActivityService $activityService,
        private readonly NotificationService $notificationService,
    ) {}

    /**
     * The home of the panel (#32): pending block, KPIs of the period and
     * the WhatsApp connection, in one request.
     */
    public function summary(DashboardSummaryRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // The bell's count is the user's and is never cached (FRONTEND#58): the
        // panel reads it from the summary it already polls.
        return response()->json([
            'data' => [
                ...$this->dashboardService->summary($validated['membership'], $validated),
                'notifications' => ['unread' => $this->notificationService->unreadCount($validated['membership'])],
            ],
        ]);
    }

    /**
     * "Atividade recente" of the home (FRONTEND#61): the last things that
     * happened in the condominium, newest first.
     */
    public function activity(DashboardActivityRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return response()->json([
            'data' => $this->activityService->recent(
                $validated['membership'],
                (int) ($validated['limit'] ?? DashboardActivityService::DEFAULT_LIMIT),
            ),
        ]);
    }
}
