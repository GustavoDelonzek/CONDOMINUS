<?php

use App\Bot\BotState;
use App\Bot\Messages;
use App\Http\Enums\EnumRoleUser;
use App\Models\Block;
use App\Models\BotConversation;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use Carbon\CarbonImmutable;

/*
|--------------------------------------------------------------------------
| The porter in the bot (#90)
|--------------------------------------------------------------------------
|
| Only the bot, with no unit: an occurrence of the entrance or a common
| area ("Portaria" where a resident's shows the unit), "Meus pedidos" and
| "Falar com o síndico". No reservations, no panel. Someone who is resident
| and porter here talks as the resident of the unit.
|
*/

const PORTER_JID = '5541977776666@s.whatsapp.net';
const PORTER_PHONE = '5541977776666';
const PORTER_SYNDIC_PHONE = '5541933332222';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    config(['privacy.policy_url' => 'https://condominus.test/privacidade', 'privacy.notice_version' => 'v1']);
    $this->condo = Condominium::factory()->create(['name' => 'Residencial Teste']);
    $block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $block->id, 'number' => '101']);
    CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Salão de Festas', 'is_active' => true]);

    $this->porter = User::factory()->create(['phone_number' => '+5541977776666', 'full_name' => 'Paulo Fictício']);
    $this->link = Membership::factory()->role(EnumRoleUser::PORTER)->notOnboarded()->create([
        'user_id' => $this->porter->id,
        'condominium_id' => $this->condo->id,
    ]);

    $this->syndic = User::factory()->create(['phone_number' => '+'.PORTER_SYNDIC_PHONE]);
    Membership::factory()->syndic()->create(['user_id' => $this->syndic->id, 'condominium_id' => $this->condo->id]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);

    $this->whatsapp = fakeWhatsApp();
});

/** Send the texts in order and return the replies to the porter only. */
function porterSays(string ...$texts): array
{
    $before = count(test()->whatsapp->sent);
    foreach ($texts as $text) {
        sendFromWhatsApp(PORTER_JID, $text, test()->condo, test()->whatsapp);
    }

    $sent = array_slice(test()->whatsapp->sent, $before);

    return array_values(array_map(
        fn (array $message) => $message['text'],
        array_filter($sent, fn (array $message) => $message['to'] === PORTER_PHONE),
    ));
}

/** @return list<string> */
function porterSyndicTexts(): array
{
    return array_values(array_map(
        fn (array $message) => $message['text'],
        array_filter(test()->whatsapp->sent, fn (array $message) => $message['to'] === PORTER_SYNDIC_PHONE),
    ));
}

it('goes from the onboarding to the occurrence, "Meus pedidos", the syndic and a reservation attempt', function () {
    // Onboarding: the role, not a unit.
    $replies = porterSays('oi');
    expect($replies[0])->toContain('como: *Portaria*. Está correto?')
        ->not->toContain('unidade *');

    $replies = porterSays('1', '1');
    expect(implode("\n", $replies))->toContain('Aviso de privacidade')
        ->and(end($replies))->toBe(Messages::PORTER_MENU)
        ->and($this->link->fresh())
        ->unit_confirmed_at->not->toBeNull()
        ->privacy_notice_ack_at->not->toBeNull();

    // The porter's menu: no reservation, numbered with no gaps.
    expect(Messages::PORTER_MENU)->toContain("1 - Registrar Ocorrência\n2 - Meus Pedidos\n3 - Falar com o Síndico")
        ->not->toContain('Reserva');

    // Occurrence, with no unit: "Portaria".
    $replies = porterSays('1', 'Segurança', 'Portão da garagem não fecha', 'pular');
    expect($replies[0])->toContain('*Nova Ocorrência*')
        ->and(end($replies))->toContain("Local: Portaria\nAssunto: Segurança")
        ->not->toContain('Unidade');

    $replies = porterSays('1');
    $occurrence = Occurrence::sole();
    expect($replies[0])->toContain("*Protocolo:* {$occurrence->protocol}")
        ->and($occurrence)
        ->unit_id->toBeNull()
        ->user_id->toBe($this->porter->id)
        ->category->value->toBe('security')
        ->and($occurrence->locationLabel())->toBe('Portaria');

    // The syndic is told like of any other.
    expect(porterSyndicTexts())->toBe([
        "*Nova ocorrência {$occurrence->protocol}*\nAssunto: Segurança\nLocal: Portaria\n"
        ."\"Portão da garagem não fecha\"\n\nResponda pelo painel.",
    ]);

    // "Meus pedidos": the porter's occurrences, no reservations part.
    $replies = porterSays('sim', '2');
    expect(end($replies))->toContain('*Meus pedidos*')
        ->toContain("1 - {$occurrence->protocol} · Segurança: Portão da garagem não fecha")
        ->not->toContain('reserva')
        ->not->toContain('RS-');

    $replies = porterSays('1');
    expect(end($replies))->toContain("*Ocorrência {$occurrence->protocol}*")
        ->toContain('Adicionar informação');

    // "Falar com o síndico", from the menu.
    $replies = porterSays('menu', '3');
    expect(end($replies))->toContain('*Falar com o síndico*');

    $replies = porterSays('Preciso da chave do salão para a limpeza', '1');
    $message = Occurrence::where('category', 'service')->sole();
    expect($replies[1])->toContain("Registramos seu pedido *{$message->protocol}*")
        ->and($message->unit_id)->toBeNull()
        ->and(porterSyndicTexts()[1])->toContain("*Nova mensagem ao síndico {$message->protocol}*\nAssunto: Atendimento\nLocal: Portaria");

    // A reservation: a short answer and the porter's menu again.
    $replies = porterSays('sim', 'reserva');
    expect(array_slice($replies, -2))->toBe([Messages::RESERVATION_RESIDENTS_ONLY, Messages::PORTER_MENU])
        ->and(Reservation::count())->toBe(0)
        ->and(BotConversation::open()->sole()->state)->toBe(BotState::MENU);
});

it('reads 4 in the porter menu as invalid, not as "Falar com o síndico"', function () {
    $this->link->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);

    $replies = porterSays('oi', '4');

    expect($replies[0])->toBe(Messages::PORTER_MENU)
        ->and($replies[1])->toBe('Opção inválida. Responda com o número de 1 a 3.')
        ->and($replies[2])->toBe(Messages::PORTER_MENU);
});

it('answers "fazer reserva" and "reservar" without starting a reservation', function (string $text) {
    $this->link->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);

    $replies = porterSays('oi', $text);

    expect($replies[1])->toBe(Messages::RESERVATION_RESIDENTS_ONLY)
        ->and(BotConversation::open()->sole())->flow->toBeNull();
})->with(['fazer reserva', 'reservar']);

it('takes the global "síndico" command from a porter', function () {
    $this->link->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);

    $replies = porterSays('oi', '1', 'sindico');

    expect(end($replies))->toContain('*Falar com o síndico*')
        ->and(BotConversation::open()->sole()->state)->toBe(BotState::SYNDIC_MESSAGE);
});

it('shows the porter menu after cancelling and on "menu"', function () {
    $this->link->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);

    expect(porterSays('oi', '1', 'menu'))->toBe([Messages::PORTER_MENU, App\Bot\Handlers\OccurrenceHandler::categoryPrompt(), Messages::CANCELLED, Messages::PORTER_MENU]);
});

it('talks as the resident of the unit to someone who is also porter here', function () {
    $this->link->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);
    Membership::factory()->resident()->create([
        'user_id' => $this->porter->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);

    $replies = porterSays('oi', '1', 'Vazamento', 'Pingando no banheiro', 'pular', '1');

    expect($replies[0])->toBe(Messages::MENU)
        ->and(Occurrence::sole()->unit_id)->toBe($this->unit->id);
});

it('keeps the resident menu and a syndic without a unit as they were', function () {
    expect(Messages::MENU)->toContain("1 - Registrar Ocorrência\n2 - Fazer Reserva\n3 - Meus Pedidos\n4 - Falar com o Síndico");

    sendFromWhatsApp(PORTER_SYNDIC_PHONE.'@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
    sendFromWhatsApp(PORTER_SYNDIC_PHONE.'@s.whatsapp.net', '1', $this->condo, $this->whatsapp);

    expect($this->whatsapp->texts()[0])->toBe(Messages::MENU)
        ->and($this->whatsapp->texts()[1])->toContain('Como síndico, use o painel administrativo')
        ->and($this->whatsapp->lastText())->toBe(Messages::MENU);
});

it('shows the porter occurrence in the panel as "Portaria"', function () {
    $occurrence = Occurrence::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->porter->id,
        'unit_id' => null,
        'channel' => 'whatsapp',
    ]);

    $panel = actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id]);

    $panel->getJson('/api/v1/occurrences')
        ->assertOk()
        ->assertJsonPath('data.0.id', $occurrence->id)
        ->assertJsonPath('data.0.unit_id', null)
        ->assertJsonPath('data.0.unit', null)
        ->assertJsonPath('data.0.location_label', 'Portaria')
        ->assertJsonPath('data.0.user.full_name', 'Paulo Fictício');

    $panel->patchJson("/api/v1/occurrences/{$occurrence->id}", ['status' => 'in_progress', 'admin_response' => 'Técnico chamado.'])
        ->assertOk()
        ->assertJsonPath('data.location_label', 'Portaria');

    $panel->getJson('/api/v1/dashboard/summary')->assertOk();
    $panel->getJson('/api/v1/reports/occurrences')->assertOk();
});

it('labels a resident occurrence with its unit in the panel', function () {
    Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'unit_id' => $this->unit->id]);

    actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/occurrences')
        ->assertOk()
        ->assertJsonPath('data.0.location_label', 'Bloco A - 101');
});

it('lets a porter with a password log in and see the porter link, with no panel route', function () {
    $this->porter->update(['email' => 'porteiro@condominus.test', 'password' => 'senha-ficticia-123']);

    // Not blocked here: the panel shows that the porter's access is the bot (#90).
    $this->postJson('/api/v1/login', ['email' => 'porteiro@condominus.test', 'password' => 'senha-ficticia-123'])
        ->assertOk()
        ->assertJsonStructure(['user', 'token']);

    actingAsJwt($this->porter)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.memberships.0.role', 'porter')
        ->assertJsonPath('data.memberships.0.condominium.id', $this->condo->id)
        ->assertJsonPath('data.memberships.0.unit', null);

    actingAsJwt($this->porter, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/occurrences')
        ->assertForbidden();
});

it('answers "Protocolo não encontrado" to a porter typing a reservation protocol', function () {
    $this->link->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);
    // Booked before, as a resident; now only porter here.
    $reservation = Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->porter->id,
        'unit_id' => $this->unit->id,
        'common_area_id' => CommonArea::sole()->id,
    ]);

    $replies = porterSays('oi', '2', $reservation->fresh()->protocol);

    expect(end($replies))->toBe('Protocolo não encontrado. Confira o número ou escolha um pedido da lista.')
        ->and(BotConversation::open()->sole()->state)->toBe(BotState::MY_REQUESTS)
        ->and($reservation->fresh()->status)->toBe('pending');
});

it('reopens a resolved porter occurrence with neutral wording to the syndic', function () {
    $this->porter->update(['wa_jid' => PORTER_JID]);
    $this->link->update(['unit_confirmed_at' => now(), 'privacy_notice_ack_at' => now(), 'privacy_notice_version' => 'v1']);
    $occurrence = Occurrence::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->porter->id,
        'unit_id' => null,
        'status' => 'in_progress',
    ]);

    actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
        ->patchJson("/api/v1/occurrences/{$occurrence->id}", ['status' => 'resolved'])
        ->assertOk();

    porterSays('2');

    $occurrence->refresh();
    expect($occurrence->status)->toBe('in_progress')
        ->and(porterSyndicTexts())->toBe([implode("\n", [
            "*Ocorrência reaberta {$occurrence->protocol}*",
            "Assunto: {$occurrence->category->label()}",
            'Local: Portaria',
            'Quem registrou respondeu que o problema não foi resolvido.',
            '',
            'Responda pelo painel.',
        ])]);
});
