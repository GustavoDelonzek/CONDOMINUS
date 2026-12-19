<?php

use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;

/*
| The bot reads dates and times in the condominium's zone (#37).
| Clock frozen at 10:00 on 19/12/2026 in Sao Paulo (13:00 UTC).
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
        'booking_rules' => [
            'opens_at' => '08:00',
            'closes_at' => '22:00',
            'min_advance_hours' => 3,
            'max_duration_hours' => 2,
            'requires_approval' => false,
        ],
    ]);

    Redis::del('session:5541988887777');
    $this->whatsapp = fakeWhatsApp();
});

/**
 * Walk the reservation flow up to the date and time answers; returns the
 * bot's last message.
 */
function bookViaBot(string $date, ?string $time = null): string
{
    foreach (array_filter(['oi', '2', '1', $date, $time]) as $text) {
        sendFromWhatsApp(RESIDENT_JID, $text, test()->condo, test()->whatsapp);
    }

    return end(test()->whatsapp->sent)['text'];
}

it('books for today and stores the local time as the right instant', function () {
    bookViaBot('hoje', '14:00');

    $reservation = Reservation::sole();
    expect($reservation->start_time->utc()->format('Y-m-d H:i'))->toBe('2026-12-19 17:00')
        ->and($reservation->end_time->utc()->format('Y-m-d H:i'))->toBe('2026-12-19 19:00');
});

it('measures the minimum advance in the condominium zone', function () {
    // 12:30 local is 2.5h away: too soon for a 3h minimum.
    expect(bookViaBot('hoje', '12:30'))->toContain('3h de antecedência');

    // 13:30 local is 3.5h away: fine.
    sendFromWhatsApp(RESIDENT_JID, 'hoje', $this->condo, $this->whatsapp);
    sendFromWhatsApp(RESIDENT_JID, '13:30', $this->condo, $this->whatsapp);
    expect(Reservation::count())->toBe(1);
});

it('checks opening hours in the condominium zone', function () {
    // 21:00 + 2h ends after closing at 22:00.
    expect(bookViaBot('hoje', '21:00'))->toContain('funciona das 08:00 às 22:00')
        ->and(Reservation::count())->toBe(0);
});

it('rejects a date that does not exist', function () {
    expect(bookViaBot('31/02/2027'))->toContain('Data inválida')
        ->and(Reservation::count())->toBe(0);
});

it('rejects a date in the past', function () {
    expect(bookViaBot('18/12/2026'))->toContain('já passou');
});

it('rejects a time that already passed today', function () {
    expect(bookViaBot('hoje', '09:00'))->toContain('horário já passou');
});

it('rejects a time that does not exist', function () {
    expect(bookViaBot('20/12/2026', '25:00'))->toContain('Horário inválido');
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
