<?php

namespace App\Http\Controllers;

use App\Http\Requests\CommonAreaAvailabilityRequest;
use App\Http\Requests\FilterCommonAreaRequest;
use App\Http\Requests\StoreCommonAreaRequest;
use App\Http\Requests\UpdateCommonAreaRequest;
use App\Http\Resources\CommonAreaResource;
use App\Http\Services\CommonAreaService;
use App\Models\CommonArea;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CommonAreaController extends Controller
{
    public function __construct(
        private readonly CommonAreaService $commonAreaService
    ) {}

    public function index(FilterCommonAreaRequest $request): AnonymousResourceCollection
    {
        return CommonAreaResource::collection(
            $this->commonAreaService->getAllCommonAreas($request->validated())
        );
    }

    public function store(StoreCommonAreaRequest $request)
    {
        // Laravel answers 201 for a model created in this request.
        /** @status 201 */
        return CommonAreaResource::make(
            $this->commonAreaService->store($request->validated())
        );
    }

    public function show(CommonArea $commonArea)
    {
        // Another condominium's area is not found by the binding (#45).
        return CommonAreaResource::make($commonArea);
    }

    public function update(UpdateCommonAreaRequest $request, CommonArea $commonArea)
    {
        return CommonAreaResource::make(
            $this->commonAreaService->update($commonArea, $request->validated())
        );
    }

    public function destroy(CommonArea $commonArea)
    {
        $this->commonAreaService->destroy($commonArea, app(TenantContext::class)->membership());
    }

    /**
     * Free periods of the area by day (#41): data[].date, data[].slots[]
     * with label, start_time and end_time (ISO 8601 with offset).
     */
    public function availability(CommonAreaAvailabilityRequest $request, CommonArea $commonArea): JsonResponse
    {
        $availability = $this->commonAreaService->availability($commonArea, $request->validated());

        return response()->json([
            'data' => $availability['days'],
            'meta' => collect($availability)->except('days')->all(),
        ]);
    }
}
