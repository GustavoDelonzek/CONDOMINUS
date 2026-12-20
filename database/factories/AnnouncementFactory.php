<?php

namespace Database\Factories;

use App\Models\Announcement;
use App\Models\Condominium;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Announcement>
 */
class AnnouncementFactory extends Factory
{
    protected $model = Announcement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'condominium_id' => Condominium::factory(),
            'title' => fake()->sentence(3),
            'body' => fake()->sentence(),
            'audience' => Announcement::AUDIENCE_ALL,
        ];
    }
}
