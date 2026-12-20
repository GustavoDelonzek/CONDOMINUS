<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorCode;
use App\Exceptions\CodedAccessDeniedHttpException;
use App\Http\Enums\EnumRoleUser;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to the given membership roles. Must run after
 * CheckMembership, which puts the user's link in the TenantContext.
 * Super admins are always allowed.
 *
 * Usage: RequireRole::using(EnumRoleUser::SYNDIC, EnumRoleUser::COMPANY_ADMIN)
 */
class RequireRole
{
    public static function using(EnumRoleUser ...$roles): string
    {
        return static::class.':'.implode(',', array_map(fn (EnumRoleUser $role) => $role->value, $roles));
    }

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $tenant = app(TenantContext::class);
        $membership = $tenant->has() ? $tenant->membership() : null;

        if ($user?->is_super_admin) {
            return $next($request);
        }

        if (! $membership || ! in_array($membership->role, $roles, true)) {
            throw new CodedAccessDeniedHttpException(ApiErrorCode::ROLE_INSUFFICIENT, 'Insufficient role.');
        }

        return $next($request);
    }
}
