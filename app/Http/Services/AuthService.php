<?php

namespace App\Http\Services;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tymon\JWTAuth\Exceptions\JWTException;

class AuthService
{
    /**
     * @throws ValidationException
     */
    public function loginUser(array $data): array
    {
        $token = auth('api')->attempt([
            'email' => $data['email'],
            'password' => $data['password'],
        ]);

        if (! $token) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        return [
            'user' => auth('api')->user(),
            'token' => $token,
        ];
    }

    /**
     * Trade the request's token for a new one, in the same shape as the login (#21).
     *
     * The token may be expired, as long as it is inside `jwt.refresh_ttl`, which
     * counts from the login (`iat` is kept). The old token goes to the blacklist,
     * so each token can be refreshed only once.
     *
     * Known limitation: the panel keeps this token in localStorage, readable by
     * any XSS. Moving to Sanctum SPA with an httpOnly cookie is future work.
     *
     * @throws AuthenticationException
     */
    public function refresh(): array
    {
        try {
            $token = auth('api')->refresh();
        } catch (JWTException) {
            // Missing, malformed, blacklisted or past the refresh window.
            throw new AuthenticationException;
        }

        $user = auth('api')->setToken($token)->user();

        // The old token is already blacklisted at this point, so a deleted
        // user ends with no valid token at all.
        if (! $user) {
            throw new AuthenticationException;
        }

        return [
            'user' => $user,
            'token' => $token,
        ];
    }

    public function logout(): void
    {
        auth('api')->logout();
    }

    public function me(): User
    {
        /** @var User $user */
        $user = auth('api')->user();

        $user->load([
            'memberships' => fn ($query) => $query->where('is_active', true)->managementFirst(),
            'memberships.condominium',
            'memberships.unit',
        ]);

        // One membership per condominium, the one CheckMembership uses: a
        // syndic who is also a resident there gets the syndic link (#15).
        return $user->setRelation('memberships', $user->memberships->unique('condominium_id')->values());
    }

    public function registerUser(array $data): User
    {
        DB::beginTransaction();
        try {
            $user = User::firstOrCreate(
                ['phone_number' => $data['phone_number']],
                $data
            );

            Membership::query()->create([
                'user_id' => $user->id,
                'condominium_id' => $data['condominium_id'],
                'unit_id' => $data['unit_id'] ?? null,
                'role' => $data['role'],
                'notify_new_occurrences' => (bool) ($data['notify_new_occurrences'] ?? true),
            ]);
            DB::commit();
        } catch (UniqueConstraintViolationException) {
            DB::rollBack();

            // memberships_unique_active: one active link per person, condominium and unit (#15).
            throw ValidationException::withMessages([
                'phone_number' => 'Esta pessoa já tem um vínculo ativo neste condomínio e unidade.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $user;
    }
}
