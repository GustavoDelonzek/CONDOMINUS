<?php

use App\Http\Enums\EnumRoleUser;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;

/*
| POST /v1/user/create is restricted to platform super admins (#7).
| Resident registration by the syndic lives in /residents (#15).
*/

function createUserPayload(array $overrides = []): array
{
    return array_merge([
        'full_name' => 'Maria Silva',
        'email' => 'maria@example.com',
        'phone_number' => '5511999990000',
        'password' => 'Secret#123',
        'password_confirmation' => 'Secret#123',
        'role' => EnumRoleUser::SYNDIC->value,
    ], $overrides);
}

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
});

test('a resident cannot create a syndic', function () {
    $resident = User::factory()->create();
    Membership::factory()->resident()->create([
        'user_id' => $resident->id,
        'condominium_id' => $this->condo->id,
    ]);

    actingAsJwt($resident)
        ->postJson('/api/v1/user/create', createUserPayload([
            'condominium_id' => $this->condo->id,
        ]))
        ->assertForbidden();

    expect(User::where('email', 'maria@example.com')->exists())->toBeFalse();
});

test('a syndic cannot create a company admin', function () {
    $syndic = User::factory()->create();
    Membership::factory()->syndic()->create([
        'user_id' => $syndic->id,
        'condominium_id' => $this->condo->id,
    ]);

    actingAsJwt($syndic)
        ->postJson('/api/v1/user/create', createUserPayload([
            'role' => EnumRoleUser::COMPANY_ADMIN->value,
            'condominium_id' => $this->condo->id,
        ]))
        ->assertForbidden();

    expect(User::where('email', 'maria@example.com')->exists())->toBeFalse();
});

test('a guest cannot create a user', function () {
    $this->postJson('/api/v1/user/create', createUserPayload([
        'condominium_id' => $this->condo->id,
    ]))->assertUnauthorized();
});

test('super admin creates a syndic linked to the condominium', function () {
    $admin = User::factory()->superAdmin()->create();

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'condominium_id' => $this->condo->id,
        ]))
        ->assertCreated();

    $user = User::where('email', 'maria@example.com')->firstOrFail();

    expect($user->is_super_admin)->toBeFalsy()
        ->and($user->memberships()->count())->toBe(1)
        ->and($user->memberships()->first()->condominium_id)->toBe($this->condo->id)
        ->and($user->memberships()->first()->role)->toBe(EnumRoleUser::SYNDIC->value);
});

test('super admin creates a resident in a unit of the condominium', function () {
    $admin = User::factory()->superAdmin()->create();
    $unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'role' => EnumRoleUser::RESIDENT->value,
            'condominium_id' => $this->condo->id,
            'unit_id' => $unit->id,
        ]))
        ->assertCreated();

    $membership = User::where('email', 'maria@example.com')->firstOrFail()->memberships()->first();

    expect($membership->condominium_id)->toBe($this->condo->id)
        ->and($membership->unit_id)->toBe($unit->id);
});

test('membership is never created without a condominium', function () {
    $admin = User::factory()->superAdmin()->create();

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('condominium_id');

    expect(User::where('email', 'maria@example.com')->exists())->toBeFalse()
        ->and(Membership::whereNull('condominium_id')->exists())->toBeFalse();
});

test('condominium_id must exist', function () {
    $admin = User::factory()->superAdmin()->create();

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'condominium_id' => (string) \Illuminate\Support\Str::uuid(),
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('condominium_id');
});

test('a resident requires a unit', function () {
    $admin = User::factory()->superAdmin()->create();

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'role' => EnumRoleUser::RESIDENT->value,
            'condominium_id' => $this->condo->id,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unit_id');
});

test('unit_id must belong to the given condominium', function () {
    $admin = User::factory()->superAdmin()->create();
    $otherUnit = Unit::factory()->create();

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'role' => EnumRoleUser::RESIDENT->value,
            'condominium_id' => $this->condo->id,
            'unit_id' => $otherUnit->id,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unit_id');

    expect(User::where('email', 'maria@example.com')->exists())->toBeFalse();
});

test('a malformed condominium_id with a valid unit_id returns 422', function (mixed $condominiumId) {
    $admin = User::factory()->superAdmin()->create();
    $unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'role' => EnumRoleUser::RESIDENT->value,
            'condominium_id' => $condominiumId,
            'unit_id' => $unit->id,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('condominium_id');
})->with([
    'non-uuid string' => ['not-a-uuid'],
    'array' => [['x']],
]);

test('a malformed unit_id returns 422', function () {
    $admin = User::factory()->superAdmin()->create();

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'role' => EnumRoleUser::RESIDENT->value,
            'condominium_id' => $this->condo->id,
            'unit_id' => 'not-a-uuid',
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unit_id');
});

test('soft-deleted condominium or unit is rejected', function () {
    $admin = User::factory()->superAdmin()->create();
    $unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $unit->delete();

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'role' => EnumRoleUser::RESIDENT->value,
            'condominium_id' => $this->condo->id,
            'unit_id' => $unit->id,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unit_id');

    $this->condo->delete();

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', createUserPayload([
            'condominium_id' => $this->condo->id,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('condominium_id');

    expect(User::where('email', 'maria@example.com')->exists())->toBeFalse();
});

test('is_super_admin cannot be mass assigned', function () {
    $user = User::create([
        'full_name' => 'Mallory',
        'email' => 'mallory@example.com',
        'phone_number' => '+5511988880000',
        'password' => 'Secret#123',
        'is_super_admin' => true,
    ]);

    expect($user->fresh()->is_super_admin)->toBeFalse();
});

test('a second active link for the same person and unit returns 422, not 500', function () {
    $admin = User::factory()->superAdmin()->create();
    $payload = createUserPayload(['condominium_id' => $this->condo->id]);

    actingAsJwt($admin)->postJson('/api/v1/user/create', $payload)->assertSuccessful();
    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', array_merge($payload, ['role' => EnumRoleUser::PORTER->value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone_number');

    expect(Membership::where('condominium_id', $this->condo->id)->count())->toBe(1);
});
