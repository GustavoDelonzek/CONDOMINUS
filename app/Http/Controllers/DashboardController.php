<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardSummaryRequest;
use App\Http\Services\DashboardService;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboardService
    ) {}

    /**
     * The home of the panel (#32): pending block, KPIs of the period and
     * the WhatsApp connection, in one request.
     */
    public function summary(DashboardSummaryRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return response()->json([
            'data' => $this->dashboardService->summary($validated['membership'], $validated),
        ]);
    }
}
