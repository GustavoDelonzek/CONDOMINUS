<?php

namespace App\Http\Controllers;

use App\Http\Requests\FilterAnnouncementRequest;
use App\Http\Requests\StoreAnnouncementRequest;
use App\Http\Resources\AnnouncementResource;
use App\Http\Services\AnnouncementService;
use App\Models\Announcement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Announcements of the syndic on WhatsApp (#17). Created and sent
 * gradually; never edited or deleted once out.
 */
class AnnouncementController extends Controller
{
    public function __construct(
        private readonly AnnouncementService $announcementService
    ) {}

    public function index(FilterAnnouncementRequest $request): AnonymousResourceCollection
    {
        return AnnouncementResource::collection($this->announcementService->getAll($request->validated()));
    }

    /** Creates the announcement and queues its gradual sending (20 to 45 s between people). */
    public function store(StoreAnnouncementRequest $request): JsonResponse
    {
        return AnnouncementResource::make($this->announcementService->store($request->validated()))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Announcement $announcement): AnnouncementResource
    {
        return AnnouncementResource::make($this->announcementService->show($announcement));
    }
}
