<?php

use App\Bot\BotState;
use App\Bot\Input;
use App\Bot\Options;
use App\Models\Block;
use App\Models\BotConversation;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Services\WhatsApp\EvolutionApiProvider;
use Carbon\CarbonImmutable;

/*
|--------------------------------------------------------------------------
| Global commands and the papercuts of #34 (#43, PR 3)
|--------------------------------------------------------------------------
*/

const CAIO_JID = '5541944443333@s.whatsapp.net';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    $this->condo = Condominium::factory()->create();
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->caio = User::factory()->create(['phone_number' => '+5541944443333']);
    Membership::factory()->resident()->create([
        'user_id' => $this->caio->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->whatsapp = fakeWhatsApp();
});

/** Send the texts in order and return only the replies to them. */
function caioSays(string ...$texts): array
{
    $before = count(test()->whatsapp->texts());
    foreach ($texts as $text) {
        sendFromWhatsApp(CAIO_JID, $text, test()->condo, test()->whatsapp);
    }

    return array_slice(test()->whatsapp->texts(), $before);
}

function caioSends(string $type, string $caption = ''): array
{
    $before = count(test()->whatsapp->texts());
    sendFromWhatsApp(CAIO_JID, $caption, test()->condo, test()->whatsapp, $type);

    return array_slice(test()->whatsapp->texts(), $before);
}

describe('cancel', function () {
    it('takes the next answer as a menu option right away', function () {
        CommonArea::factory()->create(['condominium_id' => $this->condo->id]);
        caioSays('oi', '2');

        $replies = caioSays('cancelar', '1');

        expect($replies[0])->toBe('Tudo bem, cancelei. Nada foi registrado.')
            ->and($replies[1])->toContain('1 - Registrar Ocorrência')
            ->and($replies[2])->toContain('Digite um título curto');
    });

    it('accepts "menu" and "0" too, ignoring case and accents', function () {
        caioSays('oi', '1');

        expect(caioSays('MENU')[0])->toBe('Tudo bem, cancelei. Nada foi registrado.');

        caioSays('3');
        expect(caioSays('0')[0])->toBe('Tudo bem, cancelei. Nada foi registrado.');
    });

    it('just shows the menu when no task was started', function () {
        caioSays('oi');

        expect(caioSays('sair'))->toHaveCount(1)
            ->and($this->whatsapp->lastText())->toContain('1 - Registrar Ocorrência');
    });

    it('leaves "anything else?" for the menu', function () {
        caioSays('oi', '3', 'OC-9');

        expect(caioSays('menu')[0])->toContain('1 - Registrar Ocorrência')
            ->and(caioSays('1')[0])->toContain('Digite um título curto');
    });
});

describe('voltar', function () {
    it('goes back one step in the occurrence flow and keeps going', function () {
        caioSays('oi', '1', 'Vazamento', 'Água');

        expect(caioSays('voltar')[0])->toBe('Agora, descreva o que aconteceu em detalhes:')
            ->and(caioSays('voltar')[0])->toContain('Digite um título curto');

        caioSays('Infiltração', 'Parede molhada', 'pular');
        expect(Occurrence::sole()->description)->toBe('[Infiltração] Parede molhada');
    });

    it('lists the areas again from the date step', function () {
        CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Churrasqueira']);
        caioSays('oi', '2', '1');

        expect(caioSays('voltar')[0])->toContain('1 - Churrasqueira');
    });

    it('goes back to the menu from the first step', function () {
        caioSays('oi', '1');

        $replies = caioSays('voltar');

        expect($replies[0])->toBe('Tudo bem, cancelei. Nada foi registrado.')
            ->and($replies[1])->toContain('1 - Registrar Ocorrência');
    });
});

it('hands over to a person from the middle of a flow', function () {
    caioSays('oi', '1', 'Vazamento');

    expect(caioSays('atendente')[0])->toContain('Atendimento Humano')
        ->and(BotConversation::sole()->outcome->value)->toBe('handoff')
        ->and(BotConversation::sole()->flow->value)->toBe('occurrence');
});

it('does not take a command inside a longer text', function () {
    caioSays('oi', '1');

    expect(caioSays('O síndico não responde')[0])->toBe('Agora, descreva o que aconteceu em detalhes:');
});

describe('media', function () {
    it('answers an audio instead of dropping it, and logs it', function () {
        caioSays('oi', '1');

        $replies = caioSends('audio');

        expect($replies)->toBe(['Ainda não entendo áudios, figurinhas, vídeos ou arquivos. Por favor, responda por texto.'])
            ->and(MessageLog::where('direction', 'inbound')->latest('id')->pluck('content'))->toContain('[audio]')
            ->and(BotConversation::sole()->invalid_input_count)->toBe(1)
            ->and(BotConversation::sole()->state)->toBe(BotState::OCCURRENCE_TITLE);
    });

    it('answers a sticker sent as the first message, then shows the menu', function () {
        $replies = caioSends('sticker');

        expect($replies[0])->toContain('Ainda não entendo')
            ->and($replies[1])->toContain('1 - Registrar Ocorrência');
    });

    it('takes a photo at the photo step and registers the occurrence', function () {
        caioSays('oi', '1', 'Vazamento', 'Água no teto');

        $replies = caioSends('image', 'olha só');

        expect($replies[0])->toContain('Ocorrência registrada com sucesso!')
            ->and(Occurrence::count())->toBe(1);
    });

    it('asks for a photo again when an audio arrives at the photo step', function () {
        caioSays('oi', '1', 'Vazamento', 'Água no teto');

        expect(caioSends('audio')[0])->toContain('Aqui só consigo receber uma foto')
            ->and(Occurrence::count())->toBe(0);
    });
});

it('shows the status in Portuguese', function () {
    caioSays('oi', '1', 'Vazamento', 'Água', 'pular');
    Occurrence::sole()->update(['status' => 'in_progress']);
    $area = CommonArea::factory()->create(['condominium_id' => $this->condo->id]);
    Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->caio->id,
        'unit_id' => $this->unit->id,
        'common_area_id' => $area->id,
        'status' => 'pending',
    ]);

    expect(caioSays('sim', '3', 'OC-1')[2])->toContain('Status: Em andamento')
        ->and(caioSays('sim', '3', 'RS-1')[2])->toContain('Status: Aguardando aprovação');
});

describe('options by name (#30)', function () {
    it('picks a menu option by its name', function () {
        caioSays('oi');

        expect(caioSays('Ocorrência')[0])->toContain('Digite um título curto');
    });

    it('picks an area by part of its name', function () {
        CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Churrasqueira']);
        CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Salão de festas']);

        expect(caioSays('oi', 'reserva', 'salao')[2])->toContain('Qual dia');
    });

    it('matches numbers, names, aliases and a single partial name', function () {
        $labels = ['Salão de festas', 'Salão de jogos', 'Piscina'];

        expect(Options::pick(new Input('2'), $labels))->toBe(1)
            ->and(Options::pick(new Input('4'), $labels))->toBeNull()
            ->and(Options::pick(new Input('PISCINA'), $labels))->toBe(2)
            ->and(Options::pick(new Input('jogos'), $labels))->toBe(1)
            ->and(Options::pick(new Input('salão'), $labels))->toBeNull() // two match
            ->and(Options::pick(new Input('pi'), $labels))->toBeNull() // too short
            ->and(Options::pick(new Input('nado'), $labels, [2 => ['nado']]))->toBe(2);
    });
});

describe('several units (#13)', function () {
    beforeEach(function () {
        $block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco B']);
        $this->second = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $block->id, 'number' => '202']);
        Membership::factory()->resident()->create([
            'user_id' => $this->caio->id,
            'condominium_id' => $this->condo->id,
            'unit_id' => $this->second->id,
        ]);
    });

    it('asks which unit before the menu, and registers for it', function () {
        $replies = caioSays('oi');
        expect($replies[0])->toContain('mais de uma unidade')->toContain('Bloco B - 202');

        $labels = explode("\n", $replies[0]);
        $choice = (string) collect($labels)->search(fn ($l) => str_contains($l, 'Bloco B - 202'));

        expect(caioSays($choice)[0])->toContain('1 - Registrar Ocorrência');

        caioSays('1', 'Vazamento', 'Água', 'pular');
        expect(Occurrence::sole()->unit_id)->toBe($this->second->id);
    });

    it('repeats the question on an invalid answer, and does not take "menu" for one', function () {
        caioSays('oi');

        expect(caioSays('9')[0])->toBe('Opção inválida. Responda com o número da unidade.')
            ->and(caioSays('menu')[0])->toBe('Opção inválida. Responda com o número da unidade.')
            ->and(BotConversation::sole()->unit_id)->toBeNull();
    });
});

describe('payload of non-text messages', function () {
    function evolutionPayload(array $message): array
    {
        return [
            'event' => 'messages.upsert',
            'data' => ['key' => ['remoteJid' => CAIO_JID, 'id' => 'M1'], 'message' => $message],
        ];
    }

    it('reads the kind of media and the caption', function () {
        $provider = new EvolutionApiProvider;

        expect($provider->extractPayloadData(evolutionPayload(['audioMessage' => ['seconds' => 3]])))
            ->type->toBe('audio')->text->toBe('')
            ->and($provider->extractPayloadData(evolutionPayload(['imageMessage' => ['caption' => 'vazamento']])))
            ->type->toBe('image')->text->toBe('vazamento')
            ->and($provider->extractPayloadData(evolutionPayload(['conversation' => 'oi'])))
            ->type->toBe('text')->text->toBe('oi');
    });

    it('ignores reactions and other events that are not messages', function () {
        $provider = new EvolutionApiProvider;

        expect($provider->extractPayloadData(evolutionPayload(['reactionMessage' => ['text' => '👍']])))->toBeNull()
            ->and($provider->extractPayloadData(evolutionPayload(['protocolMessage' => ['type' => 0]])))->toBeNull();
    });
});
