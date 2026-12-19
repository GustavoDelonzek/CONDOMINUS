<?php

use App\Enums\MessageStatus;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;

/*
|--------------------------------------------------------------------------
| Characterization of the current bot (S2, item 7)
|--------------------------------------------------------------------------
|
| Pins down what ProcessWhatsAppMessage does today, happy paths first, so
| the engine rewrite (#43, S3) can be checked against it. When #43 changes
| a behavior on purpose (titles, Portuguese status, "cancelar"), update the
| test here in the same PR, so the change is visible in review. The
| changes of #34 (PR 3 of #43) are marked with "#34".
|
*/

const BRUNO_JID = '5541977776666@s.whatsapp.net';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    $this->condo = Condominium::factory()->create();
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->bruno = User::factory()->create(['phone_number' => '+5541977776666', 'full_name' => 'Bruno']);
    Membership::factory()->resident()->create([
        'user_id' => $this->bruno->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->whatsapp = fakeWhatsApp();
});

/** Send the texts in order and return every reply the bot sent. */
function brunoSays(string ...$texts): array
{
    foreach ($texts as $text) {
        sendFromWhatsApp(BRUNO_JID, $text, test()->condo, test()->whatsapp);
    }

    return test()->whatsapp->texts();
}

it('answers the first message with the main menu', function () {
    $replies = brunoSays('oi');

    expect($replies)->toHaveCount(1)
        ->and($replies[0])->toContain('1 - Registrar Ocorrência')
        ->toContain('2 - Fazer Reserva')
        ->toContain('3 - Meus Pedidos')
        ->toContain('4 - Falar com o Síndico');
});

// #40: category instead of title, and a summary to confirm.
it('registers an occurrence: category, description, confirmation, protocol', function () {
    $replies = brunoSays('oi', '1', '5', 'Água no teto da garagem', 'pular', '1');

    expect($replies[1])->toContain('Qual é o assunto?')->toContain('5 - Vazamento')
        ->and($replies[2])->toContain('descreva o que aconteceu')
        ->and($replies[3])->toContain('envie *uma foto*')->toContain('*pular*')
        ->and($replies[4])->toContain('Confira sua ocorrência')->toContain('Foto: não enviada')
        ->and($replies[5])->toContain('Ocorrência registrada com sucesso!')->toContain('OC-1')
        ->and($replies[6])->toBe('Posso te ajudar com mais alguma coisa? (Sim/Não)');

    expect(Occurrence::sole())
        ->user_id->toBe($this->bruno->id)
        ->unit_id->toBe($this->unit->id)
        ->category->toBe(App\Enums\OccurrenceCategory::LEAK)
        ->channel->toBe('whatsapp')
        ->description->toBe('Água no teto da garagem')
        ->status->toBe('open');
});

it('cuts a long description in the summary but registers it whole', function () {
    $long = str_repeat('a', 800);
    $replies = brunoSays('oi', '1', '5', $long, 'pular');

    expect($replies[4])->toContain(str_repeat('a', 500).'…')->not->toContain(str_repeat('a', 501));

    brunoSays('1');

    expect(Occurrence::sole()->description)->toBe($long);
});

it('asks the category again when a conversation lacks it', function () {
    brunoSays('oi', '1', '5');
    App\Models\BotConversation::sole()->update(['data' => []]);

    $replies = brunoSays('Água no teto da garagem', 'pular');

    expect(end($replies))->toContain('Qual é o assunto?')
        ->and(App\Models\BotConversation::sole()->state)->toBe(App\Bot\BotState::OCCURRENCE_CATEGORY);
});

// #41: the bot offers the free dates and asks to confirm; no typed hour.
it('books a reservation with automatic confirmation', function () {
    $area = CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'name' => 'Salão de festas',
        'booking_rules' => ['requires_approval' => false],
    ]);

    $replies = brunoSays('oi', '2', '1', '1', '1');

    // Default rules: one whole-day period, 08:00–22:00, 24h in advance.
    expect($replies[1])->toContain('1 - Salão de festas')
        ->and($replies[2])->toContain('*Salão de festas* – datas livres:')->toContain('1 - Seg 21/12 (Dia inteiro)')
        ->and($replies[3])->toContain('Confira sua reserva')->toContain('Data: Seg 21/12/2026')->toContain('Período: Dia inteiro (08:00–22:00)')
        ->and($replies[4])->toContain('Reserva confirmada!')->toContain('RS-1')->toContain('Salão de festas')->toContain('Status: Confirmada');

    $reservation = Reservation::sole();
    expect($reservation)
        ->common_area_id->toBe($area->id)
        ->status->toBe('confirmed')
        ->and($reservation->start_time->equalTo(CarbonImmutable::parse('2026-12-21 08:00', 'America/Sao_Paulo')))->toBeTrue()
        ->and($reservation->end_time->equalTo(CarbonImmutable::parse('2026-12-21 22:00', 'America/Sao_Paulo')))->toBeTrue();
});

it('leaves a reservation pending when the area requires approval', function () {
    CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'booking_rules' => ['requires_approval' => true],
    ]);

    $replies = brunoSays('oi', '2', '1', '1', '1');

    expect(end($replies) === 'Posso te ajudar com mais alguma coisa? (Sim/Não)')->toBeTrue()
        ->and($replies[3])->toContain('precisa da aprovação do síndico')
        ->and($replies[4])->toContain('Reserva solicitada!')->toContain('Status: Aguardando aprovação')
        ->and(Reservation::sole()->status)->toBe('pending');
});

it('offers only periods that no pending or confirmed reservation overlaps', function () {
    $area = CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'booking_rules' => [
            'min_advance_hours' => 0,
            'slots' => [
                ['label' => 'Tarde', 'start' => '13:00', 'end' => '17:00'],
                ['label' => 'Noite', 'start' => '18:00', 'end' => '23:00'],
            ],
        ],
    ]);
    $reserve = fn (string $start, string $end, string $status) => Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'common_area_id' => $area->id,
        'status' => $status,
        'start_time' => CarbonImmutable::parse($start, 'America/Sao_Paulo'),
        'end_time' => CarbonImmutable::parse($end, 'America/Sao_Paulo'),
    ]);
    // Wraps the whole evening: the old whereBetween missed it.
    $reserve('2026-12-19 17:30', '2026-12-19 23:30', 'confirmed');
    // Pending holds the period too; a denied one does not.
    $reserve('2026-12-20 12:00', '2026-12-20 23:00', 'pending');
    $reserve('2026-12-21 13:00', '2026-12-21 17:00', 'denied');

    $replies = brunoSays('oi', '2', '1');

    expect($replies[2])->toContain("1 - Sáb 19/12 (Tarde)\n2 - Seg 21/12 (Tarde, Noite)");
});

it('offers the free dates again when the period is taken before confirming', function () {
    $area = CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'booking_rules' => []]);

    brunoSays('oi', '2', '1', '1');
    Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'common_area_id' => $area->id,
        'status' => 'pending',
        'start_time' => CarbonImmutable::parse('2026-12-21 08:00', 'America/Sao_Paulo'),
        'end_time' => CarbonImmutable::parse('2026-12-21 22:00', 'America/Sao_Paulo'),
    ]);

    $replies = brunoSays('1');

    expect(end($replies))->toContain('Esse período acabou de ficar indisponível')->toContain('1 - Ter 22/12 (Dia inteiro)')
        ->and(Reservation::count())->toBe(1)
        ->and(App\Models\BotConversation::sole()->state)->toBe(App\Bot\BotState::RESERVATION_DATE);
});

// #12: no promise of a live handoff; the message becomes an occurrence.
it('registers a message to the syndic on option 4, with a protocol', function () {
    $replies = brunoSays('oi', '4', 'Quando será a próxima assembleia?', '1');

    expect($replies[1])->toContain('Escreva sua mensagem para o síndico')
        ->and($replies[2])->toContain('Quando será a próxima assembleia?')
        ->and($replies[3])->toContain('Registramos seu pedido *OC-1*')
        ->toContain('Status: Aberta')
        ->and($replies[4])->toBe('Posso te ajudar com mais alguma coisa? (Sim/Não)')
        ->and(Occurrence::sole())
        ->category->value->toBe('service')
        ->description->toBe('Quando será a próxima assembleia?');
});

it('says goodbye on "não" and shows the menu again on "sim"', function () {
    brunoSays('oi', '1', 'Barulho', 'Som alto às 23h', 'pular', '1', 'sim');
    expect($this->whatsapp->lastText())->toContain('1 - Registrar Ocorrência');

    Occurrence::sole()->update(['status' => 'closed']);
    brunoSays('3', 'OC-1', 'não');
    expect($this->whatsapp->lastText())->toBe('Tudo certo! Fico à disposição. Até mais 👋');
});

it('repeats the menu after an invalid option', function () {
    $replies = brunoSays('oi', '9');

    expect($replies[1])->toBe('Opção inválida. Responda com o número de 1 a 4.')
        ->and($replies[2])->toContain('1 - Registrar Ocorrência');
});

it('goes back to the menu from the middle of a flow on "sair"', function () {
    $replies = brunoSays('oi', '1', 'Vazamento', 'sair');

    // #34: says the task was cancelled, and the next answer is an option.
    expect($replies[3])->toBe('Tudo bem, cancelei. Nada foi registrado.')
        ->and(end($replies))->toContain('1 - Registrar Ocorrência')
        ->and(Occurrence::count())->toBe(0);

    expect(brunoSays('1')[5])->toContain('Qual é o assunto?');
});

it('tells an unknown number to contact the administration, without logging', function () {
    sendFromWhatsApp('5521911112222@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);

    // #44: points to the syndic, with no data.
    expect($this->whatsapp->lastText())->toBe('Olá! Não encontrei seu número no cadastro deste condomínio. Peça ao síndico ou à administração para cadastrar você.')
        ->and(MessageLog::count())->toBe(0);
});

it('tells a user without an active membership here to contact the syndic', function () {
    $other = User::factory()->create(['phone_number' => '+5541955554444', 'full_name' => 'Carla']);
    Membership::factory()->resident()->inactive()->create(['user_id' => $other->id, 'condominium_id' => $this->condo->id]);

    sendFromWhatsApp('5541955554444@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);

    // #44: no name, the number may be another person's.
    expect($this->whatsapp->lastText())->toBe('Olá! Seu número não tem cadastro ativo neste condomínio. Fale com o síndico ou com a administração.')
        ->not->toContain('Carla');
});

it('keeps the resident options away from a syndic without a unit', function () {
    $syndic = User::factory()->create(['phone_number' => '+5541933332222']);
    Membership::factory()->syndic()->create(['user_id' => $syndic->id, 'condominium_id' => $this->condo->id]);

    sendFromWhatsApp('5541933332222@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
    sendFromWhatsApp('5541933332222@s.whatsapp.net', '1', $this->condo, $this->whatsapp);

    expect($this->whatsapp->texts()[1])->toContain('exclusiva para moradores vinculados a uma unidade');
});

it('logs both directions of the conversation', function () {
    brunoSays('oi', '9');

    expect(MessageLog::where('direction', 'inbound')->count())->toBe(2)
        ->and(MessageLog::where('direction', 'outbound')->where('status', MessageStatus::SENT->value)->count())->toBe(3);
});
