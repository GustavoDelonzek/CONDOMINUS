<?php

namespace App\Http\Controllers;

use App\Enums\OccurrenceCloseReason;
use App\Http\Requests\FilterOccurrenceRequest;
use App\Http\Requests\StoreOccurrenceEventRequest;
use App\Http\Requests\UpdateOccurrenceRequest;
use App\Http\Resources\OccurrenceEventResource;
use App\Http\Resources\OccurrenceResource;
use App\Http\Services\OccurrenceService;
use App\Models\Occurrence;
use App\Models\OccurrenceMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
            ->additional(['meta' => [
                'counts' => $this->occurrenceService->countsByStatus($filters),
                // Reasons for a direct close (#74).
                'close_reasons' => OccurrenceCloseReason::options(),
            ]]);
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

    /**
     * The file of a photo, for the panel (#11). Private disk, so this
     * authenticated route is the only way to it; the panel fetches it as a
     * blob, since an <img> does not send the token.
     */
    public function media(Request $request, Occurrence $occurrence, string $media): StreamedResponse
    {
        $media = $this->occurrenceService->media($occurrence, $media, $request->input('current_membership'));
        $disk = Storage::disk(OccurrenceMedia::DISK);

        if (! $disk->exists($media->path)) {
            throw new NotFoundHttpException('Media not found.');
        }

        return $disk->response($media->path, basename($media->path), [
            'Content-Type' => $media->mime_type ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
