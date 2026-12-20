<?php

use App\Http\Enums\EnumRoleUser;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;

/*
| #73: the warning of new occurrences (`notify_new_occurrences`, #51) is
| shown on the syndic's membership and changed with
| PATCH /v1/memberships/{membership}. A syndic changes only their own link;
| a super admin may change any syndic link.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->syndic = User::factory()->create();
    $this->link = Membership::factory()->syndic()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
    ]);
});

function patchNotify(User $user, Condominium $condo, Membership $membership, mixed $value): Illuminate\Testing\TestResponse
{
    return actingAsJwt($user, ['X-Condo-Id' => $condo->id])
        ->patchJson('/api/v1/memberships/'.$membership->id, ['notify_new_occurrences' => $value]);
}

test('me shows the setting on the syndic membership only', function () {
    $other = Condominium::factory()->create();
    Membership::factory()->resident()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $other->id,
        'unit_id' => Unit::factory()->create(['condominium_id' => $other->id])->id,
    ]);
    $this->link->update(['notify_new_occurrences' => false]);

    $memberships = collect(actingAsJwt($this->syndic)->getJson('/api/v1/me')->assertOk()->json('data.memberships'))
        ->keyBy('role');

    expect($memberships['syndic']['notify_new_occurrences'])->toBeFalse()
        ->and($memberships['resident'])->not->toHaveKey('notify_new_occurrences');
});

test('the syndic turns the warning off and on again', function () {
    patchNotify($this->syndic, $this->condo, $this->link, false)
        ->assertOk()
        ->assertJsonPath('data.id', $this->link->id)
        ->assertJsonPath('data.notify_new_occurrences', false)
        ->assertJsonPath('data.condominium.id', $this->condo->id);

    expect($this->link->fresh()->notify_new_occurrences)->toBeFalse();

    patchNotify($this->syndic, $this->condo, $this->link, true)
        ->assertOk()
        ->assertJsonPath('data.notify_new_occurrences', true);

    expect($this->link->fresh()->notify_new_occurrences)->toBeTrue();
});

test('the value must be a boolean', function (mixed $value) {
    patchNotify($this->syndic, $this->condo, $this->link, $value)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('notify_new_occurrences');

    expect($this->link->fresh()->notify_new_occurrences)->toBeTrue();
})->with([
    'null' => [null],
    'text' => ['talvez'],
    'array' => [[true]],
]);

test('a body without the setting is rejected', function () {
    actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
        ->patchJson('/api/v1/memberships/'.$this->link->id, [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('notify_new_occurrences');

    expect($this->link->fresh()->notify_new_occurrences)->toBeTrue();
});

test('only the setting is changed', function () {
    actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
        ->patchJson('/api/v1/memberships/'.$this->link->id, [
            'notify_new_occurrences' => false,
            'role' => 'company_admin',
            'is_active' => false,
            'condominium_id' => Condominium::factory()->create()->id,
        ])->assertOk();

    $link = $this->link->fresh();
    expect($link->role)->toBe('syndic')
        ->and($link->is_active)->toBeTrue()
        ->and($link->condominium_id)->toBe($this->condo->id)
        ->and($link->notify_new_occurrences)->toBeFalse();
});

test('a syndic cannot change another syndic of the same condominium', function () {
    $other = Membership::factory()->syndic()->create(['condominium_id' => $this->condo->id]);

    patchNotify($this->syndic, $this->condo, $other, false)->assertForbidden();

    expect($other->fresh()->notify_new_occurrences)->toBeTrue();
});

test('a company admin cannot change the syndic\'s setting', function () {
    $admin = User::factory()->create();
    Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create([
        'user_id' => $admin->id,
        'condominium_id' => $this->condo->id,
    ]);

    patchNotify($admin, $this->condo, $this->link, false)->assertForbidden();

    expect($this->link->fresh()->notify_new_occurrences)->toBeTrue();
});

test('a resident cannot change the setting, not even of their own link', function (EnumRoleUser $role) {
    $user = User::factory()->create();
    $own = Membership::factory()->role($role)->create([
        'user_id' => $user->id,
        'condominium_id' => $this->condo->id,
    ]);

    patchNotify($user, $this->condo, $own, false)->assertForbidden();
    patchNotify($user, $this->condo, $this->link, false)->assertForbidden();

    expect($this->link->fresh()->notify_new_occurrences)->toBeTrue()
        ->and($own->fresh()->notify_new_occurrences)->toBeTrue();
})->with([
    'resident' => [EnumRoleUser::RESIDENT],
    'landlord' => [EnumRoleUser::LANDLORD],
    'porter' => [EnumRoleUser::PORTER],
]);

test('a syndic cannot change a link of another condominium', function () {
    $other = Condominium::factory()->create();
    $otherLink = Membership::factory()->syndic()->create(['condominium_id' => $other->id]);

    // Not found (#45): the answer does not reveal that the id exists.
    patchNotify($this->syndic, $this->condo, $otherLink, false)->assertNotFound();

    // Same person, syndic of both, but the header names the first one.
    $ownOther = Membership::factory()->syndic()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $other->id,
    ]);
    patchNotify($this->syndic, $this->condo, $ownOther, false)->assertNotFound();

    // And without a link in the header's condominium, the request stops earlier.
    patchNotify($this->syndic, Condominium::factory()->create(), $this->link, false)->assertForbidden();

    expect($otherLink->fresh()->notify_new_occurrences)->toBeTrue()
        ->and($ownOther->fresh()->notify_new_occurrences)->toBeTrue()
        ->and($this->link->fresh()->notify_new_occurrences)->toBeTrue();
});

test('only an active syndic link has the setting', function () {
    $resident = Membership::factory()->resident()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => Unit::factory()->create(['condominium_id' => $this->condo->id])->id,
    ]);
    $oldLink = Membership::factory()->syndic()->inactive()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
    ]);

    patchNotify($this->syndic, $this->condo, $resident, false)->assertNotFound();
    patchNotify($this->syndic, $this->condo, $oldLink, false)->assertNotFound();

    expect($resident->fresh()->notify_new_occurrences)->toBeTrue()
        ->and($oldLink->fresh()->notify_new_occurrences)->toBeTrue();
});

test('unknown or malformed ids give 404', function (string $id) {
    actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
        ->patchJson('/api/v1/memberships/'.$id, ['notify_new_occurrences' => false])
        ->assertNotFound();
})->with([
    'unknown uuid' => ['0198c0de-0000-7000-8000-000000000000'],
    'not a uuid' => ['abc'],
]);

test('a super admin may change any syndic link', function () {
    patchNotify(User::factory()->superAdmin()->create(), $this->condo, $this->link, false)
        ->assertOk()
        ->assertJsonPath('data.notify_new_occurrences', false);

    expect($this->link->fresh()->notify_new_occurrences)->toBeFalse();
});

test('a super admin cannot change a link of a condominium other than the header\'s', function () {
    patchNotify(User::factory()->superAdmin()->create(), Condominium::factory()->create(), $this->link, false)
        ->assertNotFound();

    expect($this->link->fresh()->notify_new_occurrences)->toBeTrue();
});

test('the setting decides whether the syndic is warned of a new occurrence', function () {
    Illuminate\Support\Facades\Queue::fake();
    App\Models\WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token-de-teste',
        'status' => 'connected',
    ]);
    $this->syndic->update(['phone_number' => '+5541900002222']);
    $occurrence = App\Models\Occurrence::factory()->create(['condominium_id' => $this->condo->id]);
    $occurrences = app(App\Http\Services\OccurrenceService::class);

    expect($occurrences->notifySyndics($occurrence))->toBe(1);

    patchNotify($this->syndic, $this->condo, $this->link, false)->assertOk();

    expect($occurrences->notifySyndics($occurrence))->toBe(0);
});
