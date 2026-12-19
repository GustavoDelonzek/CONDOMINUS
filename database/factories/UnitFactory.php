<?php

namespace Database\Factories;

use App\Models\Block;
use App\Models\Condominium;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unit>
 */
class UnitFactory extends Factory
{
    protected $model = Unit::class;

    /**
     * Define the model's default state.
     *
     * The block is created inside the same condominium as the unit, so
     * `Unit::factory()->create(['condominium_id' => $condo->id])` stays consistent.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'condominium_id' => Condominium::factory(),
            'block_id' => fn (array $attributes) => Block::factory()->state([
                'condominium_id' => $attributes['condominium_id'],
            ]),
            'number' => (string) fake()->unique()->numberBetween(10, 999),
            'floor' => (string) fake()->numberBetween(1, 20),
        ];
    }
}
