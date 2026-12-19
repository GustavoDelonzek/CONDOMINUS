<?php

namespace Database\Factories;

use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
{
    protected $model = Reservation::class;

    /**
     * Common area and unit are created inside the reservation's condominium.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = now()->addDays(fake()->numberBetween(2, 30))->setTime(fake()->numberBetween(8, 18), 0);

        return [
            'condominium_id' => Condominium::factory(),
            'common_area_id' => fn (array $attributes) => CommonArea::factory()->state([
                'condominium_id' => $attributes['condominium_id'],
            ]),
            'unit_id' => fn (array $attributes) => Unit::factory()->state([
                'condominium_id' => $attributes['condominium_id'],
            ]),
            'user_id' => User::factory(),
            'start_time' => $start,
            'end_time' => $start->copy()->addHours(2),
            'status' => 'pending',
            'notes' => null,
        ];
    }

    public function status(string $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}
