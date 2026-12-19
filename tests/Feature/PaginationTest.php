<?php

use App\Models\Condominium;
use App\Models\Membership;
use App\Models\User;

/*
| #23: `per_page` is honoured on the condominium listing.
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
