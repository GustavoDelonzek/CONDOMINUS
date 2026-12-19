<?php

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Jobs\ProcessWhatsAppMessage;
use App\Models\BotConversation;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Bot engine (#43)
|--------------------------------------------------------------------------
|
| What the conversation rows record. The replies themselves are pinned by
| BotCharacterizationTest.
|
*/

const ENGINE_ANA_JID = '5541966665555@s.whatsapp.net';
const ENGINE_ANA_PHONE = '5541966665555';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    $this->condo = Condominium::factory()->create();
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->ana = User::factory()->create(['phone_number' => '+5541966665555']);
    Membership::factory()->resident()->create([
        'user_id' => $this->ana->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->whatsapp = fakeWhatsApp();
});

function engineAnaSays(string ...$texts): void
{
    foreach ($texts as $text) {
        sendFromWhatsApp(ENGINE_ANA_JID, $text, test()->condo, test()->whatsapp);
    }
}

function engineOpenConversation(): ?BotConversation
{
    return BotConversation::open()->where('phone', ENGINE_ANA_PHONE)->first();
}

it('opens a conversation at the menu on the first message, counting it', function () {
    engineAnaSays('oi');

    expect(BotConversation::sole())
        ->condominium_id->toBe($this->condo->id)
        ->user_id->toBe($this->ana->id)
        ->unit_id->toBe($this->unit->id)
        ->state->toBe(BotState::MENU)
        ->message_count->toBe(1)
        ->flow->toBeNull();
});

it('records a completed occurrence and continues in a new conversation', function () {
    engineAnaSays('oi', '1', 'Vazamento', 'Água no teto', 'pular', '1');

    $done = BotConversation::whereNotNull('ended_at')->sole();
    expect($done)
        ->flow->toBe(BotFlow::OCCURRENCE)
        ->outcome->toBe(ConversationOutcome::COMPLETED)
        ->message_count->toBe(6)
        ->invalid_input_count->toBe(0)
        ->and(engineOpenConversation())
        ->state->toBe(BotState::ANYTHING_ELSE)
        ->message_count->toBe(0)
        ->flow->toBeNull();
});

it('keeps the answers of the flow in the conversation data', function () {
    engineAnaSays('oi', '1', 'Vazamento', 'Água no teto', 'pular');

    expect(engineOpenConversation())
        ->state->toBe(BotState::OCCURRENCE_CONFIRM)
        ->data->toEqual(['category' => 'leak', 'description' => 'Água no teto']);
});

it('counts invalid inputs', function () {
    engineAnaSays('oi', '9', '7', '1');

    expect(engineOpenConversation())
        ->invalid_input_count->toBe(2)
        ->message_count->toBe(4)
        ->state->toBe(BotState::OCCURRENCE_CATEGORY);
});

it('records a cancelled flow', function () {
    engineAnaSays('oi', '1', 'Vazamento', 'sair');

    expect(engineOpenConversation())->state->toBe(BotState::MENU)->flow->toBeNull();
    expect(BotConversation::whereNotNull('ended_at')->sole())
        ->flow->toBe(BotFlow::OCCURRENCE)
        ->outcome->toBe(ConversationOutcome::CANCELLED)
        ->message_count->toBe(4)
        ->and(Occurrence::count())->toBe(0);
});

it('records a message to the syndic as a completed task (#12)', function () {
    engineAnaSays('oi', '4', 'Preciso falar sobre a garagem', '1');

    expect(BotConversation::whereNotNull('ended_at')->sole())
        ->flow->toBe(BotFlow::HANDOFF)
        ->outcome->toBe(ConversationOutcome::COMPLETED)
        ->and(engineOpenConversation()->state)->toBe(BotState::ANYTHING_ELSE);
});

/** A closed occurrence of Ana: "Meus pedidos" shows it and the task is over (#28). */
function engineAnaClosedOccurrence(): Occurrence
{
    return Occurrence::factory()->create([
        'condominium_id' => test()->condo->id,
        'user_id' => test()->ana->id,
        'unit_id' => test()->unit->id,
        'status' => 'closed',
    ]);
}

it('records "não" after a task as the end of an empty conversation', function () {
    engineAnaClosedOccurrence();
    engineAnaSays('oi', '3', 'OC-99', 'OC-1', 'não');

    expect(BotConversation::orderByRaw('flow IS NULL')->get())
        ->toHaveCount(2)
        ->sequence(
            fn ($c) => $c->flow->toBe(BotFlow::MY_REQUESTS)->outcome->toBe(ConversationOutcome::COMPLETED)->invalid_input_count->toBe(1),
            fn ($c) => $c->flow->toBeNull()->outcome->toBe(ConversationOutcome::CANCELLED)->message_count->toBe(1),
        );
});

it('abandons a conversation idle for 30 minutes and starts over at the menu', function () {
    engineAnaSays('oi', '1', 'Vazamento');

    $this->travel(31)->minutes();
    engineAnaSays('Água no teto');

    $abandoned = BotConversation::whereNotNull('ended_at')->sole();
    expect($abandoned)
        ->outcome->toBe(ConversationOutcome::ABANDONED)
        ->flow->toBe(BotFlow::OCCURRENCE)
        ->and($abandoned->ended_at->equalTo($abandoned->expires_at))->toBeTrue()
        ->and(engineOpenConversation()->state)->toBe(BotState::MENU)
        ->and($this->whatsapp->lastText())->toContain('1 - Registrar Ocorrência')
        ->and(Occurrence::count())->toBe(0);
});

it('records a reservation refused by the monthly limit', function () {
    $area = CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'booking_rules' => ['max_reservations_per_unit_per_month' => 1],
    ]);
    Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
        'common_area_id' => $area->id,
        'status' => 'confirmed',
        'start_time' => CarbonImmutable::parse('2026-12-05 10:00', 'America/Sao_Paulo'),
        'end_time' => CarbonImmutable::parse('2026-12-05 12:00', 'America/Sao_Paulo'),
    ]);

    engineAnaSays('oi', '2', '1', '1', '1');

    expect(BotConversation::whereNotNull('ended_at')->sole())
        ->flow->toBe(BotFlow::RESERVATION)
        ->outcome->toBe(ConversationOutcome::REFUSED)
        ->and(engineOpenConversation()->state)->toBe(BotState::ANYTHING_ELSE);
});

it('keeps the conversations of one number apart per condominium (#13)', function () {
    $other = Condominium::factory()->create();
    Membership::factory()->resident()->create([
        'user_id' => $this->ana->id,
        'condominium_id' => $other->id,
        'unit_id' => Unit::factory()->create(['condominium_id' => $other->id])->id,
    ]);

    engineAnaSays('oi', '1', 'Vazamento');
    sendFromWhatsApp(ENGINE_ANA_JID, 'oi', $other, $this->whatsapp);

    expect($this->whatsapp->lastText())->toContain('1 - Registrar Ocorrência')
        ->and(BotConversation::where('condominium_id', $this->condo->id)->sole()->state)->toBe(BotState::OCCURRENCE_DESCRIPTION)
        ->and(BotConversation::where('condominium_id', $other->id)->sole()->state)->toBe(BotState::MENU);
});

it('queues the message again when its conversation stays locked', function () {
    config(['bot.lock_wait' => 0]);
    Queue::fake();
    $lock = Cache::lock('bot:conversation:'.$this->condo->id.':'.ENGINE_ANA_PHONE, 60);
    $lock->get();

    (new ProcessWhatsAppMessage(['phone' => ENGINE_ANA_PHONE, 'jid' => ENGINE_ANA_JID, 'text' => 'oi'], $this->condo->id, 'test'))->handle();

    Queue::assertPushed(ProcessWhatsAppMessage::class, 1);
    expect(BotConversation::count())->toBe(0);

    $lock->release();
});

it('gives up after requeueing a few times', function () {
    config(['bot.lock_wait' => 0]);
    Queue::fake();
    Cache::lock('bot:conversation:'.$this->condo->id.':'.ENGINE_ANA_PHONE, 60)->get();

    $job = new ProcessWhatsAppMessage(['phone' => ENGINE_ANA_PHONE, 'jid' => ENGINE_ANA_JID, 'text' => 'oi'], $this->condo->id, 'test', ProcessWhatsAppMessage::LOCK_REQUEUES);

    expect(fn () => $job->handle())->toThrow(Illuminate\Contracts\Cache\LockTimeoutException::class);
    Queue::assertNothingPushed();
});

it('drops an unanswered "anything else?" instead of counting it as abandoned (#48)', function () {
    engineAnaClosedOccurrence();
    engineAnaSays('oi', '3', 'OC-1');

    $this->travel(31)->minutes();
    engineAnaSays('oi');

    expect(BotConversation::whereNotNull('ended_at')->sole()->flow)->toBe(BotFlow::MY_REQUESTS)
        ->and(BotConversation::count())->toBe(2)
        ->and(BotConversation::where('outcome', ConversationOutcome::ABANDONED)->count())->toBe(0);
});

it('processes resident messages on the bot queue', function () {
    Queue::fake();
    $instance = App\Models\WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-a',
        'instance_token' => 'token',
        'status' => 'open',
    ]);

    app(App\Services\WhatsApp\WhatsAppService::class)->handleIncomingWebhook([
        'event' => 'messages.upsert',
        'data' => ['key' => ['remoteJid' => ENGINE_ANA_JID, 'id' => 'ABC'], 'message' => ['conversation' => 'oi']],
    ], $instance);

    Queue::assertPushedOn('bot', ProcessWhatsAppMessage::class);
});
