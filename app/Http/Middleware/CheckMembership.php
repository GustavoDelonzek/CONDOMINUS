<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorCode;
use App\Exceptions\CodedAccessDeniedHttpException;
use App\Exceptions\CodedNotFoundHttpException;
use App\Http\Enums\EnumRoleUser;
use App\Models\Membership;
use Illuminate\Support\Str;

class CheckMembership
{
    protected array $roles = [];

    public function handle($request, \Closure $next)
    {
        $condoId = $request->header('X-Condo-Id');

        if (! $condoId || ! Str::isUuid($condoId)) {
            throw new CodedNotFoundHttpException(ApiErrorCode::CONDOMINIUM_HEADER_MISSING, 'Missing X-Condo-Id header');
        }

        $user = $request->user();

        $membership = $user->memberships()
            ->where('condominium_id', $condoId)
            ->where('is_active', true)
            // A syndic may also be registered as a resident of a unit (#15):
            // the panel uses the management link.
            ->managementFirst()
            ->first();

        if (! $membership) {
            if (! $user->is_super_admin) {
                throw new CodedAccessDeniedHttpException(ApiErrorCode::MEMBERSHIP_INVALID, 'Invalid membership.');
            }

            $membership = new Membership([
                'user_id' => $user->id,
                'condominium_id' => $condoId,
                'role' => EnumRoleUser::SYNDIC->value,
                'is_active' => true,
            ]);
        }

        $request->merge(['current_membership' => $membership]);

        return $next($request);
    }
}
