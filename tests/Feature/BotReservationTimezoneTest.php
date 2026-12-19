<?php

use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;

/*
| The bot offers dates and periods in the condominium's zone (#37, #41).
| Clock frozen at 10:00 on 19/12/2026 in Sao Paulo (13:00 UTC), a Saturday.
*/

const RESIDENT_JID = '5541988887777@s.whatsapp.net';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));

    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->resident = User::factory()->create(['phone_number' => '+5541988887777']);
    Membership::factory()->resident()->create([
        'user_id' => $this->resident->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->area = CommonArea::factory()->create([
        'condominium_id' => $this->condo->id,
        'name' => 'Salão de festas',
        'booking_rules' => [
            'min_advance_hours' => 3,
            'requires_approval' => false,
            'slots' => [['label' => 'Noite', 'start' => '18:00', 'end' => '23:00']],
        ],
    ]);

    $this->whatsapp = fakeWhatsApp();
});

/**
 * Send the texts in order (after "oi", "2" and "1" for the area); returns
 * the bot's last message.
 */
function bookViaBot(string ...$texts): string
{
    foreach (['oi', '2', '1', ...$texts] as $text) {
        sendFromWhatsApp(RESIDENT_JID, $text, test()->condo, test()->whatsapp);
    }

    return end(test()->whatsapp->sent)['text'];
}

/** Go on with the conversation; returns the bot's last message. */
function residentSays(string ...$texts): string
{
    foreach ($texts as $text) {
        sendFromWhatsApp(RESIDENT_JID, $text, test()->condo, test()->whatsapp);
    }

    return end(test()->whatsapp->sent)['text'];
}

function setSlots(array $slots, int $minAdvanceHours = 3): void
{
    test()->area->update(['booking_rules' => ['min_advance_hours' => $minAdvanceHours, 'slots' => $slots]]);
}

it('books a period for today and stores the local time as the right instant', function () {
    bookViaBot('1', '1');

    $reservation = Reservation::sole();
    expect($reservation->start_time->utc()->format('Y-m-d H:i'))->toBe('2026-12-19 21:00')
        ->and($reservation->end_time->utc()->format('Y-m-d H:i'))->toBe('2026-12-20 02:00');
});

it('measures the minimum advance in the condominium zone', function () {
    // 12:30 local is 2.5h away: too soon for a 3h minimum; 13:30 is fine.
    setSlots([
        ['label' => 'Almoço', 'start' => '12:30', 'end' => '13:30'],
        ['label' => 'Tarde', 'start' => '13:30', 'end' => '17:00'],
    ]);

    expect(bookViaBot())->toContain('1 - Sáb 19/12 (Tarde)');
});

it('lists the periods of a day with more than one and books the chosen one', function () {
    setSlots([
        ['label' => 'Tarde', 'start' => '13:30', 'end' => '17:00'],
        ['label' => 'Noite', 'start' => '18:00', 'end' => '23:00'],
    ]);

    expect(bookViaBot('1'))->toContain("Períodos livres em Sáb 19/12:\n1 - Tarde (13:30–17:00)\n2 - Noite (18:00–23:00)");
    expect(residentSays('noite'))->toContain('Período: Noite (18:00–23:00)');

    residentSays('1');
    expect(Reservation::sole()->start_time->utc()->format('Y-m-d H:i'))->toBe('2026-12-19 21:00');
});

it('goes back from the summary to the periods and from the periods to the dates', function () {
    setSlots([
        ['label' => 'Tarde', 'start' => '13:30', 'end' => '17:00'],
        ['label' => 'Noite', 'start' => '18:00', 'end' => '23:00'],
    ]);

    bookViaBot('1', '2');

    expect(residentSays('voltar'))->toContain('Períodos livres em Sáb 19/12');
    expect(residentSays('voltar'))->toContain('datas livres');
});

it('ends a period that crosses midnight on the next day', function () {
    setSlots([['label' => 'Festa', 'start' => '20:00', 'end' => '02:00']]);

    expect(bookViaBot('1'))->toContain('Período: Festa (20:00–02:00)');
    residentSays('1');

    expect(Reservation::sole()->end_time->utc()->format('Y-m-d H:i'))->toBe('2026-12-20 05:00');
});

it('offers the dates of the condominium day late at night', function () {
    // 23:30 in Sao Paulo is already the 20th in UTC.
    $this->travelTo(CarbonImmutable::parse('2026-12-19 23:30', 'America/Sao_Paulo'));
    setSlots([['label' => 'Manhã', 'start' => '08:00', 'end' => '12:00']], minAdvanceHours: 0);

    expect(bookViaBot())->toContain('1 - Dom 20/12 (Manhã)');
});

it('accepts a typed date with a free period', function () {
    expect(bookViaBot('22/12'))->toContain('Data: Ter 22/12/2026');
});

it('rejects a typed date that does not exist', function () {
    expect(bookViaBot('31/02/2027'))->toContain('Opção inválida')
        ->and(Reservation::count())->toBe(0);
});

it('rejects a typed date with no free period', function () {
    expect(bookViaBot('18/12/2026'))->toContain('Não há período livre em 18/12/2026')
        ->and(Reservation::count())->toBe(0);
});

it('goes back to the area list when the area is deactivated before the date', function () {
    bookViaBot();
    $this->area->update(['is_active' => false]);

    expect(residentSays('1'))->toContain('Selecione a área desejada')
        ->and(Reservation::count())->toBe(0);
});

it('cancels at the summary without booking', function () {
    expect(bookViaBot('1', '2'))->toContain('1 - Registrar Ocorrência')
        ->and(Reservation::count())->toBe(0);
});

it('shows a reservation protocol in local time', function () {
    $reservation = Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->resident->id,
        'start_time' => CarbonImmutable::parse('2026-12-20 17:00', 'UTC'),
        'end_time' => CarbonImmutable::parse('2026-12-20 19:00', 'UTC'),
    ]);

    foreach (['oi', '3', $reservation->protocol] as $text) {
        sendFromWhatsApp(RESIDENT_JID, $text, $this->condo, $this->whatsapp);
    }

    // The protocol answer comes right before "anything else?".
    $texts = array_column($this->whatsapp->sent, 'text');
    expect($texts[count($texts) - 2])->toContain('Data: 20/12/2026 14:00');
});
