<?php

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Models\BotConversation;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
});

it('closes idle conversations as abandoned at their deadline', function () {
    $idle = BotConversation::factory()->create(['flow' => BotFlow::OCCURRENCE, 'state' => BotState::OCCURRENCE_CATEGORY]);
    $this->travel(20)->minutes();
    $active = BotConversation::factory()->create();
    $this->travel(15)->minutes();

    $this->artisan('bot:expire-conversations')->expectsOutput('1 conversation(s) expired.')->assertSuccessful();

    expect($idle->fresh())
        ->outcome->toBe(ConversationOutcome::ABANDONED)
        ->and($idle->fresh()->ended_at->equalTo($idle->expires_at))->toBeTrue()
        ->and($active->fresh()->isOpen())->toBeTrue();
});

it('deletes an "anything else?" nobody answered', function () {
    BotConversation::factory()->create(['state' => BotState::ANYTHING_ELSE]);
    $this->travel(31)->minutes();

    $this->artisan('bot:expire-conversations')->assertSuccessful();

    expect(BotConversation::count())->toBe(0);
});

it('keeps a menu-only conversation that got messages, as abandoned', function () {
    $conversation = BotConversation::factory()->create();
    $conversation->touchActivity(invalid: true);
    $conversation->save();
    $this->travel(31)->minutes();

    $this->artisan('bot:expire-conversations')->assertSuccessful();

    expect($conversation->fresh()->outcome)->toBe(ConversationOutcome::ABANDONED);
});

it('leaves ended conversations alone', function () {
    $done = BotConversation::factory()->create();
    $done->close(ConversationOutcome::COMPLETED);
    $this->travel(2)->hours();

    $this->artisan('bot:expire-conversations')->expectsOutput('0 conversation(s) expired.');

    expect($done->fresh()->outcome)->toBe(ConversationOutcome::COMPLETED);
});

it('runs every five minutes', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command, 'bot:expire-conversations'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *');
});
