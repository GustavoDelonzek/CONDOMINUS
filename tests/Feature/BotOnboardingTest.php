<?php

use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Jobs\SendWhatsAppMessages;
use App\Models\Block;
use App\Models\BotConversation;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\EvolutionApiProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Resident onboarding in the bot (#44)
|--------------------------------------------------------------------------
|
| First contact: the unit is confirmed before any name is used, then the
| privacy notice (#6) is acknowledged once. Unknown numbers and disputed
| links get no data. The wa.me link for the poster.
|
*/

const ONB_JID = '5541944443333@s.whatsapp.net';
const ONB_PHONE = '5541944443333';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    config(['privacy.policy_url' => 'https://condominus.test/privacidade', 'privacy.notice_version' => 'v1']);
    $this->condo = Condominium::factory()->create(['name' => 'Residencial Teste']);
    $this->block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '304']);
    $this->dora = User::factory()->create(['phone_number' => '+5541944443333', 'full_name' => 'Dora Fictícia']);
    $this->membership = Membership::factory()->resident()->notOnboarded()->create([
        'user_id' => $this->dora->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
        'display_name' => 'Dora Exemplo',
    ]);
    $this->whatsapp = fakeWhatsApp();
});

/** Send the texts in order and return the replies to them only. */
function onbDoraSays(string ...$texts): array
{
    $before = count(test()->whatsapp->sent);
    foreach ($texts as $text) {
        sendFromWhatsApp(ONB_JID, $text, test()->condo, test()->whatsapp);
    }

    return array_slice(test()->whatsapp->texts(), $before);
}

/** Past the conversation timeout: the next message opens a new one. */
function onbIdle(): void
{
    test()->travel(BotConversation::TIMEOUT_MINUTES + 1)->minutes();
}

it('asks for the unit before using any name', function () {
    $replies = onbDoraSays('oi');

    expect($replies)->toHaveCount(1)
        ->and($replies[0])->toContain('Você é da unidade *Bloco A - 304*?')
        ->toContain('1 - Sim')
        ->toContain('2 - Não')
        ->not->toContain('Dora')
        ->not->toContain('Registrar Ocorrência')
        ->and(BotConversation::open()->sole()->state)->toBe(BotState::UNIT_CONFIRM);
});

it('does not leak the name while the unit is not confirmed', function () {
    $replies = onbDoraSays('oi', 'menu', 'sindico', 'qual meu nome?', 'voltar', '0');

    expect(implode("\n", $replies))->not->toContain('Dora')
        ->not->toContain('Registrar Ocorrência')
        ->and($this->membership->fresh()->unit_confirmed_at)->toBeNull();
});

it('asks again when a photo comes instead of the answer', function () {
    onbDoraSays('oi');
    sendFromWhatsApp(ONB_JID, '', $this->condo, $this->whatsapp, 'image', 'IMG-1');

    expect($this->whatsapp->lastText())->toContain('Você é da unidade *Bloco A - 304*?');
});

it('asks again on a second greeting, without counting it as invalid (#86)', function () {
    $replies = onbDoraSays('oi', 'Oi', 'Olá, bom dia!', 'oi tudo bem?');

    expect($replies)->toHaveCount(4)
        ->and(array_slice($replies, 1))->each->toBe($replies[0])
        ->and(implode("\n", $replies))->not->toContain('Não entendi')
        ->and(BotConversation::open()->sole())
        ->state->toBe(BotState::UNIT_CONFIRM)
        ->invalid_input_count->toBe(0)
        ->and($this->membership->fresh()->unit_confirmed_at)->toBeNull();

    // The question still takes its answer.
    expect(onbDoraSays('sim')[0])->toBe('Obrigado, Dora! Cadastro confirmado.');
});

it('still counts a real wrong answer to the unit question (#86)', function () {
    $replies = onbDoraSays('oi', 'talvez', '3');

    expect($replies[1])->toBe('Não entendi. Responda *1* para Sim ou *2* para Não.')
        ->and($replies[3])->toBe('Não entendi. Responda *1* para Sim ou *2* para Não.')
        ->and(BotConversation::open()->sole()->invalid_input_count)->toBe(2);
});

it('shows the notice again on a greeting, without counting it as invalid (#86)', function () {
    onbDoraSays('oi', '1');

    $replies = onbDoraSays('boa tarde');
    expect($replies)->toHaveCount(1)
        ->and($replies[0])->toContain('Aviso de privacidade')
        ->and(BotConversation::open()->sole())
        ->state->toBe(BotState::PRIVACY_NOTICE)
        ->invalid_input_count->toBe(0);

    onbDoraSays('quero reservar');
    expect(BotConversation::open()->sole()->invalid_input_count)->toBe(1);
});

it('asks for the unit again on a greeting, without counting it as invalid (#86)', function () {
    $this->membership->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '305']);
    Membership::factory()->resident()->create([
        'user_id' => $this->dora->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $other->id,
    ]);

    $replies = onbDoraSays('oi', 'oii');
    expect($replies[1])->toBe($replies[0])
        ->toContain('Sobre qual delas é o atendimento?')
        ->and(BotConversation::open()->sole())
        ->state->toBe(BotState::UNIT_CHOICE)
        ->invalid_input_count->toBe(0);
});

it('tells a greeting from an answer', function (string $text, bool $greeting) {
    expect((new Input($text))->isGreeting())->toBe($greeting);
})->with([
    ['oi', true],
    ['Oiii!', true],
    ['Olá, bom dia', true],
    ['oi tudo bem?', true],
    ['Boa noite pessoal', true],
    ['e aí', true],
    ['sim', false],
    ['1', false],
    ['ok', false],
    ['tudo bem', false],
    ['oi quero reservar', false],
    ['', false],
]);

it('greets by name only after "sim", then shows the privacy notice', function () {
    $replies = onbDoraSays('oi', 'sim');

    expect($replies[1])->toBe('Obrigado, Dora! Cadastro confirmado.')
        ->and($replies[2])->toContain('Aviso de privacidade')
        ->toContain('https://condominus.test/privacidade')
        ->toContain('Responda *1*')
        ->not->toContain('consent')
        ->and($this->membership->fresh())
        ->unit_confirmed_at->not->toBeNull()
        ->unit_disputed_at->toBeNull()
        ->privacy_notice_ack_at->toBeNull()
        ->and(BotConversation::open()->sole()->state)->toBe(BotState::PRIVACY_NOTICE);
});

it('records the acknowledgment with the notice version and opens the menu', function () {
    $replies = onbDoraSays('oi', '1', '1');

    expect($replies[3])->toBe('Obrigado! Registrei que você está ciente do aviso.')
        ->and($replies[4])->toContain('1 - Registrar Ocorrência')
        ->and($this->membership->fresh())
        ->privacy_notice_ack_at->not->toBeNull()
        ->privacy_notice_version->toBe('v1')
        ->and(BotConversation::open()->sole()->state)->toBe(BotState::MENU);

    // The menu works right away.
    expect(onbDoraSays('1')[0])->toContain('Qual é o assunto?');
});

it('records the acknowledgment once and does not ask again', function () {
    onbDoraSays('oi', '1', '1');
    $ackAt = $this->membership->fresh()->privacy_notice_ack_at;

    onbIdle();
    $replies = onbDoraSays('oi');

    expect($replies)->toHaveCount(1)
        ->and($replies[0])->toContain('1 - Registrar Ocorrência')
        ->not->toContain('Aviso de privacidade')
        ->not->toContain('Você é da unidade')
        ->and($this->membership->fresh()->privacy_notice_ack_at->equalTo($ackAt))->toBeTrue();
});

it('shows the notice again before the menu until it is acknowledged', function () {
    onbDoraSays('oi', '1');

    // Anything but "1" shows the notice again, not the menu.
    $replies = onbDoraSays('quero reservar', 'menu');
    expect($replies[0])->toBe('Para continuar, responda *1*.')
        ->and($replies[1])->toContain('Aviso de privacidade')
        ->and($replies[2])->toContain('Aviso de privacidade')
        ->and(implode("\n", $replies))->not->toContain('Registrar Ocorrência');

    // A new conversation starts at the notice: the unit is already confirmed.
    onbIdle();
    $replies = onbDoraSays('oi');
    expect($replies)->toHaveCount(1)
        ->and($replies[0])->toContain('Aviso de privacidade')
        ->and($this->membership->fresh()->privacy_notice_ack_at)->toBeNull();
});

it('shows the notice again when its version changes', function () {
    onbDoraSays('oi', '1', '1');

    onbIdle();
    config(['privacy.notice_version' => 'v2']);

    expect(onbDoraSays('oi')[0])->toContain('Aviso de privacidade');
    onbDoraSays('ok');
    expect($this->membership->fresh()->privacy_notice_version)->toBe('v2');
});

it('shows no data and marks the link as disputed on "não"', function () {
    $replies = onbDoraSays('oi', 'não');

    expect($replies[1])->toContain('não vou mostrar nenhum dado')
        ->toContain('síndico')
        ->not->toContain('Dora')
        ->and($this->membership->fresh())
        ->unit_disputed_at->not->toBeNull()
        ->unit_confirmed_at->toBeNull()
        ->and(BotConversation::sole())
        ->outcome->toBe(ConversationOutcome::CANCELLED);

    // Later messages get nothing until the syndic checks the record.
    $replies = onbDoraSays('oi', '1');
    expect($replies)->each->toBe('Olá! Seu cadastro está em revisão pelo síndico. Por segurança, não posso mostrar nenhum dado agora. Fale com o síndico ou com a administração.')
        ->and(BotConversation::open()->count())->toBe(0);
});

it('tells an unknown number to look for the syndic, without any data', function () {
    sendFromWhatsApp('5521900002222@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);

    expect($this->whatsapp->texts())->toBe(['Olá! Não encontrei seu número no cadastro deste condomínio. Peça ao síndico ou à administração para cadastrar você.'])
        ->and(BotConversation::count())->toBe(0);
});

it('asks about every unit and then which one the conversation is about', function () {
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '305']);
    Membership::factory()->resident()->notOnboarded()->create([
        'user_id' => $this->dora->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $other->id,
    ]);

    $replies = onbDoraSays('oi');
    expect($replies[0])->toContain('*Bloco A - 304*, *Bloco A - 305*. Está correto?')
        ->not->toContain('Dora');

    $replies = onbDoraSays('1', '1');
    expect(end($replies))->toContain('Sobre qual delas é o atendimento?')
        ->and(Membership::where('user_id', $this->dora->id)->whereNull('privacy_notice_ack_at')->count())->toBe(0);
});

it('asks only about a new unit of a resident already onboarded', function () {
    $this->membership->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '305']);
    Membership::factory()->resident()->notOnboarded()->create([
        'user_id' => $this->dora->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $other->id,
    ]);

    expect(onbDoraSays('oi')[0])->toContain('Você é da unidade *Bloco A - 305*?');
});

it('asks a syndic without a unit about the role', function () {
    $syndic = User::factory()->create(['phone_number' => '+5541922221111']);
    Membership::factory()->syndic()->notOnboarded()->create(['user_id' => $syndic->id, 'condominium_id' => $this->condo->id]);

    sendFromWhatsApp('5541922221111@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);

    expect($this->whatsapp->lastText())->toContain('como: *Síndico(a)*. Está correto?');
});

it('does not lock a syndic out when they answer "não"', function () {
    $syndic = User::factory()->create(['phone_number' => '+5541922221111']);
    $link = Membership::factory()->syndic()->notOnboarded()->create(['user_id' => $syndic->id, 'condominium_id' => $this->condo->id]);

    sendFromWhatsApp('5541922221111@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
    sendFromWhatsApp('5541922221111@s.whatsapp.net', '2', $this->condo, $this->whatsapp);

    expect($this->whatsapp->lastText())->toContain('não vou mostrar nenhum dado')
        ->and($link->fresh()->unit_disputed_at)->toBeNull();

    // The panel cannot clear a syndic's dispute: the bot just asks again.
    sendFromWhatsApp('5541922221111@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
    expect($this->whatsapp->lastText())->toContain('como: *Síndico(a)*. Está correto?');
});

it('disputes only the resident link when a resident who is also syndic answers "não"', function () {
    $syndicLink = Membership::factory()->syndic()->notOnboarded()->create(['user_id' => $this->dora->id, 'condominium_id' => $this->condo->id]);

    onbDoraSays('oi', '2');

    expect($this->membership->fresh()->unit_disputed_at)->not->toBeNull()
        ->and($syndicLink->fresh()->unit_disputed_at)->toBeNull();
});

it('keeps the disputed unit out of the conversation of the other confirmed one', function () {
    $this->membership->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '305']);
    $new = Membership::factory()->resident()->notOnboarded()->create([
        'user_id' => $this->dora->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $other->id,
    ]);

    onbDoraSays('oi', '2');
    expect($new->fresh()->unit_disputed_at)->not->toBeNull()
        ->and($this->membership->fresh()->unit_disputed_at)->toBeNull();

    // Next conversation: only the confirmed unit, straight to the menu.
    expect(onbDoraSays('oi')[0])->toContain('1 - Registrar Ocorrência')
        ->and(BotConversation::open()->sole()->unit_id)->toBe($this->unit->id);
});

it('starts over when the links of the question change with the conversation open', function () {
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '305']);
    $kept = Membership::factory()->resident()->create([
        'user_id' => $this->dora->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $other->id,
    ]);
    onbDoraSays('oi');
    $this->membership->update(['is_active' => false]);

    expect(onbDoraSays('sim')[0])->toBe('Seu cadastro foi atualizado. Envie uma nova mensagem para continuar.')
        ->and(BotConversation::sole()->outcome)->toBe(ConversationOutcome::CANCELLED)
        ->and(onbDoraSays('oi')[0])->toContain('1 - Registrar Ocorrência')
        ->and(BotConversation::open()->sole()->unit_id)->toBe($kept->unit_id);
});

/*
| Panel side
*/

function onbSyndic(): Tests\TestCase
{
    return actingAsSyndic(test()->condo);
}

it('shows the onboarding of a resident to the syndic', function () {
    onbDoraSays('oi', '2');

    onbSyndic()->getJson("/api/v1/residents/{$this->membership->id}")
        ->assertOk()
        ->assertJsonPath('data.onboarding.status', 'disputed')
        ->assertJsonPath('data.onboarding.unit_confirmed_at', null);
});

it('asks again after the syndic saves a disputed resident', function () {
    onbDoraSays('oi', '2');

    onbSyndic()->putJson("/api/v1/residents/{$this->membership->id}", ['full_name' => 'Dora Exemplo'])->assertOk();

    expect($this->membership->fresh()->unit_disputed_at)->toBeNull()
        ->and(onbDoraSays('oi')[0])->toContain('Você é da unidade *Bloco A - 304*?');
});

it('clears the dispute of every link of the person when the syndic saves one', function () {
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '305']);
    $second = Membership::factory()->resident()->notOnboarded()->create([
        'user_id' => $this->dora->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $other->id,
    ]);
    onbDoraSays('oi', '2');

    onbSyndic()->putJson("/api/v1/residents/{$this->membership->id}", ['full_name' => 'Dora Exemplo'])->assertOk();

    expect($this->membership->fresh()->unit_disputed_at)->toBeNull()
        ->and($second->fresh()->unit_disputed_at)->toBeNull();
});

it('starts the onboarding over when the syndic changes the phone', function () {
    // A person only this condominium knows: its phone may be edited (#15).
    $this->dora->update(['email' => null, 'password' => null]);
    onbDoraSays('oi', '1', '1');

    onbSyndic()->putJson("/api/v1/residents/{$this->membership->id}", ['phone' => '(41) 91111-0000'])->assertOk();

    expect($this->membership->fresh())
        ->unit_confirmed_at->toBeNull()
        ->privacy_notice_ack_at->toBeNull()
        ->privacy_notice_version->toBeNull();
});

it('confirms the unit again when the syndic changes it', function () {
    onbDoraSays('oi', '1', '1');
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '401']);

    onbSyndic()->putJson("/api/v1/residents/{$this->membership->id}", ['unit_id' => $other->id])->assertOk();

    expect($this->membership->fresh())
        ->unit_confirmed_at->toBeNull()
        ->privacy_notice_ack_at->not->toBeNull();
});

it('sends no welcome when the syndic registers a resident', function () {
    Queue::fake();

    onbSyndic()->postJson('/api/v1/residents', [
        'full_name' => 'Ernesto Fictício',
        'phone' => '(41) 93333-2222',
        'unit_id' => $this->unit->id,
    ])->assertCreated()
        ->assertJsonPath('data.onboarding.status', 'pending');

    // The welcome is only the answer to the resident's own first message.
    Queue::assertNotPushed(SendWhatsAppMessages::class);
    expect($this->whatsapp->sent)->toBe([]);
});

it('gives the wa.me link of the bot for the poster', function () {
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-'.$this->condo->id,
        'instance_token' => 'token',
        'status' => 'open',
    ]);
    $this->whatsapp->connectedJid = '5541900009999@s.whatsapp.net';

    onbSyndic()->getJson('/api/v1/whatsapp/invite-link')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('phone_number', '+5541900009999')
        ->assertJsonPath('link', 'https://wa.me/5541900009999?text='.rawurlencode('Olá! Sou morador(a) do Residencial Teste.'));

    expect(WhatsappInstance::sole()->phone_number_connected)->toBe('+5541900009999');
});

it('keeps the last known number when the provider does not say', function () {
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-'.$this->condo->id,
        'instance_token' => 'token',
        'status' => 'close',
        'phone_number_connected' => '+5541900009999',
    ]);

    onbSyndic()->getJson('/api/v1/whatsapp/invite-link')
        ->assertOk()
        ->assertJsonPath('link', 'https://wa.me/5541900009999?text='.rawurlencode('Olá! Sou morador(a) do Residencial Teste.'));
});

it('keeps the last known number when the provider fails', function () {
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-'.$this->condo->id,
        'instance_token' => 'token',
        'status' => 'open',
        'phone_number_connected' => '+5541900009999',
    ]);
    $this->whatsapp->connectedJid = '5541900001111@s.whatsapp.net';
    $this->whatsapp->connectedJidFailure = new RuntimeException('Evolution down');

    onbSyndic()->getJson('/api/v1/whatsapp/invite-link')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('phone_number', '+5541900009999');

    expect(WhatsappInstance::sole()->phone_number_connected)->toBe('+5541900009999');
});

it('reads the number of the right instance from the Evolution API', function (array $body, ?string $jid) {
    Http::fake(['*/instance/fetchInstances*' => Http::response($body)]);

    expect((new EvolutionApiProvider)->getConnectedJid('condo-1'))->toBe($jid);
})->with([
    'v2' => [[['name' => 'condo-2', 'ownerJid' => '5541900002222@s.whatsapp.net'], ['name' => 'condo-1', 'ownerJid' => '5541900001111@s.whatsapp.net']], '5541900001111@s.whatsapp.net'],
    'v1' => [[['instance' => ['instanceName' => 'condo-1', 'owner' => '5541900001111@s.whatsapp.net']]], '5541900001111@s.whatsapp.net'],
    'instance missing' => [[['name' => 'condo-2', 'ownerJid' => '5541900002222@s.whatsapp.net']], null],
    'not connected' => [[['name' => 'condo-1', 'ownerJid' => null]], null],
]);

it('has no link before the WhatsApp is connected', function () {
    onbSyndic()->getJson('/api/v1/whatsapp/invite-link')
        ->assertOk()
        ->assertJsonPath('status', 'not_configured')
        ->assertJsonPath('link', null);

    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-'.$this->condo->id,
        'instance_token' => 'token',
        'status' => 'qrcode',
    ]);

    onbSyndic()->getJson('/api/v1/whatsapp/invite-link')
        ->assertOk()
        ->assertJsonPath('status', 'not_connected')
        ->assertJsonPath('link', null);
});
