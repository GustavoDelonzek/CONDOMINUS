<?php

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Messages;
use App\Enums\OccurrenceEventType;
use App\Http\Services\OccurrenceService;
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
| "Meus pedidos" in the bot (#28), with what the resident may see (#70)
|--------------------------------------------------------------------------
*/

const MY_REQUESTS_JID = '5541977776666@s.whatsapp.net';
const MY_REQUESTS_TO = '5541977776666';
const MY_REQUESTS_SYNDIC_TO = '5541933332222';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    $this->condo = Condominium::factory()->create();
    $block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $block->id, 'number' => '101']);
    $this->fabio = User::factory()->create(['phone_number' => '+5541977776666']);
    Membership::factory()->resident()->create([
        'user_id' => $this->fabio->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->syndic = User::factory()->create(['phone_number' => '+5541933332222']);
    Membership::factory()->syndic()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
    ]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);
    $this->area = CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Salão de Festas']);
    $this->whatsapp = fakeWhatsApp();
});

/** Send the texts in order and return the bot's replies to Fábio only. */
function moradorSays(string ...$texts): array
{
    $before = count(myRequestsSentTo(MY_REQUESTS_TO));
    foreach ($texts as $text) {
        sendFromWhatsApp(MY_REQUESTS_JID, $text, test()->condo, test()->whatsapp);
    }

    return array_slice(array_column(myRequestsSentTo(MY_REQUESTS_TO), 'text'), $before);
}

/** @return list<array{instance: string, to: string, text: string, id: string}> */
function myRequestsSentTo(string $to): array
{
    return array_values(array_filter(test()->whatsapp->sent, fn (array $sent) => $sent['to'] === $to));
}

function moradorOccurrence(array $attributes = []): Occurrence
{
    return Occurrence::factory()->create([
        'condominium_id' => test()->condo->id,
        'user_id' => test()->fabio->id,
        'unit_id' => test()->unit->id,
        'title' => 'Vazamento: Água no teto da garagem',
        'status' => 'open',
        ...$attributes,
    ]);
}

function moradorReservation(array $attributes = []): Reservation
{
    return Reservation::factory()->create([
        'condominium_id' => test()->condo->id,
        'user_id' => test()->fabio->id,
        'unit_id' => test()->unit->id,
        'common_area_id' => test()->area->id,
        'start_time' => CarbonImmutable::parse('2026-12-26 18:00', 'America/Sao_Paulo'),
        'end_time' => CarbonImmutable::parse('2026-12-26 23:00', 'America/Sao_Paulo'),
        'status' => 'confirmed',
        ...$attributes,
    ]);
}

function myRequestsOccurrenceService(): OccurrenceService
{
    return app(OccurrenceService::class);
}

describe('the list', function () {
    it('replaces "Consultar protocolo" in the menu', function () {
        $menu = moradorSays('oi')[0];

        expect($menu)->toContain('3 - Meus Pedidos')->not->toContain('Consultar Protocolo')
            ->and(moradorSays('pedidos')[0])->toStartWith('*Meus pedidos*');
    });

    it('shows the latest occurrences and the next reservations, with protocol and status in Portuguese', function () {
        $occurrence = moradorOccurrence();
        myRequestsOccurrenceService()->updateStatus($occurrence, [
            'membership' => Membership::where('user_id', $this->syndic->id)->sole(),
            'status' => 'in_progress',
            'admin_response' => 'O encanador vem amanhã às 9h.',
        ]);
        moradorReservation();

        $list = moradorSays('oi', '3')[1];

        expect($list)->toBe(implode("\n", [
            '*Meus pedidos*',
            '',
            '*Ocorrências*',
            '1 - OC-1 · Vazamento: Água no teto da garagem',
            '     Em andamento · Síndico: "O encanador vem amanhã às 9h."',
            '',
            '*Próximas reservas*',
            '2 - RS-1 · Salão de Festas',
            '     Sáb 26/12 18:00–23:00 · Confirmada',
            '',
            'Responda com o número de um pedido para ver o andamento, adicionar informação ou cancelar uma reserva. Também pode digitar um protocolo (ex.: OC-42 ou RS-17).',
        ]))->and(BotConversation::open()->sole())
            ->state->toBe(BotState::MY_REQUESTS)
            ->flow->toBe(BotFlow::MY_REQUESTS);
    });

    it('lists at most five occurrences, newest first, and only reservations not over yet', function () {
        foreach (range(1, 6) as $day) {
            $this->travelTo(CarbonImmutable::parse("2026-12-0{$day} 10:00", 'America/Sao_Paulo'));
            moradorOccurrence(['title' => "Ocorrência do dia {$day}"]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
        moradorReservation([
            'start_time' => CarbonImmutable::parse('2026-12-10 18:00', 'America/Sao_Paulo'),
            'end_time' => CarbonImmutable::parse('2026-12-10 23:00', 'America/Sao_Paulo'),
            'status' => 'completed',
        ]);

        $list = moradorSays('oi', '3')[1];

        expect($list)->toContain('1 - OC-6 ')->toContain('5 - OC-2 ')->not->toContain('OC-1 ')
            ->not->toContain('RS-1 ')->toContain('Nenhuma reserva futura.');
    });

    it('lists active reservations before denied or canceled ones', function () {
        foreach (range(20, 25) as $day) {
            moradorReservation([
                'start_time' => CarbonImmutable::parse("2026-12-{$day} 18:00", 'America/Sao_Paulo'),
                'end_time' => CarbonImmutable::parse("2026-12-{$day} 23:00", 'America/Sao_Paulo'),
                'status' => $day % 2 ? 'denied' : 'canceled',
            ]);
        }
        moradorReservation(['status' => 'pending']);

        $list = moradorSays('oi', '3')[1];

        expect($list)->toContain("1 - RS-7 · Salão de Festas\n     Sáb 26/12 18:00–23:00 · Aguardando aprovação")
            ->toContain('5 - RS-4 ')->not->toContain('RS-5 ');
    });

    it('never shows requests of another resident nor of another condominium', function () {
        $neighbour = User::factory()->create();
        Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $neighbour->id, 'title' => 'Segredo do vizinho']);
        Reservation::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $neighbour->id, 'common_area_id' => $this->area->id]);
        $other = Condominium::factory()->create();
        Occurrence::factory()->create(['condominium_id' => $other->id, 'user_id' => $this->fabio->id, 'title' => 'Outro condomínio']);

        $list = moradorSays('oi', '3')[1];

        expect($list)->toContain('Nenhuma ocorrência registrada.')->toContain('Nenhuma reserva futura.')
            ->not->toContain('Segredo do vizinho')->not->toContain('Outro condomínio')
            ->toContain('digite o protocolo');
    });

    it('never shows an internal note nor the record of a notice', function () {
        $occurrence = moradorOccurrence();
        $occurrence->events()->create([
            'condominium_id' => $this->condo->id,
            'type' => OccurrenceEventType::INTERNAL_NOTE,
            'actor_type' => 'syndic',
            'body' => 'Morador reclama demais, NOTA INTERNA',
        ]);
        myRequestsOccurrenceService()->recordNotification($occurrence, false, [], reason: 'send_failed', error: 'RuntimeException: token XYZ');

        $replies = moradorSays('oi', '3', '1');

        expect(implode("\n", $replies))->not->toContain('NOTA INTERNA')->not->toContain('XYZ')
            ->not->toContain('notific')
            ->and($replies[1])->toContain('     Aberta')->not->toContain('Síndico:')
            ->and($replies[2])->toContain('Andamento:')->toContain('– Registrada');
    });
});

describe('by protocol', function () {
    it('finds the resident\'s own request by protocol typed in the list', function () {
        moradorOccurrence(['status' => 'closed']);

        $replies = moradorSays('oi', '3', 'oc 1');

        expect($replies[2])->toContain('*Ocorrência OC-1*')->toContain('Status: Encerrada')
            ->and($replies[3])->toBe(Messages::ANYTHING_ELSE);
    });

    it('answers "not found" for another resident\'s or another condominium\'s protocol', function () {
        Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => User::factory()->create()->id]);
        Reservation::factory()->create(['condominium_id' => Condominium::factory()->create()->id, 'user_id' => $this->fabio->id]);

        expect(moradorSays('oi', '3', 'OC-1')[2])->toStartWith('Protocolo não encontrado.')
            ->and(moradorSays('RS-1')[0])->toStartWith('Protocolo não encontrado.')
            ->and(BotConversation::open()->sole()->invalid_input_count)->toBe(2);
    });

    it('still answers a conversation saved in the old "Consultar protocolo" step', function () {
        moradorOccurrence(['status' => 'closed']);
        BotConversation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->fabio->id,
            'unit_id' => $this->unit->id,
            'phone' => MY_REQUESTS_TO,
            'state' => BotState::PROTOCOL_QUERY,
            'flow' => BotFlow::PROTOCOL,
        ]);

        expect(moradorSays('OC-1')[0])->toContain('*Ocorrência OC-1*');
    });
});

describe('adding information to an occurrence', function () {
    it('records resident_info in the timeline and tells the syndic', function () {
        $occurrence = moradorOccurrence(['category' => App\Enums\OccurrenceCategory::LEAK, 'description' => 'Água no teto da garagem']);

        $replies = moradorSays('oi', '3', '1', '1', 'Agora está pingando também na vaga 12.');

        $event = $occurrence->events()->where('type', OccurrenceEventType::RESIDENT_INFO)->sole();
        expect($replies[2])->toContain('1 - Adicionar informação')->toContain('2 - Voltar para a lista')
            ->and($replies[3])->toContain('Adicionar informação – OC-1')
            ->and($replies[4])->toBe("Informação adicionada à ocorrência *OC-1*.\nO síndico será avisado.\nStatus: Aberta")
            ->and($replies[5])->toBe(Messages::ANYTHING_ELSE)
            ->and($event->body)->toBe('Agora está pingando também na vaga 12.')
            ->and($event->actor_type->value)->toBe('resident')
            ->and($event->actor_user_id)->toBe($this->fabio->id)
            ->and(array_column(myRequestsSentTo(MY_REQUESTS_SYNDIC_TO), 'text'))->toBe([
                "*Nova informação na ocorrência OC-1*\nAssunto: Vazamento\nUnidade: Bloco A - 101\n"
                ."\"Agora está pingando também na vaga 12.\"\n\nResponda pelo painel.",
            ])
            ->and(BotConversation::whereNotNull('ended_at')->sole())
            ->flow->toBe(BotFlow::MY_REQUESTS)
            ->outcome->toBe(ConversationOutcome::COMPLETED);
    });

    it('refuses a text longer than the limit, and records nothing', function () {
        $occurrence = moradorOccurrence();
        moradorSays('oi', '3', '1', '1');

        expect(moradorSays(str_repeat('a', App\Bot\Handlers\MyRequestsHandler::MAX_INFO_LENGTH + 1))[0])
            ->toBe('Texto muito longo. Envie no máximo 1000 caracteres.')
            ->and($occurrence->events()->where('type', OccurrenceEventType::RESIDENT_INFO)->count())->toBe(0)
            ->and(myRequestsSentTo(MY_REQUESTS_SYNDIC_TO))->toBe([])
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::MY_REQUESTS_INFO);
    });

    it('shows what the resident added in the progress of the occurrence', function () {
        moradorOccurrence();
        moradorSays('oi', '3', '1', '1', 'Mais detalhes', 'sim');

        expect(moradorSays('3', '1')[1])->toContain('– Você: "Mais detalhes"');
    });

    it('offers no action on a closed occurrence', function () {
        moradorOccurrence(['status' => 'closed']);

        $replies = moradorSays('oi', '3', '1');

        expect($replies[2])->not->toContain('Adicionar informação')
            ->and($replies[3])->toBe(Messages::ANYTHING_ELSE);
    });

    it('refuses the information when the occurrence was closed meanwhile', function () {
        $occurrence = moradorOccurrence();
        moradorSays('oi', '3', '1', '1');
        $occurrence->update(['status' => 'closed']);

        expect(moradorSays('Mais uma coisa')[0])->toBe('A ocorrência *OC-1* foi encerrada e não recebe mais informações.')
            ->and($occurrence->events()->where('type', OccurrenceEventType::RESIDENT_INFO)->count())->toBe(0);
    });

    it('goes back one step with "voltar"', function () {
        moradorOccurrence();
        moradorSays('oi', '3', '1', '1');

        expect(moradorSays('voltar')[0])->toContain('*Ocorrência OC-1*')->toContain('1 - Adicionar informação')
            ->and(moradorSays('voltar')[0])->toStartWith('*Meus pedidos*');
    });

    it('takes "cancelar" as back to the menu', function () {
        moradorOccurrence();
        moradorSays('oi', '3', '1');

        expect(moradorSays('cancelar')[0])->toBe(Messages::CANCELLED);
    });
});

describe('cancelling a reservation', function () {
    it('cancels the resident\'s own reservation after a confirmation', function () {
        $reservation = moradorReservation(['status' => 'pending']);

        $replies = moradorSays('oi', '3', '1', '1', '1');

        expect($replies[2])->toContain('*Reserva RS-1* — Salão de Festas')
            ->toContain('Data: Sáb 26/12/2026, 18:00–23:00')
            ->toContain('Status: Aguardando aprovação')
            ->toContain('1 - Cancelar reserva')
            ->and($replies[3])->toContain('Confirma o cancelamento?')
            ->and($replies[4])->toBe("Reserva *RS-1* cancelada.\nStatus: Cancelada")
            ->and($reservation->fresh())
            ->status->toBe('canceled')
            ->canceled_by->toBe($this->fabio->id)
            // The bot already answered: no notice on top (#16).
            ->and(myRequestsSentTo(MY_REQUESTS_TO))->toHaveCount(6);
    });

    it('reads "cancelar" as the option, and asks for the number at the confirmation', function () {
        $reservation = moradorReservation();
        moradorSays('oi', '3', '1');

        expect(moradorSays('cancelar')[0])->toContain('Confirma o cancelamento?')
            ->and(moradorSays('cancelar')[0])->toBe('Responda *1* para cancelar a reserva ou *2* para mantê-la.')
            ->and($reservation->fresh()->status)->toBe('confirmed');
    });

    it('keeps the reservation on "não"', function () {
        $reservation = moradorReservation();

        expect(moradorSays('oi', '3', '1', '1', 'não')[4])->toBe('Tudo bem, a reserva *RS-1* continua como está.')
            ->and($reservation->fresh()->status)->toBe('confirmed');
    });

    it('does not offer to cancel a confirmed reservation too close to its start', function () {
        moradorReservation([
            'start_time' => CarbonImmutable::parse('2026-12-20 18:00', 'America/Sao_Paulo'),
            'end_time' => CarbonImmutable::parse('2026-12-20 23:00', 'America/Sao_Paulo'),
        ]);

        $replies = moradorSays('oi', '3', '1');

        expect($replies[2])->toContain('pelo menos 48h de antecedência')->not->toContain('Cancelar reserva')
            ->and($replies[3])->toBe(Messages::ANYTHING_ELSE);
    });

    it('refuses when the syndic decided in the meantime', function () {
        $reservation = moradorReservation(['status' => 'pending']);
        moradorSays('oi', '3', '1', '1');
        $reservation->update(['status' => 'denied']);

        expect(moradorSays('1')[0])->toBe('Não foi possível cancelar: Essa reserva não pode mais ser cancelada.')
            ->and($reservation->fresh()->status)->toBe('denied');
    });

    it('shows why the syndic denied a reservation', function () {
        moradorReservation(['status' => 'denied', 'decision_reason' => 'Salão em manutenção.']);

        $replies = moradorSays('oi', '3', '1');

        expect($replies[2])->toBe(implode("\n", [
            '*Reserva RS-1* — Salão de Festas',
            'Data: Sáb 26/12/2026, 18:00–23:00',
            'Status: Recusada',
            'Motivo: "Salão em manutenção."',
        ]));
    });

    it('cannot cancel another resident\'s reservation by protocol', function () {
        $reservation = Reservation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => User::factory()->create()->id,
            'common_area_id' => $this->area->id,
        ]);

        expect(moradorSays('oi', '3', 'RS-1', '1')[2])->toStartWith('Protocolo não encontrado.')
            ->and($reservation->fresh()->status)->toBe('pending');
    });
});
