<?php

use App\Models\Block;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;

/*
| #23: `per_page` is honoured on the condominium listing.
| #46: `per_page` is capped at 100 on every filter request, and blocks/units
| listings no longer crash when `condominium_id` is not sent.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
});

test('condominium listing honours per_page', function () {
    $user = User::factory()->create();

    foreach (Condominium::factory()->count(3)->create()->push($this->condo) as $condo) {
        Membership::factory()->syndic()->create([
            'user_id' => $user->id,
            'condominium_id' => $condo->id,
        ]);
    }

    actingAsJwt($user)
        ->getJson('/api/v1/condominiums?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.total', 4);
});

test('per_page above 100 is rejected', function (string $uri) {
    actingAsSyndic($this->condo)
        ->getJson($uri.'?per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('per_page');
})->with([
    'condominiums' => ['/api/v1/condominiums'],
    'blocks' => ['/api/v1/blocks'],
    'units' => ['/api/v1/units'],
    'common areas' => ['/api/v1/common-areas'],
    'reservations' => ['/api/v1/reservations'],
    'occurrences' => ['/api/v1/occurrences'],
    'whatsapp messages' => ['/api/v1/whatsapp/messages'],
]);

test('per_page of 100 is accepted', function () {
    actingAsSyndic($this->condo)
        ->getJson('/api/v1/blocks?per_page=100')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 100);
});

test('blocks and units index work without condominium_id', function () {
    Block::factory()->count(2)->create(['condominium_id' => $this->condo->id]);
    Unit::factory()->count(3)->create(['condominium_id' => $this->condo->id]);
    Block::factory()->create();

    $client = actingAsSyndic($this->condo);

    $client->getJson('/api/v1/blocks')
        ->assertOk()
        ->assertJsonCount(Block::query()->where('condominium_id', $this->condo->id)->count(), 'data');

    $client->getJson('/api/v1/units?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3);
});

test('blocks index still rejects a condominium_id from another condominium', function () {
    $other = Condominium::factory()->create();

    actingAsSyndic($this->condo)
        ->getJson('/api/v1/blocks?condominium_id='.$other->id)
        ->assertForbidden();
});
