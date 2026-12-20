<?php

namespace App\Http\Services;

use App\Http\Enums\EnumRoleUser;
use App\Models\Membership;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Settings of a syndic's own link (#73). Today only the WhatsApp warning
 * of new occurrences, read by OccurrenceService::notifySyndics().
 */
class MembershipService
{
    /**
     * A syndic changes only their own link; a super admin, who registers
     * syndics (CreateUserRequest), may change any. Only active syndic links
     * of the session's condominium have the setting.
     */
    public function update(Membership $target, Membership $current, User $user, array $data): Membership
    {
        if ($target->condominium_id !== $current->condominium_id) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        if ($target->role !== EnumRoleUser::SYNDIC->value || ! $target->is_active) {
            throw new NotFoundHttpException('Membership not found.');
        }

        if ($target->user_id !== $user->id && ! $user->is_super_admin) {
            throw new AccessDeniedHttpException('Access denied for this action.');
        }

        $target->update(['notify_new_occurrences' => $data['notify_new_occurrences']]);

        return $target->load(['condominium', 'unit']);
    }
}
