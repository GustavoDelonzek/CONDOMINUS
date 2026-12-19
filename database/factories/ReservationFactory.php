<?php

namespace Database\Factories;

use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
{
    protected $model = Reservation::class;

    /**
     * Each reservation made by the factory gets its own 2h window, so two
     * of the same area never overlap by chance: the exclusion constraint
     * (#10) would refuse the second one if both hold the period.
     */
    private static int $sequence = 0;

    /**
     * Common area and unit are created inside the reservation's condominium.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = now()->addDays(2)->startOfHour()->addHours(3 * self::$sequence++);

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
            // Follows a start given by the test: the end must come after it.
            'end_time' => fn (array $attributes) => Carbon::parse($attributes['start_time'])->addHours(2),
            'status' => 'pending',
            'notes' => null,
        ];
    }

    public function status(string $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}
