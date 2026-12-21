<?php

use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Enums\OccurrenceCategory;
use App\Models\BotConversation;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| #40: fixed categories with a default priority, the channel apart from
| the category, and the bot flow category -> description -> confirmation.
*/

const DORA_JID = '5541933332222@s.whatsapp.net';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    $this->condo = Condominium::factory()->create();
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->dora = User::factory()->create(['phone_number' => '+5541933332222']);
    Membership::factory()->resident()->create([
        'user_id' => $this->dora->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->whatsapp = fakeWhatsApp();
});

/** Send the texts in order and return only the replies to them. */
function doraSays(string ...$texts): array
{
    $before = count(test()->whatsapp->texts());
    foreach ($texts as $text) {
        sendFromWhatsApp(DORA_JID, $text, test()->condo, test()->whatsapp);
    }

    return array_slice(test()->whatsapp->texts(), $before);
}

describe('categories', function () {
    it('offers the residents every category but "Atendimento", in order', function () {
        expect(array_map(fn ($c) => $c->label(), OccurrenceCategory::forResidents()))
            ->toBe(['Manutenção', 'Limpeza', 'Barulho', 'Segurança', 'Vazamento', 'Áreas comuns', 'Outros'])
            ->and(OccurrenceCategory::SERVICE->label())->toBe('Atendimento');
    });

    test('default priority', function (OccurrenceCategory $category, string $priority) {
        expect($category->defaultPriority())->toBe($priority);
    })->with([
        'leak is high' => [OccurrenceCategory::LEAK, 'high'],
        'security is high' => [OccurrenceCategory::SECURITY, 'high'],
        'noise is medium' => [OccurrenceCategory::NOISE, 'medium'],
        'service is medium' => [OccurrenceCategory::SERVICE, 'medium'],
    ]);

    it('fills priority and title from the category when not given', function () {
        $occurrence = Occurrence::factory()->create([
            'category' => OccurrenceCategory::SECURITY,
            'priority' => null,
            'description' => "Portão da garagem\n aberto a noite toda",
        ]);

        expect($occurrence->fresh())
            ->priority->toBe('high')
            ->title->toBe('Portão da garagem aberto a noite toda');
    });

    it('titles an occurrence without a description with the category label', function () {
        expect(Occurrence::titleFor(OccurrenceCategory::LEAK, "  \n "))->toBe('Vazamento');
    });

    it('keeps a priority and a title that were given', function () {
        $occurrence = Occurrence::factory()->create([
            'category' => OccurrenceCategory::LEAK,
            'priority' => 'low',
            'title' => 'Pingando',
        ]);

        expect($occurrence->fresh())->priority->toBe('low')->title->toBe('Pingando');
    });

    it('cuts a long description in the title', function () {
        $title = Occurrence::titleFor(OccurrenceCategory::OTHER, str_repeat('palavra ', 20));

        expect(mb_strlen($title))->toBeLessThanOrEqual(Occurrence::TITLE_EXCERPT + 1)
            ->and($title)->toStartWith('palavra')->toEndWith('…');
    });

    it('accepts every category of the enum in the database', function () {
        foreach (OccurrenceCategory::cases() as $category) {
            Occurrence::factory()->create(['category' => $category]);
        }

        expect(Occurrence::count())->toBe(count(OccurrenceCategory::cases()));
    });

    it('refuses a category outside the list in the database', function () {
        $occurrence = Occurrence::factory()->create();

        expect(fn () => DB::table('occurrences')->where('id', $occurrence->id)->update(['category' => 'WhatsApp']))
            ->toThrow(QueryException::class);
    });

    it('shows category, label, title and channel to the panel', function () {
        Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'category' => OccurrenceCategory::COMMON_AREAS,
            'description' => 'Piscina suja',
        ]);

        actingAsSyndic($this->condo)
            ->getJson('/api/v1/occurrences')
            ->assertOk()
            ->assertJsonPath('data.0.category', 'common_areas')
            ->assertJsonPath('data.0.category_label', 'Áreas comuns')
            ->assertJsonPath('data.0.title', 'Piscina suja')
            ->assertJsonPath('data.0.channel', 'panel');
    });
});

describe('bot flow', function () {
    it('asks the category as a numbered list, without a title step', function () {
        $replies = doraSays('oi', '1');

        expect($replies[1])->toBe("*Nova Ocorrência*\nQual é o assunto? Responda com o número:\n1 - Manutenção\n2 - Limpeza\n3 - Barulho\n4 - Segurança\n5 - Vazamento\n6 - Áreas comuns\n7 - Outros");
    });

    it('registers after the confirmation, with protocol, status and the category priority', function () {
        $replies = doraSays('oi', '1', '4', 'Portão da garagem aberto', 'pular', 'sim');

        expect($replies[2])->toBe("*Segurança*\nAgora, descreva o que aconteceu em detalhes:")
            ->and($replies[4])->toContain("Assunto: Segurança\nDescrição: Portão da garagem aberto")
            ->toContain('1 - Confirmar')->toContain('2 - Cancelar')
            ->and($replies[5])->toContain('*Protocolo:* OC-1')->toContain('Assunto: Segurança')->toContain('Status: Aberta');

        expect(Occurrence::sole())
            ->category->toBe(OccurrenceCategory::SECURITY)
            ->channel->toBe('whatsapp')
            ->priority->toBe('high')
            // The category is already shown beside the title, so it is not repeated in it (FRONT #63).
            ->title->toBe('Portão da garagem aberto')
            ->description->toBe('Portão da garagem aberto')
            ->and(Occurrence::sole()->events()->sole()->type->value)->toBe('created');
    });

    it('picks the category by name', function () {
        doraSays('oi', '1', 'áreas', 'Academia sem luz', 'pular', '1');

        expect(Occurrence::sole()->category)->toBe(OccurrenceCategory::COMMON_AREAS)
            ->and(Occurrence::sole()->priority)->toBe('medium');
    });

    it('repeats the list on an invalid category', function () {
        doraSays('oi', '1');

        $replies = doraSays('9');

        expect($replies[0])->toBe('Opção inválida. Responda com o número de 1 a 7.')
            ->and($replies[1])->toContain('7 - Outros')
            ->and(BotConversation::sole())
            ->state->toBe(BotState::OCCURRENCE_CATEGORY)
            ->invalid_input_count->toBe(1);
    });

    it('does not offer "Atendimento" in the list', function () {
        doraSays('oi', '1');

        expect(doraSays('atendimento')[0])->toBe('Opção inválida. Responda com o número de 1 a 7.');
    });

    it('registers nothing when the resident cancels at the summary', function () {
        $replies = doraSays('oi', '1', '5', 'Água', 'pular', '2');

        expect($replies[5])->toBe('Tudo bem, cancelei. Nada foi registrado.')
            ->and($replies[6])->toContain('1 - Registrar Ocorrência')
            ->and(Occurrence::count())->toBe(0)
            ->and(BotConversation::whereNotNull('ended_at')->sole()->outcome)->toBe(ConversationOutcome::CANCELLED);
    });

    it('asks again on an answer that is neither confirm nor cancel', function () {
        doraSays('oi', '1', '5', 'Água', 'pular');

        expect(doraSays('talvez')[0])->toBe('Responda *1* para confirmar ou *2* para cancelar.')
            ->and(BotConversation::sole()->state)->toBe(BotState::OCCURRENCE_CONFIRM)
            ->and(Occurrence::count())->toBe(0);
    });

    it('lets the resident fix the description from the summary', function () {
        doraSays('oi', '1', '5', 'Água', 'pular');

        expect(doraSays('voltar')[0])->toContain('envie *uma foto*')
            ->and(doraSays('voltar')[0])->toBe('Agora, descreva o que aconteceu em detalhes:');

        $replies = doraSays('Água no teto do banheiro', 'pular', '1');

        expect($replies[1])->toContain('Descrição: Água no teto do banheiro')
            ->and(Occurrence::sole())
            ->category->toBe(OccurrenceCategory::LEAK)
            ->description->toBe('Água no teto do banheiro');
    });
});
