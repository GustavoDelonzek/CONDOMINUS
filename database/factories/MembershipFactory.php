<?php

namespace Database\Factories;

use App\Http\Enums\EnumRoleUser;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Membership>
 */
class MembershipFactory extends Factory
{
    protected $model = Membership::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'condominium_id' => Condominium::factory(),
            'unit_id' => null,
            'role' => EnumRoleUser::RESIDENT->value,
            'is_active' => true,
            // A person who already went through the bot onboarding (#44);
            // see notOnboarded() for a first contact.
            'unit_confirmed_at' => now(),
            'privacy_notice_ack_at' => now(),
            'privacy_notice_version' => config('privacy.notice_version'),
        ];
    }

    /**
     * Never talked to the bot: unit not confirmed, privacy notice not
     * acknowledged (#44).
     */
    public function notOnboarded(): static
    {
        return $this->state(fn () => [
            'unit_confirmed_at' => null,
            'privacy_notice_ack_at' => null,
            'privacy_notice_version' => null,
        ]);
    }

    public function role(EnumRoleUser $role): static
    {
        return $this->state(fn () => ['role' => $role->value]);
    }

    public function syndic(): static
    {
        return $this->role(EnumRoleUser::SYNDIC);
    }

    public function resident(): static
    {
        return $this->role(EnumRoleUser::RESIDENT);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
