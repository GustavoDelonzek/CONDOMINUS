<?php

namespace Database\Factories;

use App\Models\Condominium;
use App\Models\Occurrence;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Occurrence>
 */
class OccurrenceFactory extends Factory
{
    protected $model = Occurrence::class;

    /**
     * The unit is created inside the occurrence's condominium.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'condominium_id' => Condominium::factory(),
            'unit_id' => fn (array $attributes) => Unit::factory()->state([
                'condominium_id' => $attributes['condominium_id'],
            ]),
            'user_id' => User::factory(),
            'category' => 'WhatsApp',
            'description' => fake()->sentence(),
            'status' => 'open',
            'priority' => 'medium',
            'admin_response' => null,
            'responded_at' => null,
        ];
    }
}
