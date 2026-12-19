<?php

namespace App\Http\Services;

use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

    public function logout(): void
    {
        auth('api')->logout();
    }

    public function me(): User
    {
        /** @var User $user */
        $user = auth('api')->user();

        return $user->load([
            'memberships' => fn ($query) => $query->where('is_active', true),
            'memberships.condominium',
            'memberships.unit',
        ]);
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
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }

        return $user;
    }
}
