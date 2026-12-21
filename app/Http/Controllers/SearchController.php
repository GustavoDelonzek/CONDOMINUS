<?php

namespace App\Http\Controllers;

use App\Http\Requests\SearchRequest;
use App\Http\Services\SearchService;
use Illuminate\Http\JsonResponse;

class SearchController extends Controller
{
    public function __construct(
        private readonly SearchService $searchService
    ) {}

    /**
     * Global search of the panel (⌘K, FRONTEND#62): residents, units,
     * occurrences and reservations of the condominium, a few of each.
     */
    public function index(SearchRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return response()->json([
            'data' => $this->searchService->search(
                $validated['membership'],
                (string) ($validated['q'] ?? ''),
                $validated['scope'] ?? null,
            ),
        ]);
    }
}
