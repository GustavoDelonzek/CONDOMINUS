<?php

namespace App\Http\Controllers;

use App\Http\Requests\FilterNotificationRequest;
use App\Http\Resources\NotificationResource;
use App\Http\Services\NotificationService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The bell of the panel (FRONTEND#58): the user's notifications about the
 * active condominium, newest first, and their read state.
 */
class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly TenantContext $tenant,
    ) {}

    /** Paginated; ?unread=1 for the unread ones only. Comes with the unread count. */
    public function index(FilterNotificationRequest $request): AnonymousResourceCollection
    {
        $membership = $this->tenant->membership();

        return NotificationResource::collection($this->notificationService->getAll($membership, $request->validated()))
            ->additional(['unread' => $this->notificationService->unreadCount($membership)]);
    }

    public function unreadCount(): JsonResponse
    {
        return response()->json([
            'data' => ['unread' => $this->notificationService->unreadCount($this->tenant->membership())],
        ]);
    }

    public function markRead(string $notification): NotificationResource
    {
        return NotificationResource::make($this->notificationService->markRead($this->tenant->membership(), $notification));
    }

    public function markAllRead(): JsonResponse
    {
        $membership = $this->tenant->membership();

        return response()->json([
            'data' => [
                'marked' => $this->notificationService->markAllRead($membership),
                'unread' => 0,
            ],
        ]);
    }
}
