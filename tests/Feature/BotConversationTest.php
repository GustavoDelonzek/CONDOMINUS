<?php

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Models\BotConversation;
use App\Models\Condominium;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
});

it('starts at the menu with a 30-minute deadline and zeroed counters', function () {
    $conversation = BotConversation::factory()->create()->fresh();

    expect($conversation)
        ->state->toBe(BotState::MENU)
        ->flow->toBeNull()
        ->outcome->toBeNull()
        ->data->toBe([])
        ->message_count->toBe(0)
        ->invalid_input_count->toBe(0)
        ->and($conversation->expires_at->equalTo(now()->addMinutes(30)))->toBeTrue()
        ->and($conversation->isOpen())->toBeTrue();
});

it('round-trips state, flow and data', function () {
    $conversation = BotConversation::factory()->create([
        'state' => BotState::RESERVATION_DATE,
        'flow' => BotFlow::RESERVATION,
        'data' => ['common_area_id' => 'abc', 'areas' => ['abc', 'def']],
    ])->fresh();

    expect($conversation)
        ->state->toBe(BotState::RESERVATION_DATE)
        ->flow->toBe(BotFlow::RESERVATION)
        ->data->toEqual(['common_area_id' => 'abc', 'areas' => ['abc', 'def']]); // jsonb does not keep key order
});

it('counts messages and invalid inputs and pushes the deadline forward', function () {
    $conversation = BotConversation::factory()->create();

    $this->travel(10)->minutes();
    $conversation->touchActivity();
    $conversation->touchActivity(invalid: true);
    $conversation->save();

    expect($conversation->fresh())
        ->message_count->toBe(2)
        ->invalid_input_count->toBe(1)
        ->and($conversation->fresh()->expires_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('expires after 30 idle minutes', function () {
    $conversation = BotConversation::factory()->create();

    $this->travel(29)->minutes();
    expect($conversation->isExpired())->toBeFalse()
        ->and(BotConversation::expired()->count())->toBe(0);

    $this->travel(1)->minutes();
    expect($conversation->isExpired())->toBeTrue()
        ->and(BotConversation::expired()->count())->toBe(1);
});

it('ends an abandoned conversation at its deadline, not when noticed', function () {
    $conversation = BotConversation::factory()->create();

    $this->travel(3)->hours();
    $conversation->close(ConversationOutcome::ABANDONED);

    expect($conversation->fresh())
        ->outcome->toBe(ConversationOutcome::ABANDONED)
        ->and($conversation->fresh()->ended_at->equalTo(CarbonImmutable::parse('2026-12-19 10:30', 'America/Sao_Paulo')))->toBeTrue()
        ->and(BotConversation::open()->count())->toBe(0);
});

it('ends a completed conversation now', function () {
    $conversation = BotConversation::factory()->create();

    $this->travel(5)->minutes();
    $conversation->close(ConversationOutcome::COMPLETED);

    expect($conversation->fresh()->ended_at->equalTo(now()))->toBeTrue();
});

it('closes a conversation only once', function () {
    $conversation = BotConversation::factory()->create();

    expect($conversation->close(ConversationOutcome::COMPLETED))->toBeTrue()
        ->and($conversation->close(ConversationOutcome::ABANDONED))->toBeFalse()
        ->and($conversation->fresh()->outcome)->toBe(ConversationOutcome::COMPLETED);
});

it('saves pending changes together with the close', function () {
    $conversation = BotConversation::factory()->create();

    $conversation->touchActivity();
    $conversation->close(ConversationOutcome::CANCELLED);

    expect($conversation->fresh()->message_count)->toBe(1);
});

it('does not abandon a conversation that is not idle', function () {
    $conversation = BotConversation::factory()->create();

    expect($conversation->close(ConversationOutcome::ABANDONED))->toBeFalse()
        ->and($conversation->fresh()->isOpen())->toBeTrue();
});

it('does not let a stale copy abandon a conversation the resident just used', function () {
    $conversation = BotConversation::factory()->create();
    $this->travel(31)->minutes();
    $stale = BotConversation::expired()->sole();

    // The resident writes before the sweep gets to it.
    $conversation->touchActivity();
    $conversation->save();

    expect($stale->close(ConversationOutcome::ABANDONED))->toBeFalse()
        ->and($stale->isOpen())->toBeTrue()
        ->and($conversation->fresh()->isOpen())->toBeTrue();
});

it('does not list ended conversations as expired', function () {
    BotConversation::factory()->create()->close(ConversationOutcome::COMPLETED);
    $this->travel(1)->hours();

    expect(BotConversation::expired()->count())->toBe(0);
});

it('stores empty data as a JSON object', function () {
    $conversation = BotConversation::factory()->create(['data' => []]);

    expect(DB::table('bot_conversations')->value(DB::raw('jsonb_typeof(data)')))->toBe('object')
        ->and($conversation->fresh()->data)->toBe([]);
});

it('allows a new conversation once the previous one ended', function () {
    $first = BotConversation::factory()->create(['phone' => '5541977776666']);
    $first->close(ConversationOutcome::COMPLETED);

    BotConversation::factory()->create([
        'phone' => '5541977776666',
        'condominium_id' => $first->condominium_id,
        'user_id' => $first->user_id,
    ]);

    expect(BotConversation::count())->toBe(2)
        ->and(BotConversation::open()->count())->toBe(1);
});

it('keeps conversations of the same number apart per condominium (#13)', function () {
    $first = BotConversation::factory()->create(['phone' => '5541977776666']);
    BotConversation::factory()->create([
        'phone' => '5541977776666',
        'user_id' => $first->user_id,
        'condominium_id' => Condominium::factory(),
    ]);

    expect(BotConversation::open()->count())->toBe(2);
});

it('refuses a second open conversation for the same number and condominium', function () {
    $first = BotConversation::factory()->create(['phone' => '5541977776666']);

    BotConversation::factory()->create([
        'phone' => '5541977776666',
        'condominium_id' => $first->condominium_id,
        'user_id' => $first->user_id,
    ]);
})->throws(QueryException::class, 'bot_conversations_one_open');

it('refuses an ended conversation without an outcome', function () {
    $conversation = BotConversation::factory()->create();

    $conversation->forceFill(['ended_at' => now()])->save();
})->throws(QueryException::class, 'bot_conversations_outcome_when_ended');

it('keeps the telemetry when someone tries to hard delete the user', function () {
    $conversation = BotConversation::factory()->create();

    $conversation->user->forceDelete();
})->throws(QueryException::class, 'bot_conversations_user_id_foreign');
