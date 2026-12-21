<?php

namespace App\Http\Services;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The bell of the panel (FRONTEND#58): the notifications of the logged
 * user about the condominium of the request (X-Condo-Id), with the read
 * state of each. Someone else's, or another condominium's, answer 404.
 */
class NotificationService
{
    public function getAll(Membership $membership, array $filters): LengthAwarePaginator
    {
        return $this->query($membership)
            ->when((bool) data_get($filters, 'unread', false), fn (Builder $query) => $query->whereNull('read_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) data_get($filters, 'per_page', 20));
    }

    public function unreadCount(Membership $membership): int
    {
        return $this->query($membership)->whereNull('read_at')->count();
    }

    public function markRead(Membership $membership, string $id): DatabaseNotification
    {
        /** @var DatabaseNotification|null $notification */
        $notification = Str::isUuid($id) ? $this->query($membership)->find($id) : null;

        if (! $notification) {
            throw new NotFoundHttpException('Notification not found.');
        }

        $notification->markAsRead();

        return $notification;
    }

    /** @return int how many were marked */
    public function markAllRead(Membership $membership): int
    {
        return $this->query($membership)->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** @return Builder<DatabaseNotification> */
    private function query(Membership $membership): Builder
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', (new User)->getMorphClass())
            ->where('notifiable_id', $membership->user_id)
            ->where('condominium_id', $membership->condominium_id);
    }
}
