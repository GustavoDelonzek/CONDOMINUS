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
            ->and($replies[2])->toContain('Qual é o assunto?');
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
            ->and(caioSays('1')[0])->toContain('Qual é o assunto?');
    });
});

describe('voltar', function () {
    it('goes back one step in the occurrence flow and keeps going', function () {
        caioSays('oi', '1', 'Vazamento', 'Água');

        expect(caioSays('voltar')[0])->toBe('Agora, descreva o que aconteceu em detalhes:')
            ->and(caioSays('voltar')[0])->toContain('Qual é o assunto?');

        caioSays('Limpeza', 'Lixo no hall', '1');
        expect(Occurrence::sole())
            ->category->value->toBe('cleaning')
            ->description->toBe('Lixo no hall');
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

it('leaves the flow for a message to the syndic from the middle of it (#12)', function () {
    caioSays('oi', '1', 'Vazamento');

    $replies = caioSays('atendente');

    expect($replies[0])->toBe('Tudo bem, cancelei. Nada foi registrado.')
        ->and($replies[1])->toContain('Escreva sua mensagem para o síndico')
        ->and(BotConversation::whereNotNull('ended_at')->sole())
        ->outcome->value->toBe('handoff')
        ->flow->value->toBe('occurrence')
        ->and(BotConversation::open()->sole())
        ->state->toBe(BotState::SYNDIC_MESSAGE)
        ->flow->value->toBe('handoff');
});

it('does not take a command inside a longer text', function () {
    caioSays('oi', '1', 'Barulho');

    expect(caioSays('O síndico não responde')[0])->toContain('Confira sua ocorrência');
});

describe('media', function () {
    it('answers an audio instead of dropping it, and logs it', function () {
        caioSays('oi', '1');

        $replies = caioSends('audio');

        expect($replies)->toBe(['Ainda não entendo áudios, figurinhas, vídeos ou arquivos. Por favor, responda por texto.'])
            ->and(MessageLog::where('direction', 'inbound')->latest('id')->pluck('content'))->toContain('[audio]')
            ->and(BotConversation::sole()->invalid_input_count)->toBe(1)
            ->and(BotConversation::sole()->state)->toBe(BotState::OCCURRENCE_CATEGORY);
    });

    it('answers a sticker sent as the first message, then shows the menu', function () {
        $replies = caioSends('sticker');

        expect($replies[0])->toContain('Ainda não entendo')
            ->and($replies[1])->toContain('1 - Registrar Ocorrência');
    });

    // #40: the photo step waits for #11, out of the flow until then.
    it('does not take a photo while photos are not stored', function () {
        caioSays('oi', '1', 'Vazamento', 'Água no teto');

        expect(caioSends('image')[0])->toContain('Ainda não entendo')
            ->and(BotConversation::sole()->state)->toBe(BotState::OCCURRENCE_CONFIRM)
            ->and(Occurrence::count())->toBe(0);
    });

    it('moves on to the summary from the photo step kept for #11', function () {
        caioSays('oi', '1', 'Vazamento', 'Água no teto');
        BotConversation::sole()->update(['state' => BotState::OCCURRENCE_PHOTO]);

        expect(caioSends('image', 'olha só')[0])->toContain('Confira sua ocorrência')
            ->and(BotConversation::sole()->state)->toBe(BotState::OCCURRENCE_CONFIRM);
    });

    it('asks for a photo again when an audio arrives at the photo step', function () {
        caioSays('oi', '1', 'Vazamento', 'Água no teto');
        BotConversation::sole()->update(['state' => BotState::OCCURRENCE_PHOTO]);

        expect(caioSends('audio')[0])->toContain('Aqui só consigo receber uma foto')
            ->and(Occurrence::count())->toBe(0);
    });
});

it('shows the status in Portuguese', function () {
    caioSays('oi', '1', 'Vazamento', 'Água', '1');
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

        expect(caioSays('Ocorrência')[0])->toContain('Qual é o assunto?');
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
            ->and(Options::pick(new Input('cina'), $labels))->toBeNull() // middle of a word
            ->and(Options::pick(new Input('festa'), $labels))->toBe(0)
            ->and(Options::pick(new Input('Salão de f'), $labels))->toBe(0)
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

        caioSays('1', 'Vazamento', 'Água', '1');
        expect(Occurrence::sole()->unit_id)->toBe($this->second->id);
    });

    it('repeats the question on an invalid answer', function () {
        caioSays('oi');

        expect(caioSays('9')[0])->toBe('Opção inválida. Responda com o número da unidade.')
            ->and(BotConversation::sole()->unit_id)->toBeNull();
    });

    it('asks again on "menu" or "voltar", without counting an error', function () {
        caioSays('oi');

        expect(caioSays('menu')[0])->toContain('mais de uma unidade')
            ->and(caioSays('voltar')[0])->toContain('mais de uma unidade')
            ->and(BotConversation::sole())
            ->invalid_input_count->toBe(0)
            ->state->toBe(BotState::UNIT_CHOICE);
    });

    it('accepts the unit number as the answer', function () {
        $this->unit->update(['number' => '101']);
        caioSays('oi');

        caioSays('202');

        expect(BotConversation::sole()->unit_id)->toBe($this->second->id);
    });

    it('does not offer a unit that was removed', function () {
        $this->second->delete();

        expect(caioSays('oi')[0])->toContain('1 - Registrar Ocorrência')
            ->and(BotConversation::sole()->unit_id)->toBe($this->unit->id);
    });

    it('refuses a unit removed after the question', function () {
        caioSays('oi');
        Unit::query()->delete();

        expect(caioSays('1')[0])->toBe('Opção inválida. Responda com o número da unidade.');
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

    it('unwraps disappearing and view-once messages', function () {
        $provider = new EvolutionApiProvider;

        expect($provider->extractPayloadData(evolutionPayload(['ephemeralMessage' => ['message' => ['extendedTextMessage' => ['text' => 'oi']]]])))
            ->type->toBe('text')->text->toBe('oi')
            ->and($provider->extractPayloadData(evolutionPayload(['viewOnceMessageV2' => ['message' => ['imageMessage' => ['caption' => 'foto']]]])))
            ->type->toBe('image')->text->toBe('foto')
            ->and($provider->extractPayloadData(evolutionPayload(['documentWithCaptionMessage' => ['message' => ['documentMessage' => ['caption' => 'boleto']]]])))
            ->type->toBe('document')->text->toBe('boleto');
    });

    it('reads the text next to an empty conversation field', function () {
        expect((new EvolutionApiProvider)->extractPayloadData(evolutionPayload(['conversation' => '', 'extendedTextMessage' => ['text' => 'oi']])))
            ->type->toBe('text')->text->toBe('oi');
    });

    it('ignores status updates and channels', function () {
        $provider = new EvolutionApiProvider;
        $payload = evolutionPayload(['imageMessage' => []]);

        foreach (['status@broadcast', '120363000000000000@newsletter'] as $jid) {
            data_set($payload, 'data.key.remoteJid', $jid);
            expect($provider->extractPayloadData($payload))->toBeNull();
        }
    });

    it('ignores reactions and other events that are not messages', function () {
        $provider = new EvolutionApiProvider;

        expect($provider->extractPayloadData(evolutionPayload(['reactionMessage' => ['text' => '👍']])))->toBeNull()
            ->and($provider->extractPayloadData(evolutionPayload(['protocolMessage' => ['type' => 0]])))->toBeNull();
    });
});
