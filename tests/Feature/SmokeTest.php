<?php

use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;

/*
| Smoke tests: one happy-path request per existing API resource, as a syndic
| of the condominium sent in X-Condo-Id. Isolation and role tests live elsewhere.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
});

test('me returns the authenticated user', function () {
    $user = User::factory()->create();

    actingAsJwt($user)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);
});

test('condominiums index lists the syndic condominium', function () {
    actingAsSyndic($this->condo)
        ->getJson('/api/v1/condominiums')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->condo->id);
});

test('blocks index lists blocks of the condominium', function () {
    $block = Block::factory()->create(['condominium_id' => $this->condo->id]);

    actingAsSyndic($this->condo)
        ->getJson('/api/v1/blocks?condominium_id='.$this->condo->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $block->id);
});

test('units index lists units of the condominium', function () {
    $unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);

    actingAsSyndic($this->condo)
        ->getJson('/api/v1/units?condominium_id='.$this->condo->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $unit->id);
});

test('common areas index lists common areas of the condominium', function () {
    $area = CommonArea::factory()->create(['condominium_id' => $this->condo->id]);

    actingAsSyndic($this->condo)
        ->getJson('/api/v1/common-areas')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $area->id);
});

test('reservations index lists reservations of the condominium', function () {
    $reservation = Reservation::factory()->create(['condominium_id' => $this->condo->id]);

    actingAsSyndic($this->condo)
        ->getJson('/api/v1/reservations')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $reservation->id);
});

test('occurrences index lists occurrences of the condominium', function () {
    $occurrence = Occurrence::factory()->create(['condominium_id' => $this->condo->id]);

    actingAsSyndic($this->condo)
        ->getJson('/api/v1/occurrences')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $occurrence->id);
});
