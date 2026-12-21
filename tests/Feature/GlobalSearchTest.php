<?php

use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;

/*
| FRONTEND#62: global search of the panel (⌘K). GET /v1/search?q=…&scope=…
| finds residents (name, phone), units ("B 402"), occurrences ("OC-12",
| text) and reservations ("RS-4", area, resident) of the session's
| condominium only, a few per group, with the phone masked.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 15:00:00', 'UTC'));

    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->other = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->client = actingAsSyndic($this->condo, User::factory()->create(['full_name' => 'Marina Souza']));

    $this->blockA = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->blockB = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco B']);
    $this->a101 = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->blockA->id, 'number' => '101']);
    $this->b402 = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->blockB->id, 'number' => '402']);
    // Same number in another block: "B 402" must not bring it.
    $this->a402 = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->blockA->id, 'number' => '402']);

    $this->ana = User::factory()->create(['full_name' => 'Ana Ribeiro', 'phone_number' => '+5511987650101']);
    $this->anaLink = Membership::factory()->resident()->create([
        'user_id' => $this->ana->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->a101->id,
        'relationship' => 'owner',
    ]);
    $this->joao = User::factory()->create(['full_name' => 'João Teixeira', 'phone_number' => '+5511912344020']);
    Membership::factory()->resident()->create([
        'user_id' => $this->joao->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->b402->id,
    ]);

    $this->area = CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Churrasqueira']);
});

function globalSearch(string $query, ?string $scope = null)
{
    $params = ['q' => $query] + ($scope ? ['scope' => $scope] : []);

    return test()->client->getJson('/api/v1/search?'.http_build_query($params))->assertOk();
}

it('finds a resident by name, without accents and in any order, with the phone masked', function () {
    $response = globalSearch('joao');

    expect($response->json('data.residents.items'))->toHaveCount(1)
        ->and($response->json('data.residents.items.0.name'))->toBe('João Teixeira')
        ->and($response->json('data.residents.items.0.phone_masked'))->toBe('+55 11 9****-4020')
        ->and($response->json('data.residents.items.0.location'))->toBe('Bloco B - 402')
        ->and($response->json('data.residents.items.0'))->not->toHaveKey('phone_number');

    expect(globalSearch('ribeiro ana')->json('data.residents.items.0.id'))->toBe($this->anaLink->id);
    expect(globalSearch('ana')->json('data.residents.items.0.relationship_label'))->toBe('Proprietário');
});

it('finds a resident by the digits of the phone', function () {
    $response = globalSearch('(11) 98765-0101');

    expect($response->json('data.residents.items'))->toHaveCount(1)
        ->and($response->json('data.residents.items.0.name'))->toBe('Ana Ribeiro')
        ->and($response->json('data.residents.items.0.phone_masked'))->toBe('+55 11 9****-0101');

    expect(globalSearch('0101')->json('data.residents.items.0.name'))->toBe('Ana Ribeiro');
});

it('finds a unit by block and number in the forms a syndic types', function (string $query) {
    $response = globalSearch($query);

    expect(collect($response->json('data.units.items'))->pluck('id')->all())->toBe([$this->b402->id])
        ->and($response->json('data.units.items.0.location'))->toBe('Bloco B - 402')
        ->and($response->json('data.units.items.0.residents'))->toBe(['João Teixeira'])
        ->and($response->json('data.units.items.0.residents_count'))->toBe(1);
})->with(['B 402', 'Bloco B - 402', 'b402', 'bl B apto 402', '402 B']);

it('finds every unit with a number in any block', function () {
    $ids = collect(globalSearch('402')->json('data.units.items'))->pluck('id')->all();

    expect($ids)->toBe([$this->a402->id, $this->b402->id]);
});

it('finds an occurrence by protocol and by words of the text', function () {
    $leak = Occurrence::factory()->create([
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->a101->id,
        'user_id' => $this->ana->id,
        'description' => 'Vazamento na garagem perto da vaga 14',
    ]);
    Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'description' => 'Barulho no salão']);

    $byProtocol = globalSearch($leak->protocol);
    expect($byProtocol->json('data.occurrences.items'))->toHaveCount(1)
        ->and($byProtocol->json('data.occurrences.items.0.id'))->toBe($leak->id)
        ->and($byProtocol->json('data.occurrences.items.0.protocol'))->toBe($leak->protocol)
        ->and($byProtocol->json('data.occurrences.items.0.status'))->toBe('open')
        ->and($byProtocol->json('data.occurrences.items.0.resident.name'))->toBe('Ana Ribeiro')
        ->and($byProtocol->json('data.occurrences.items.0.location'))->toBe('Bloco A - 101')
        // An occurrence protocol is not a reservation's.
        ->and($byProtocol->json('data.reservations.items'))->toBe([]);

    expect(collect(globalSearch('garagem vaga')->json('data.occurrences.items'))->pluck('id')->all())->toBe([$leak->id]);
});

it('finds a reservation by protocol, area and resident', function () {
    $reservation = Reservation::factory()->create([
        'condominium_id' => $this->condo->id,
        'common_area_id' => $this->area->id,
        'unit_id' => $this->a101->id,
        'user_id' => $this->ana->id,
        'status' => 'confirmed',
    ]);

    $byProtocol = globalSearch($reservation->protocol);
    expect($byProtocol->json('data.reservations.items'))->toHaveCount(1)
        ->and($byProtocol->json('data.reservations.items.0.id'))->toBe($reservation->id)
        ->and($byProtocol->json('data.reservations.items.0.common_area.name'))->toBe('Churrasqueira')
        ->and($byProtocol->json('data.reservations.items.0.status'))->toBe('confirmed')
        ->and($byProtocol->json('data.reservations.items.0.location'))->toBe('Bloco A - 101')
        ->and($byProtocol->json('data.occurrences.items'))->toBe([]);

    expect(globalSearch('churras')->json('data.reservations.items.0.id'))->toBe($reservation->id);
    expect(globalSearch('ana ribeiro')->json('data.reservations.items.0.id'))->toBe($reservation->id);
});

it('brings a few rows per group and says there is more; one scope brings more of it', function () {
    foreach (range(1, 12) as $i) {
        Membership::factory()->resident()->create([
            'user_id' => User::factory()->create(['full_name' => "Morador Teste {$i}"])->id,
            'condominium_id' => $this->condo->id,
            'unit_id' => $this->a101->id,
        ]);
    }

    $all = globalSearch('morador teste');
    expect($all->json('data.residents.items'))->toHaveCount(5)
        ->and($all->json('data.residents.has_more'))->toBeTrue();

    $scoped = globalSearch('morador teste', 'residents');
    expect($scoped->json('data.residents.items'))->toHaveCount(10)
        ->and($scoped->json('data.residents.has_more'))->toBeTrue()
        // Other groups are not searched.
        ->and($scoped->json('data.units.items'))->toBe([])
        ->and($scoped->json('data.occurrences.items'))->toBe([]);
});

it('never returns data of another condominium', function () {
    $foreignBlock = Block::factory()->create(['condominium_id' => $this->other->id, 'name' => 'Bloco B']);
    $foreignUnit = Unit::factory()->create(['condominium_id' => $this->other->id, 'block_id' => $foreignBlock->id, 'number' => '402']);
    $foreignUser = User::factory()->create(['full_name' => 'Ana Ribeiro Outra', 'phone_number' => '+5511900000101']);
    Membership::factory()->resident()->create([
        'user_id' => $foreignUser->id,
        'condominium_id' => $this->other->id,
        'unit_id' => $foreignUnit->id,
    ]);
    $foreignOccurrence = Occurrence::factory()->create(['condominium_id' => $this->other->id, 'description' => 'Vazamento estrangeiro']);
    $foreignArea = CommonArea::factory()->create(['condominium_id' => $this->other->id, 'name' => 'Churrasqueira']);
    $foreignReservation = Reservation::factory()->create([
        'condominium_id' => $this->other->id,
        'common_area_id' => $foreignArea->id,
        'unit_id' => $foreignUnit->id,
        'user_id' => $foreignUser->id,
    ]);

    $ids = fn ($response, string $group) => collect($response->json("data.{$group}.items"))->pluck('id')->all();

    expect($ids(globalSearch('ana'), 'residents'))->toBe([$this->anaLink->id]);
    expect($ids(globalSearch('0101'), 'residents'))->toBe([$this->anaLink->id]);
    expect($ids(globalSearch('B 402'), 'units'))->toBe([$this->b402->id]);
    expect($ids(globalSearch('vazamento'), 'occurrences'))->not->toContain($foreignOccurrence->id);
    expect($ids(globalSearch($foreignOccurrence->protocol), 'occurrences'))->not->toContain($foreignOccurrence->id);
    expect($ids(globalSearch('churrasqueira'), 'reservations'))->not->toContain($foreignReservation->id);
    expect($ids(globalSearch($foreignReservation->protocol), 'reservations'))->not->toContain($foreignReservation->id);
});

it('answers empty groups for an empty search and validates the scope', function () {
    $response = $this->client->getJson('/api/v1/search?q=')->assertOk();

    expect($response->json('data.residents'))->toBe(['items' => [], 'has_more' => false])
        ->and($response->json('data.units.items'))->toBe([]);

    $this->client->getJson('/api/v1/search?q=ana&scope=bills')->assertUnprocessable()->assertJsonValidationErrors('scope');
    $this->client->getJson('/api/v1/search?q='.str_repeat('a', 101))->assertUnprocessable()->assertJsonValidationErrors('q');
});

it('is closed to residents', function () {
    $resident = User::factory()->create();
    Membership::factory()->resident()->create(['user_id' => $resident->id, 'condominium_id' => $this->condo->id]);

    actingAsJwt($resident, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/search?q=ana')
        ->assertForbidden();
});
