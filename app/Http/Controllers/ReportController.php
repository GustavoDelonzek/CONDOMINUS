<?php

namespace App\Http\Controllers;

use App\Http\Requests\OccurrenceReportRequest;
use App\Http\Services\OccurrenceReportService;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    public function __construct(
        private readonly OccurrenceReportService $occurrenceReportService
    ) {}

    /**
     * Occurrences of a period (#32): opened per category and status, times
     * to the first reply and to the resolution, and the rating (#29).
     */
    public function occurrences(OccurrenceReportRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return response()->json([
            'data' => $this->occurrenceReportService->report($validated['membership'], $validated),
        ]);
    }
}
