<?php

namespace Database\Factories;

use App\Bot\BotState;
use App\Models\BotConversation;
use App\Models\Condominium;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BotConversation>
 */
class BotConversationFactory extends Factory
{
    protected $model = BotConversation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'condominium_id' => Condominium::factory(),
            'user_id' => User::factory(),
            'phone' => '55419'.fake()->unique()->numerify('########'),
            'state' => BotState::MENU,
            'data' => [],
        ];
    }
}
