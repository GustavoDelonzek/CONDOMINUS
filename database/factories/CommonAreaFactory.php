<?php

namespace Database\Factories;

use App\Models\CommonArea;
use App\Models\Condominium;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommonArea>
 */
class CommonAreaFactory extends Factory
{
    protected $model = CommonArea::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'condominium_id' => Condominium::factory(),
            'name' => fake()->randomElement(['Salão de festas', 'Churrasqueira', 'Quadra', 'Piscina']),
            'capacity' => fake()->numberBetween(10, 100),
            'photo_url' => null,
            'booking_rules' => [
                'opens_at' => '08:00',
                'closes_at' => '22:00',
                'min_advance_hours' => 24,
                'max_duration_hours' => 4,
                'requires_approval' => true,
            ],
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
