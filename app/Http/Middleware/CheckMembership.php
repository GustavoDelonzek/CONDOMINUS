<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorCode;
use App\Exceptions\CodedAccessDeniedHttpException;
use App\Exceptions\CodedNotFoundHttpException;
use App\Http\Enums\EnumRoleUser;
use App\Models\Condominium;
use App\Models\Membership;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * Resolves the condominium of a panel request into the TenantContext
 * (#45). Runs before SubstituteBindings (bootstrap/app.php), so the route
 * binding of a record of another condominium is not found (404).
 */
class CheckMembership
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle($request, \Closure $next)
    {
        $condoId = $request->header('X-Condo-Id');

        if (! $condoId || ! Str::isUuid($condoId)) {
            throw new CodedNotFoundHttpException(ApiErrorCode::CONDOMINIUM_HEADER_INVALID, 'Missing X-Condo-Id header');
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
            // A super admin enters any condominium, but only one that exists.
            if (! $user->is_super_admin || ! Condominium::query()->whereKey($condoId)->exists()) {
                throw new CodedAccessDeniedHttpException(ApiErrorCode::MEMBERSHIP_INVALID, 'Invalid membership.');
            }

            $membership = new Membership([
                'user_id' => $user->id,
                // As Postgres returns it: compared as a string later (Membership::resolveRouteBinding).
                'condominium_id' => Str::lower($condoId),
                'role' => EnumRoleUser::SYNDIC->value,
                'is_active' => true,
            ]);
        }

        $this->tenant->set($membership);

        try {
            return $next($request);
        } finally {
            // Within one process (tests, sync jobs) the next request starts clean.
            $this->tenant->clear();
        }
    }
}
