<?php

namespace App\Http\Controllers;

use App\Http\Requests\FilterOccurrenceRequest;
use App\Http\Requests\StoreOccurrenceEventRequest;
use App\Http\Requests\UpdateOccurrenceRequest;
use App\Http\Resources\OccurrenceEventResource;
use App\Http\Resources\OccurrenceResource;
use App\Http\Services\OccurrenceService;
use App\Models\Occurrence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OccurrenceController extends Controller
{
    public function __construct(
        private readonly OccurrenceService $occurrenceService
    ) {}

    public function index(FilterOccurrenceRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        // meta.counts: the inbox tabs, with the other filters applied (#53).
        return OccurrenceResource::collection($this->occurrenceService->getAllOccurrences($filters))
            ->additional(['meta' => ['counts' => $this->occurrenceService->countsByStatus($filters)]]);
    }

    public function updateStatus(UpdateOccurrenceRequest $request, Occurrence $occurrence): OccurrenceResource
    {
        return OccurrenceResource::make(
            $this->occurrenceService->updateStatus($occurrence, $request->validated())
        );
    }

    public function events(Request $request, Occurrence $occurrence): AnonymousResourceCollection
    {
        return OccurrenceEventResource::collection(
            $this->occurrenceService->events($occurrence, $request->input('current_membership'))
        );
    }

    public function storeEvent(StoreOccurrenceEventRequest $request, Occurrence $occurrence): JsonResponse
    {
        return OccurrenceEventResource::make(
            $this->occurrenceService->addEvent($occurrence, $request->validated())
        )->response()->setStatusCode(201);
    }
}
