<?php

use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Short protocol per condominium and lookup restricted to the resident (#35).
*/

const ANA_JID = '5541999998888@s.whatsapp.net';

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->ana = User::factory()->create(['phone_number' => '+5541999998888']);
    Membership::factory()->resident()->create([
        'user_id' => $this->ana->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->whatsapp = fakeWhatsApp();
});

function anaSays(string ...$texts): void
{
    foreach ($texts as $text) {
        sendFromWhatsApp(ANA_JID, $text, test()->condo, test()->whatsapp);
    }
}

/** The bot's answer to the protocol lookup in "Meus pedidos" (#28), without "anything else?". */
function lookupAnswer(): string
{
    $texts = array_values(array_filter(
        test()->whatsapp->texts(),
        fn (string $text) => $text !== App\Bot\Messages::ANYTHING_ELSE,
    ));

    return $texts[count($texts) - 1];
}

describe('numbering', function () {
    it('numbers each kind in sequence, per condominium', function () {
        $other = Condominium::factory()->create();

        $a1 = Occurrence::factory()->create(['condominium_id' => $this->condo->id]);
        $a2 = Occurrence::factory()->create(['condominium_id' => $this->condo->id]);
        $b1 = Occurrence::factory()->create(['condominium_id' => $other->id]);
        $r1 = Reservation::factory()->create(['condominium_id' => $this->condo->id]);

        expect([$a1->number, $a2->number, $b1->number, $r1->number])->toBe([1, 2, 1, 1])
            ->and($a2->protocol)->toBe('OC-2')
            ->and($r1->protocol)->toBe('RS-1');
    });

    it('gives the number back when the creating transaction rolls back', function () {
        try {
            DB::transaction(function () {
                Occurrence::factory()->create(['condominium_id' => $this->condo->id]);
                throw new RuntimeException('abort');
            });
        } catch (RuntimeException) {
        }

        expect(Occurrence::factory()->create(['condominium_id' => $this->condo->id])->number)->toBe(1);
    });

    it('shows the protocol in the panel listings', function () {
        Occurrence::factory()->create(['condominium_id' => $this->condo->id]);

        actingAsSyndic($this->condo)
            ->getJson('/api/v1/occurrences')
            ->assertOk()
            ->assertJsonPath('data.0.protocol', 'OC-1')
            ->assertJsonPath('data.0.number', 1);
    });
});

describe('bot', function () {
    it('gives the short protocol when an occurrence is registered', function () {
        anaSays('oi', '1', 'Vazamento', 'Água no teto da garagem', 'pular', '1');

        expect(implode("\n", $this->whatsapp->texts()))->toContain('*Protocolo:* OC-1')
            ->not->toContain(Occurrence::sole()->id);
    });

    it('finds the resident\'s own occurrence by protocol, typed loosely', function () {
        Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->ana->id,
            'description' => 'Lâmpada queimada no hall',
        ]);

        anaSays('oi', '3', 'oc1');

        expect(lookupAnswer())->toContain('*Ocorrência OC-1*')->toContain('Lâmpada queimada no hall')->toContain('Status: Aberta');
    });

    it('does not show another resident\'s protocol', function () {
        Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => User::factory()->create()->id,
            'description' => 'Segredo do vizinho',
        ]);

        anaSays('oi', '3', 'OC-1');

        expect(lookupAnswer())->toStartWith('Protocolo não encontrado.');
    });

    it('does not show another resident\'s reservation', function () {
        Reservation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => User::factory()->create()->id,
        ]);

        anaSays('oi', '3', 'RS-1');

        expect(lookupAnswer())->toStartWith('Protocolo não encontrado.');
    });

    it('ignores a number given by the caller', function () {
        Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'number' => 5]);

        expect(Occurrence::factory()->create(['condominium_id' => $this->condo->id])->number)->toBe(2);
    });

    it('does not show a protocol of another condominium', function () {
        Occurrence::factory()->create([
            'condominium_id' => Condominium::factory()->create()->id,
            'user_id' => $this->ana->id,
        ]);

        anaSays('oi', '3', 'OC-1');

        expect(lookupAnswer())->toStartWith('Protocolo não encontrado.');
    });

    it('does not accept the UUID any more', function () {
        $occurrence = Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $this->ana->id]);

        anaSays('oi', '3', $occurrence->id);

        expect($this->whatsapp->lastText())->toContain('Opção inválida')->toContain('protocolo completo');
    });

    it('shows a reservation without crashing on its dates', function () {
        Reservation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->ana->id,
            'start_time' => CarbonImmutable::parse('2026-12-20 17:00', 'UTC'),
        ]);

        anaSays('oi', '3', 'RS-1');

        expect(lookupAnswer())->toContain('*Reserva RS-1*')->toContain('Data: Dom 20/12/2026, 14:00–16:00');
    });

    it('reads a bare number as a position of the list (#28)', function () {
        Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $this->ana->id]);
        Reservation::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $this->ana->id]);

        anaSays('oi', '3', '2');

        expect(lookupAnswer())->toContain('*Reserva RS-1*')->not->toContain('OC-1');
    });
});
