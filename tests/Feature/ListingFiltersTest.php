<?php

use App\Enums\OccurrenceCategory;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use Carbon\CarbonImmutable;

/*
| #53: filters, search and counts on the server for the occurrence inbox and
| the reservation list. Counts follow every filter except the status, and
| never include rows of another condominium.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->other = Condominium::factory()->create();
    $this->client = actingAsSyndic($this->condo);
});

function occurrenceIn(Condominium $condo, array $attributes = []): Occurrence
{
    return Occurrence::factory()->create(array_merge(['condominium_id' => $condo->id], $attributes));
}

function reservationIn(Condominium $condo, array $attributes = []): Reservation
{
    return Reservation::factory()->create(array_merge(['condominium_id' => $condo->id], $attributes));
}

function listedIds($response): array
{
    return collect($response->json('data'))->pluck('id')->sort()->values()->all();
}

/*
|--------------------------------------------------------------------------
| Occurrences
|--------------------------------------------------------------------------
*/

test('occurrences filter by category, priority and unit', function () {
    $unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);

    $match = occurrenceIn($this->condo, ['category' => OccurrenceCategory::LEAK, 'priority' => 'low', 'unit_id' => $unit->id]);
    occurrenceIn($this->condo, ['category' => OccurrenceCategory::LEAK, 'priority' => 'high', 'unit_id' => $unit->id]);
    occurrenceIn($this->condo, ['category' => OccurrenceCategory::NOISE, 'priority' => 'low', 'unit_id' => $unit->id]);
    occurrenceIn($this->condo, ['category' => OccurrenceCategory::LEAK, 'priority' => 'low']);

    $response = $this->client
        ->getJson("/api/v1/occurrences?category=leak&priority=low&unit_id={$unit->id}")
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect(listedIds($response))->toBe([$match->id]);
});

test('occurrences reject an unknown category and an inverted period', function () {
    $this->client->getJson('/api/v1/occurrences?category=WhatsApp')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('category');

    $this->client->getJson('/api/v1/occurrences?date_from=2026-12-10&date_to=2026-12-01')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('date_to');
});

test('occurrence period uses whole days in the condominium time zone', function () {
    // 19/12 in São Paulo (UTC-3) runs from 03:00 UTC on 19/12 to 03:00 UTC on 20/12.
    $inside = occurrenceIn($this->condo, ['created_at' => CarbonImmutable::parse('2026-12-19 03:00:00', 'UTC')]);
    $lastMinute = occurrenceIn($this->condo, ['created_at' => CarbonImmutable::parse('2026-12-20 02:59:00', 'UTC')]);
    occurrenceIn($this->condo, ['created_at' => CarbonImmutable::parse('2026-12-19 02:59:00', 'UTC')]);
    occurrenceIn($this->condo, ['created_at' => CarbonImmutable::parse('2026-12-20 03:00:00', 'UTC')]);

    $response = $this->client
        ->getJson('/api/v1/occurrences?date_from=2026-12-19&date_to=2026-12-19')
        ->assertOk()
        ->assertJsonPath('meta.total', 2);

    expect(listedIds($response))->toBe(collect([$inside->id, $lastMinute->id])->sort()->values()->all());
});

test('occurrences treat cleared filters sent as empty strings as no filter', function () {
    occurrenceIn($this->condo);
    occurrenceIn($this->condo);

    $this->client
        ->getJson('/api/v1/occurrences?status=&category=&priority=&unit_id=&date_from=&date_to=&search=&sort=')
        ->assertOk()
        ->assertJsonPath('meta.total', 2);
});

test('occurrence period accepts date_to alone', function () {
    $before = occurrenceIn($this->condo, ['created_at' => CarbonImmutable::parse('2026-12-10 12:00', 'America/Sao_Paulo')]);
    occurrenceIn($this->condo, ['created_at' => CarbonImmutable::parse('2026-12-11 12:00', 'America/Sao_Paulo')]);

    $this->client->getJson('/api/v1/occurrences?date_to=2026-12-10')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $before->id);
});

test('occurrence search accepts the protocol with or without prefix', function (string $search) {
    occurrenceIn($this->condo, ['description' => 'Primeira']);
    $second = occurrenceIn($this->condo, ['description' => 'Segunda']);
    // Same number in another condominium: never listed.
    occurrenceIn($this->other);
    occurrenceIn($this->other);

    expect($second->number)->toBe(2);

    $this->client
        ->getJson('/api/v1/occurrences?search='.urlencode($search))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $second->id);
})->with(['OC-2', 'oc2', '#2', '2']);

test('occurrence search with the reservation prefix does not match by number', function () {
    occurrenceIn($this->condo, ['description' => 'Portão']);

    $this->client
        ->getJson('/api/v1/occurrences?search=RS-1')
        ->assertOk()
        ->assertJsonPath('meta.total', 0);
});

test('occurrence search matches title and description, case insensitive', function () {
    $byTitle = occurrenceIn($this->condo, ['title' => 'Vazamento na garagem', 'description' => 'Pinga muito']);
    $byDescription = occurrenceIn($this->condo, ['title' => 'Outro assunto', 'description' => 'Água na GARAGEM']);
    occurrenceIn($this->condo, ['title' => 'Barulho', 'description' => 'Festa até tarde']);
    occurrenceIn($this->other, ['title' => 'Garagem', 'description' => 'Garagem']);

    $response = $this->client
        ->getJson('/api/v1/occurrences?search=garagem')
        ->assertOk()
        ->assertJsonPath('meta.total', 2);

    expect(listedIds($response))->toBe(collect([$byTitle->id, $byDescription->id])->sort()->values()->all());
});

test('occurrence search treats % and _ as plain text', function () {
    $percent = occurrenceIn($this->condo, ['title' => 'Desconto de 50% no salão']);
    occurrenceIn($this->condo, ['title' => 'Desconto de 50 reais']);

    $this->client
        ->getJson('/api/v1/occurrences?search='.urlencode('50%'))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $percent->id);
});

test('occurrences are ordered by age, newest first unless oldest is asked', function () {
    $old = occurrenceIn($this->condo, ['created_at' => now()->subDays(5)]);
    $new = occurrenceIn($this->condo, ['created_at' => now()->subDay()]);
    $middle = occurrenceIn($this->condo, ['created_at' => now()->subDays(3)]);

    $this->client->getJson('/api/v1/occurrences')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$new->id, $middle->id, $old->id]);

    $this->client->getJson('/api/v1/occurrences?sort=oldest')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$old->id, $middle->id, $new->id]);

    $this->client->getJson('/api/v1/occurrences?sort=random')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sort');
});

test('occurrence counts cover every status and ignore the status filter', function () {
    occurrenceIn($this->condo, ['status' => 'open']);
    occurrenceIn($this->condo, ['status' => 'open']);
    occurrenceIn($this->condo, ['status' => 'in_progress']);
    occurrenceIn($this->condo, ['status' => 'resolved']);

    $this->client->getJson('/api/v1/occurrences?status=open&per_page=1')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('meta.counts', [
            'open' => 2,
            'in_progress' => 1,
            'resolved' => 1,
            'closed' => 0,
        ]);
});

test('occurrence counts follow the other filters', function () {
    occurrenceIn($this->condo, ['status' => 'open', 'category' => OccurrenceCategory::LEAK, 'title' => 'Vazamento no 3º andar']);
    occurrenceIn($this->condo, ['status' => 'resolved', 'category' => OccurrenceCategory::LEAK, 'title' => 'Vazamento no hall']);
    occurrenceIn($this->condo, ['status' => 'open', 'category' => OccurrenceCategory::NOISE, 'title' => 'Barulho']);
    occurrenceIn($this->condo, ['status' => 'open', 'category' => OccurrenceCategory::LEAK, 'title' => 'Cano estourado']);

    $this->client->getJson('/api/v1/occurrences?category=leak&search=vazamento')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.counts', [
            'open' => 1,
            'in_progress' => 0,
            'resolved' => 1,
            'closed' => 0,
        ]);
});

test('occurrence counts do not leak another condominium', function () {
    occurrenceIn($this->condo, ['status' => 'open']);
    occurrenceIn($this->other, ['status' => 'open']);
    occurrenceIn($this->other, ['status' => 'closed']);
    occurrenceIn($this->other, ['status' => 'in_progress']);

    $this->client->getJson('/api/v1/occurrences')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.counts', [
            'open' => 1,
            'in_progress' => 0,
            'resolved' => 0,
            'closed' => 0,
        ]);
});

test('occurrence unit filter pointing to another condominium lists nothing', function () {
    $otherOccurrence = occurrenceIn($this->other);
    occurrenceIn($this->condo);

    $this->client->getJson('/api/v1/occurrences?unit_id='.$otherOccurrence->unit_id)
        ->assertOk()
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('meta.counts.open', 0);
});

/*
|--------------------------------------------------------------------------
| Reservations
|--------------------------------------------------------------------------
*/

test('reservations filter by status and common area', function () {
    $area = CommonArea::factory()->create(['condominium_id' => $this->condo->id]);

    $match = reservationIn($this->condo, ['common_area_id' => $area->id, 'status' => 'confirmed']);
    reservationIn($this->condo, ['common_area_id' => $area->id, 'status' => 'pending']);
    reservationIn($this->condo, ['status' => 'confirmed']);

    $response = $this->client
        ->getJson("/api/v1/reservations?status=confirmed&common_area_id={$area->id}")
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    expect(listedIds($response))->toBe([$match->id]);
});

test('reservation period is the day of the reservation in the condominium time zone', function () {
    // 23:00 on 24/12 in São Paulo is 02:00 UTC on 25/12.
    $christmasEve = reservationIn($this->condo, ['start_time' => CarbonImmutable::parse('2026-12-24 23:00', 'America/Sao_Paulo')]);
    reservationIn($this->condo, ['start_time' => CarbonImmutable::parse('2026-12-25 10:00', 'America/Sao_Paulo')]);
    reservationIn($this->condo, ['start_time' => CarbonImmutable::parse('2026-12-23 10:00', 'America/Sao_Paulo')]);

    $this->client->getJson('/api/v1/reservations?date_from=2026-12-24&date_to=2026-12-24')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $christmasEve->id);

    $this->client->getJson('/api/v1/reservations?date_from=2026-12-24')
        ->assertOk()
        ->assertJsonPath('meta.total', 2);
});

test('reservation overlap keeps a block of several days on the day in the middle', function () {
    $tz = 'America/Sao_Paulo';
    $block = reservationIn($this->condo, [
        'status' => 'blocked',
        'start_time' => CarbonImmutable::parse('2026-05-09 08:00', $tz),
        'end_time' => CarbonImmutable::parse('2026-05-12 18:00', $tz),
    ]);
    $sameDay = reservationIn($this->condo, [
        'start_time' => CarbonImmutable::parse('2026-05-10 23:00', $tz),
        'end_time' => CarbonImmutable::parse('2026-05-11 01:00', $tz),
    ]);
    // Ends at 00:00 of 10/05: does not reach that day.
    reservationIn($this->condo, [
        'start_time' => CarbonImmutable::parse('2026-05-09 22:00', $tz),
        'end_time' => CarbonImmutable::parse('2026-05-10 00:00', $tz),
    ]);
    // Starts at 00:00 of 11/05.
    reservationIn($this->condo, [
        'start_time' => CarbonImmutable::parse('2026-05-11 00:00', $tz),
        'end_time' => CarbonImmutable::parse('2026-05-11 02:00', $tz),
    ]);

    $response = $this->client
        ->getJson('/api/v1/reservations?overlaps_from=2026-05-10&overlaps_to=2026-05-10')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.counts.blocked', 1);

    expect(listedIds($response))->toBe(collect([$block->id, $sameDay->id])->sort()->values()->all());

    // The day filter by start alone still leaves the block out.
    $this->client->getJson('/api/v1/reservations?date_from=2026-05-10&date_to=2026-05-10')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $sameDay->id);

    // Each bound works alone.
    $this->client->getJson('/api/v1/reservations?overlaps_from=2026-05-12')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $block->id);

    $this->client->getJson('/api/v1/reservations?overlaps_to=2026-05-09')
        ->assertOk()
        ->assertJsonPath('meta.total', 2);
});

test('reservation overlap reads the day in the condominium time zone', function () {
    $this->condo->update(['timezone' => 'America/Manaus']);
    $tz = 'America/Manaus';

    // 23:30 of 09/05 in Manaus (00:30 of 10/05 in São Paulo): ends before 10/05.
    reservationIn($this->condo, [
        'start_time' => CarbonImmutable::parse('2026-05-09 22:00', $tz),
        'end_time' => CarbonImmutable::parse('2026-05-09 23:30', $tz),
    ]);
    // Starts 23:30 of 10/05 in Manaus (00:30 of 11/05 in São Paulo): inside 10/05.
    $lateNight = reservationIn($this->condo, [
        'start_time' => CarbonImmutable::parse('2026-05-10 23:30', $tz),
        'end_time' => CarbonImmutable::parse('2026-05-11 01:00', $tz),
    ]);

    $this->client->getJson('/api/v1/reservations?overlaps_from=2026-05-10&overlaps_to=2026-05-10')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $lateNight->id);
});

test('reservation overlap does not leak another condominium and rejects an inverted period', function () {
    $tz = 'America/Sao_Paulo';
    $mine = reservationIn($this->condo, [
        'status' => 'blocked',
        'start_time' => CarbonImmutable::parse('2026-05-09 08:00', $tz),
        'end_time' => CarbonImmutable::parse('2026-05-12 18:00', $tz),
    ]);
    reservationIn($this->other, [
        'status' => 'blocked',
        'start_time' => CarbonImmutable::parse('2026-05-09 08:00', $tz),
        'end_time' => CarbonImmutable::parse('2026-05-12 18:00', $tz),
    ]);

    $this->client->getJson('/api/v1/reservations?overlaps_from=2026-05-10&overlaps_to=2026-05-10')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $mine->id)
        ->assertJsonPath('meta.counts.blocked', 1);

    $this->client->getJson('/api/v1/reservations?overlaps_from=2026-05-10&overlaps_to=2026-05-09')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('overlaps_to');

    $this->client->getJson('/api/v1/reservations?overlaps_from=&overlaps_to=')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
});

test('reservation search accepts the protocol with or without prefix', function (string $search) {
    reservationIn($this->condo, ['unit_id' => Unit::factory()->create(['condominium_id' => $this->condo->id, 'number' => '101'])->id]);
    $second = reservationIn($this->condo, ['unit_id' => Unit::factory()->create(['condominium_id' => $this->condo->id, 'number' => '102'])->id]);
    reservationIn($this->other);
    reservationIn($this->other);

    expect($second->number)->toBe(2);

    $this->client
        ->getJson('/api/v1/reservations?search='.urlencode($search))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $second->id);
})->with(['RS-2', 'rs 2', '2']);

test('reservation search with the occurrence prefix does not match by number', function () {
    reservationIn($this->condo, ['unit_id' => Unit::factory()->create(['condominium_id' => $this->condo->id, 'number' => '101'])->id]);

    $this->client
        ->getJson('/api/v1/reservations?search=OC-1')
        ->assertOk()
        ->assertJsonPath('meta.total', 0);
});

test('reservations treat cleared filters sent as empty strings as no filter', function () {
    reservationIn($this->condo);
    reservationIn($this->condo);

    $this->client
        ->getJson('/api/v1/reservations?status=&common_area_id=&date_from=&date_to=&search=')
        ->assertOk()
        ->assertJsonPath('meta.total', 2);
});

test('reservation search matches the unit number', function () {
    $unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'number' => '301A']);
    $match = reservationIn($this->condo, ['unit_id' => $unit->id]);
    reservationIn($this->condo, ['unit_id' => Unit::factory()->create(['condominium_id' => $this->condo->id, 'number' => '402'])->id]);
    reservationIn($this->other, ['unit_id' => Unit::factory()->create(['condominium_id' => $this->other->id, 'number' => '301A'])->id]);

    $this->client->getJson('/api/v1/reservations?search=301a')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $match->id);
});

test('reservations are ordered by date, latest first unless oldest is asked', function () {
    $soonest = reservationIn($this->condo, ['start_time' => now()->addDay()->startOfHour()]);
    $latest = reservationIn($this->condo, ['start_time' => now()->addDays(9)->startOfHour()]);
    $middle = reservationIn($this->condo, ['start_time' => now()->addDays(5)->startOfHour()]);

    $this->client->getJson('/api/v1/reservations')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$latest->id, $middle->id, $soonest->id]);

    $this->client->getJson('/api/v1/reservations?sort=newest')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$latest->id, $middle->id, $soonest->id]);

    $this->client->getJson('/api/v1/reservations?status=pending&sort=oldest')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$soonest->id, $middle->id, $latest->id]);

    $this->client->getJson('/api/v1/reservations?sort=')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$latest->id, $middle->id, $soonest->id]);

    $this->client->getJson('/api/v1/reservations?sort=random')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sort');
});

test('reservation counts cover every status, follow other filters and do not leak another condominium', function () {
    $area = CommonArea::factory()->create(['condominium_id' => $this->condo->id]);

    reservationIn($this->condo, ['common_area_id' => $area->id, 'status' => 'pending']);
    reservationIn($this->condo, ['common_area_id' => $area->id, 'status' => 'pending']);
    reservationIn($this->condo, ['common_area_id' => $area->id, 'status' => 'confirmed']);
    reservationIn($this->condo, ['status' => 'denied']);
    reservationIn($this->other, ['status' => 'pending']);
    reservationIn($this->other, ['status' => 'canceled']);

    $this->client->getJson('/api/v1/reservations?status=confirmed')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.counts', [
            'pending' => 2,
            'confirmed' => 1,
            'canceled' => 0,
            'completed' => 0,
            'denied' => 1,
            'expired' => 0,
            'blocked' => 0,
        ]);

    $this->client->getJson("/api/v1/reservations?common_area_id={$area->id}")
        ->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.counts.denied', 0)
        ->assertJsonPath('meta.counts.pending', 2);
});

test('pagination meta stays next to the counts', function () {
    foreach (range(1, 3) as $ignored) {
        occurrenceIn($this->condo);
    }

    $this->client->getJson('/api/v1/occurrences?per_page=2&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.counts.open', 3)
        ->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next']]);
});
