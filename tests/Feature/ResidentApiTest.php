<?php

use App\Http\Enums\EnumRoleUser;
use App\Models\Block;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
| #15: residents and porters registered by the syndic in /v1/residents.
| A resident is a membership; the person is global, found by the E.164
| phone. Phone masked in the list, full in the detail. DELETE deactivates.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '101']);
    $this->syndic = User::factory()->create();
    Membership::factory()->syndic()->create(['user_id' => $this->syndic->id, 'condominium_id' => $this->condo->id]);
});

function asSyndicOf(Condominium $condo, User $user): Tests\TestCase
{
    return actingAsJwt($user, ['X-Condo-Id' => $condo->id]);
}

function residentOf(Condominium $condo, Unit $unit, array $user = [], array $membership = []): Membership
{
    return Membership::factory()->resident()->create(array_merge([
        'user_id' => User::factory()->create($user)->id,
        'condominium_id' => $condo->id,
        'unit_id' => $unit->id,
    ], $membership));
}

test('the syndic registers a resident with the phone in E.164', function () {
    $response = asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Maria Teste',
        'phone' => '(11) 98765-4321',
        'unit_id' => $this->unit->id,
        'relationship' => 'tenant',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.full_name', 'Maria Teste')
        ->assertJsonPath('data.phone_number', '+5511987654321')
        ->assertJsonPath('data.phone_masked', '+55 11 9****-4321')
        ->assertJsonPath('data.role', 'resident')
        ->assertJsonPath('data.relationship', 'tenant')
        ->assertJsonPath('data.relationship_label', 'Inquilino')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.unit.block.name', 'Bloco A')
        ->assertJsonPath('meta.user_already_existed', false);

    $user = User::where('phone_number', '+5511987654321')->firstOrFail();
    expect($user->email)->toBeNull()
        ->and($user->password)->toBeNull();

    $membership = Membership::findOrFail($response->json('data.id'));
    expect($membership->starts_at)->not->toBeNull()
        ->and($membership->condominium_id)->toBe($this->condo->id);
});

test('a porter has no unit nor relationship', function () {
    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'José Porteiro',
        'phone' => '11987650001',
        'role' => 'porter',
    ])->assertCreated()
        ->assertJsonPath('data.role', 'porter')
        ->assertJsonPath('data.unit', null);

    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Outro Porteiro',
        'phone' => '11987650002',
        'role' => 'porter',
        'unit_id' => $this->unit->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('unit_id');
});

test('a resident needs a unit of the same condominium', function () {
    $otherCondo = Condominium::factory()->create();
    $foreignUnit = Unit::factory()->create(['condominium_id' => $otherCondo->id]);

    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Sem Unidade',
        'phone' => '11987650003',
    ])->assertUnprocessable()->assertJsonValidationErrors('unit_id');

    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Unidade Alheia',
        'phone' => '11987650003',
        'unit_id' => $foreignUnit->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('unit_id');

    expect(User::where('phone_number', '+5511987650003')->exists())->toBeFalse();
});

test('an invalid phone or role is rejected', function () {
    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Telefone Ruim',
        'phone' => '9999-8888',
        'unit_id' => $this->unit->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('phone');

    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Quer Ser Síndico',
        'phone' => '11987650004',
        'role' => 'syndic',
    ])->assertUnprocessable()->assertJsonValidationErrors('role');
});

test('a phone known elsewhere reuses the person but shows the name typed here', function () {
    $existing = User::factory()->create(['full_name' => 'Nome Original', 'phone_number' => '+5511987650005']);
    $otherCondo = Condominium::factory()->create();
    Membership::factory()->resident()->create(['user_id' => $existing->id, 'condominium_id' => $otherCondo->id]);

    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Outro Nome',
        'phone' => '+55 11 98765-0005',
        'unit_id' => $this->unit->id,
    ])->assertCreated()
        ->assertJsonPath('data.user_id', $existing->id)
        ->assertJsonPath('data.full_name', 'Outro Nome')
        // Known only in another condominium: not told.
        ->assertJsonPath('meta.user_already_existed', false)
        ->assertJsonPath('meta.notice', null);

    expect(User::where('phone_number', '+5511987650005')->count())->toBe(1)
        ->and($existing->fresh()->full_name)->toBe('Nome Original');
});

test('the same person cannot be registered twice in the same unit', function () {
    $payload = ['full_name' => 'Duplicada', 'phone' => '11987650006', 'unit_id' => $this->unit->id];

    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', $payload)->assertCreated();
    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone');

    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '102']);
    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [...$payload, 'unit_id' => $other->id])
        ->assertCreated();

    expect(Membership::whereHas('user', fn ($q) => $q->where('phone_number', '+5511987650006'))->count())->toBe(2);
});

test('the database keeps one active link per person and unit', function () {
    $membership = residentOf($this->condo, $this->unit);

    // In a savepoint: the violation must not abort the test transaction.
    expect(fn () => DB::transaction(fn () => Membership::factory()->role(EnumRoleUser::PORTER)->create([
        'user_id' => $membership->user_id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ])))->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);

    // An inactive link is history and does not block a new one.
    $membership->update(['is_active' => false]);
    residentOf($this->condo, $this->unit, membership: ['user_id' => $membership->user_id]);

    expect(Membership::where('user_id', $membership->user_id)->count())->toBe(2);
});

test('the list masks the phone, searches by name or unit and paginates', function () {
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '202']);
    residentOf($this->condo, $this->unit, ['full_name' => 'Ana Lima', 'phone_number' => '+5511912341234']);
    residentOf($this->condo, $other, ['full_name' => 'Bruno Souza']);
    residentOf($this->condo, $other, ['full_name' => 'Carla Inativa'], ['is_active' => false]);

    $response = asSyndicOf($this->condo, $this->syndic)->getJson('/api/v1/residents?per_page=2');

    $response->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.counts', ['active' => 2, 'inactive' => 1])
        ->assertJsonPath('data.0.full_name', 'Ana Lima')
        ->assertJsonPath('data.0.phone_masked', '+55 11 9****-1234')
        ->assertJsonMissingPath('data.0.phone_number');

    expect($response->content())->not->toContain('912341234');

    asSyndicOf($this->condo, $this->syndic)->getJson('/api/v1/residents?search=bruno')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.full_name', 'Bruno Souza');

    asSyndicOf($this->condo, $this->syndic)->getJson('/api/v1/residents?search=202&status=active')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.counts', ['active' => 1, 'inactive' => 1]);

    // The syndic is not a resident of the list.
    asSyndicOf($this->condo, $this->syndic)->getJson('/api/v1/residents?status=')
        ->assertJsonPath('meta.total', 3);
});

test('the detail shows the full phone', function () {
    $membership = residentOf($this->condo, $this->unit, ['phone_number' => '+5511912345678']);

    asSyndicOf($this->condo, $this->syndic)->getJson('/api/v1/residents/'.$membership->id)
        ->assertOk()
        ->assertJsonPath('data.phone_number', '+5511912345678')
        ->assertJsonPath('data.phone_masked', '+55 11 9****-5678');
});

test('the syndic edits name, phone, unit and relationship', function () {
    // A resident only (no panel login): this condominium owns name and phone.
    $membership = residentOf($this->condo, $this->unit, ['wa_jid' => '5511900000000@s.whatsapp.net', 'email' => null, 'password' => null]);
    $other = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '303']);

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, [
        'full_name' => 'Nome Corrigido',
        'phone' => '(21) 98888-7777',
        'unit_id' => $other->id,
        'relationship' => 'owner',
    ])->assertOk()
        ->assertJsonPath('data.full_name', 'Nome Corrigido')
        ->assertJsonPath('data.phone_number', '+5521988887777')
        ->assertJsonPath('data.unit.number', '303')
        ->assertJsonPath('data.relationship', 'owner');

    // The WhatsApp id was of the old number.
    expect($membership->user->fresh()->wa_jid)->toBeNull();
});

test('a person known by another condominium gets the name only here, and keeps the phone', function () {
    $membership = residentOf($this->condo, $this->unit, ['full_name' => 'Compartilhada', 'email' => null, 'password' => null]);
    Membership::factory()->resident()->create(['user_id' => $membership->user_id, 'condominium_id' => Condominium::factory()->create()->id]);

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, ['full_name' => 'Trocado'])
        ->assertOk()
        ->assertJsonPath('data.full_name', 'Trocado');

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, ['phone' => '11987650099'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone');

    expect($membership->user->fresh()->full_name)->toBe('Compartilhada')
        ->and($membership->fresh()->display_name)->toBe('Trocado');
});

test('name and phone of a person who logs in to the panel are not edited', function (string $kind) {
    $membership = residentOf($this->condo, $this->unit, ['full_name' => 'Gestora', 'phone_number' => '+5511987650088', 'email' => null, 'password' => null]);
    $user = $membership->user;

    match ($kind) {
        'credentials' => $user->update(['email' => 'gestora@example.test', 'password' => 'secret-fake']),
        'super admin' => $user->forceFill(['is_super_admin' => true])->save(),
        'syndic here' => Membership::factory()->syndic()->create(['user_id' => $user->id, 'condominium_id' => $this->condo->id]),
    };

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, ['full_name' => 'Outra', 'phone' => '11987650077'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone');

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, ['full_name' => 'Outra'])
        ->assertOk()
        ->assertJsonPath('data.full_name', 'Outra');

    expect($user->fresh()->full_name)->toBe('Gestora')
        ->and($user->fresh()->phone_number)->toBe('+5511987650088');
})->with(['credentials', 'super admin', 'syndic here']);

test('a deleted person is not brought back by typing the phone', function () {
    User::factory()->create(['phone_number' => '+5511987650066'])->delete();

    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Volta',
        'phone' => '11987650066',
        'unit_id' => $this->unit->id,
    ])->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'Este telefone não pode ser usado neste cadastro.');

    expect(User::withTrashed()->where('phone_number', '+5511987650066')->first()->trashed())->toBeTrue();
});

test('a landline is registered with a warning', function () {
    asSyndicOf($this->condo, $this->syndic)->postJson('/api/v1/residents', [
        'full_name' => 'Fixo',
        'phone' => '(11) 3333-4444',
        'unit_id' => $this->unit->id,
    ])->assertCreated()
        ->assertJsonPath('meta.phone_warning', 'Este número não parece ser de celular. Confira se ele tem WhatsApp.');
});

test('a phone of another person cannot be taken', function () {
    $membership = residentOf($this->condo, $this->unit, ['email' => null, 'password' => null]);
    User::factory()->create(['phone_number' => '+5511987650007']);

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, ['phone' => '11987650007'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'Este telefone não pode ser usado neste cadastro.');
});

test('deactivating keeps the row and reactivating clears the end date', function () {
    $membership = residentOf($this->condo, $this->unit);

    asSyndicOf($this->condo, $this->syndic)->deleteJson('/api/v1/residents/'.$membership->id)
        ->assertOk()
        ->assertJsonPath('data.status', 'inactive');

    $membership->refresh();
    expect($membership->is_active)->toBeFalse()
        ->and($membership->ends_at)->not->toBeNull()
        ->and($membership->trashed())->toBeFalse();

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, ['status' => 'active'])
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.ends_at', null);
});

test('reactivating fails when the person already has another active link in the unit', function () {
    $old = residentOf($this->condo, $this->unit, membership: ['is_active' => false]);
    residentOf($this->condo, $this->unit, membership: ['user_id' => $old->user_id]);

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$old->id, ['status' => 'active'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unit_id');
});

test('a resident turned porter loses unit and relationship', function () {
    $membership = residentOf($this->condo, $this->unit, membership: ['relationship' => 'owner']);

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, ['role' => 'porter'])
        ->assertOk()
        ->assertJsonPath('data.role', 'porter')
        ->assertJsonPath('data.unit_id', null)
        ->assertJsonPath('data.relationship', null);

    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$membership->id, ['role' => 'resident'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unit_id');
});

test('the syndic membership is not managed here', function () {
    $syndicMembership = Membership::where('user_id', $this->syndic->id)->firstOrFail();

    asSyndicOf($this->condo, $this->syndic)->getJson('/api/v1/residents/'.$syndicMembership->id)->assertNotFound();
    asSyndicOf($this->condo, $this->syndic)->deleteJson('/api/v1/residents/'.$syndicMembership->id)->assertNotFound();
});

test('residents of another condominium are out of reach', function () {
    $otherCondo = Condominium::factory()->create();
    $otherUnit = Unit::factory()->create(['condominium_id' => $otherCondo->id]);
    $foreign = residentOf($otherCondo, $otherUnit, ['full_name' => 'Morador do Outro']);

    asSyndicOf($this->condo, $this->syndic)->getJson('/api/v1/residents')
        ->assertJsonPath('meta.total', 0);

    // Not found (#45): the answer does not reveal that the id exists.
    asSyndicOf($this->condo, $this->syndic)->getJson('/api/v1/residents/'.$foreign->id)->assertNotFound();
    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$foreign->id, ['relationship' => 'owner'])->assertNotFound();
    asSyndicOf($this->condo, $this->syndic)->deleteJson('/api/v1/residents/'.$foreign->id)->assertNotFound();

    // Moving a resident to a unit of another condominium.
    $mine = residentOf($this->condo, $this->unit);
    asSyndicOf($this->condo, $this->syndic)->patchJson('/api/v1/residents/'.$mine->id, ['unit_id' => $otherUnit->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unit_id');

    expect($foreign->fresh()->is_active)->toBeTrue();
});

test('residents, porters and landlords cannot use the endpoints', function (EnumRoleUser $role) {
    $user = User::factory()->create();
    Membership::factory()->role($role)->create(['user_id' => $user->id, 'condominium_id' => $this->condo->id]);

    actingAsJwt($user, ['X-Condo-Id' => $this->condo->id])->getJson('/api/v1/residents')->assertForbidden();
    actingAsJwt($user, ['X-Condo-Id' => $this->condo->id])->postJson('/api/v1/residents', [])->assertForbidden();
    actingAsJwt($user, ['X-Condo-Id' => $this->condo->id])->postJson('/api/v1/residents/import/preview', [])->assertForbidden();
})->with([
    'resident' => [EnumRoleUser::RESIDENT],
    'porter' => [EnumRoleUser::PORTER],
    'landlord' => [EnumRoleUser::LANDLORD],
]);

test('a syndic registered as resident of a unit keeps the panel', function () {
    // The resident link is older than the management one.
    $user = User::factory()->create();
    residentOf($this->condo, $this->unit, membership: ['user_id' => $user->id]);
    Membership::factory()->syndic()->create(['user_id' => $user->id, 'condominium_id' => $this->condo->id]);

    asSyndicOf($this->condo, $user)->getJson('/api/v1/residents')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    // /me gives one membership per condominium, the syndic one, as the
    // panel picks the membership of the selected condominium by id.
    actingAsJwt($user)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonCount(1, 'data.memberships')
        ->assertJsonPath('data.memberships.0.role', 'syndic')
        ->assertJsonPath('data.memberships.0.condominium.id', $this->condo->id);
});
