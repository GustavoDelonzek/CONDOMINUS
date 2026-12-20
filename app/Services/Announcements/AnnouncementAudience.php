<?php

namespace App\Services\Announcements;

use App\Http\Enums\EnumRoleUser;
use App\Models\Announcement;
use App\Models\Membership;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who an announcement goes to (#17): residents and owners with an active
 * link to a unit (of the block, for audience "block") and a phone. Not
 * the porter, nor the syndic who wrote it; a link the person said is not
 * theirs (#44) does not count, the number may be someone else's.
 * One person with several units is one recipient.
 */
class AnnouncementAudience
{
    /** @return list<string> user ids */
    public function userIds(Announcement $announcement): array
    {
        return $this->links($announcement)
            ->distinct()
            ->pluck('user_id')
            ->all();
    }

    /** Whether the person is still in the audience, when the message is about to go. */
    public function includes(Announcement $announcement, string $userId): bool
    {
        return $this->links($announcement)->where('user_id', $userId)->exists();
    }

    /**
     * People who answered "SAIR" to an announcement of this condominium.
     *
     * @param  list<string>|null  $userIds  only these, when given
     * @return list<string>
     */
    public function optedOut(string $condominiumId, ?array $userIds = null): array
    {
        return Membership::withTrashed()
            ->where('condominium_id', $condominiumId)
            ->whereNotNull('announcements_opted_out_at')
            ->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds))
            ->distinct()
            ->pluck('user_id')
            ->all();
    }

    /** @return Builder<Membership> */
    private function links(Announcement $announcement): Builder
    {
        return Membership::query()
            ->where('condominium_id', $announcement->condominium_id)
            ->where('is_active', true)
            ->whereIn('role', [EnumRoleUser::RESIDENT->value, EnumRoleUser::LANDLORD->value])
            ->whereNull('unit_disputed_at')
            ->when($announcement->author_id, fn ($query, $authorId) => $query->where('user_id', '!=', $authorId))
            // Units soft-delete: a removed one does not count.
            ->whereHas('unit', fn ($query) => $query
                ->where('condominium_id', $announcement->condominium_id)
                ->when($announcement->audience === Announcement::AUDIENCE_BLOCK, fn ($query) => $query->where('block_id', $announcement->block_id)))
            ->whereHas('user', fn ($query) => $query->whereNotNull('phone_number'));
    }
}
