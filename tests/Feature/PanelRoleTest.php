<?php

use App\Http\Enums\EnumRoleUser;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\User;

/*
| #9: the panel is for super admins and management roles (syndic,
| company_admin). Residents, landlords and porters use only WhatsApp and get
| 403 on every route under CheckMembership. Bot messages are syndic-only.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
});

function actingAsRole(Condominium $condo, EnumRoleUser $role): Tests\TestCase
{
    $user = User::factory()->create();

    Membership::factory()->role($role)->create([
        'user_id' => $user->id,
        'condominium_id' => $condo->id,
    ]);

    return actingAsJwt($user, ['X-Condo-Id' => $condo->id]);
}

dataset('panel routes', [
    'dashboard summary' => ['GET', '/api/v1/dashboard/summary'],
    'occurrences report' => ['GET', '/api/v1/reports/occurrences'],
    'blocks index' => ['GET', '/api/v1/blocks'],
    'blocks store' => ['POST', '/api/v1/blocks'],
    'units index' => ['GET', '/api/v1/units'],
    'units store' => ['POST', '/api/v1/units'],
    'common areas index' => ['GET', '/api/v1/common-areas'],
    'common areas store' => ['POST', '/api/v1/common-areas'],
    'reservations index' => ['GET', '/api/v1/reservations'],
    'reservations store' => ['POST', '/api/v1/reservations'],
    'occurrences index' => ['GET', '/api/v1/occurrences'],
    'whatsapp instance show' => ['GET', '/api/v1/whatsapp/instance'],
    'whatsapp instance connect' => ['POST', '/api/v1/whatsapp/instance'],
    'whatsapp messages' => ['GET', '/api/v1/whatsapp/messages'],
]);

dataset('non-panel roles', [
    'resident' => [EnumRoleUser::RESIDENT],
    'landlord' => [EnumRoleUser::LANDLORD],
    'porter' => [EnumRoleUser::PORTER],
]);

test('non-panel roles get 403 on panel routes', function (EnumRoleUser $role, string $method, string $uri) {
    actingAsRole($this->condo, $role)
        ->json($method, $uri)
        ->assertForbidden();
})->with('non-panel roles')->with('panel routes');

test('resident gets 403 on panel routes with a model in the url', function () {
    $occurrence = App\Models\Occurrence::factory()->create(['condominium_id' => $this->condo->id]);
    $reservation = App\Models\Reservation::factory()->create(['condominium_id' => $this->condo->id]);

    actingAsRole($this->condo, EnumRoleUser::RESIDENT)
        ->patchJson('/api/v1/occurrences/'.$occurrence->id, ['status' => 'resolved'])
        ->assertForbidden();

    actingAsRole($this->condo, EnumRoleUser::RESIDENT)
        ->getJson('/api/v1/occurrences/'.$occurrence->id.'/events')
        ->assertForbidden();

    actingAsRole($this->condo, EnumRoleUser::RESIDENT)
        ->postJson('/api/v1/occurrences/'.$occurrence->id.'/events', ['type' => 'internal_note', 'body' => 'x'])
        ->assertForbidden();

    actingAsRole($this->condo, EnumRoleUser::RESIDENT)
        ->patchJson('/api/v1/reservations/'.$reservation->id, ['status' => 'approved'])
        ->assertForbidden();
});

test('resident gets 403 on show, update and destroy of blocks, units and common areas', function (string $resource, string $model) {
    $record = $model::factory()->create(['condominium_id' => $this->condo->id]);
    $uri = '/api/v1/'.$resource.'/'.$record->id;

    actingAsRole($this->condo, EnumRoleUser::RESIDENT)->getJson($uri)->assertForbidden();
    actingAsRole($this->condo, EnumRoleUser::RESIDENT)->putJson($uri, [])->assertForbidden();
    actingAsRole($this->condo, EnumRoleUser::RESIDENT)->deleteJson($uri)->assertForbidden();

    expect($model::query()->whereKey($record->id)->exists())->toBeTrue();
})->with([
    'blocks' => ['blocks', App\Models\Block::class],
    'units' => ['units', App\Models\Unit::class],
    'common areas' => ['common-areas', App\Models\CommonArea::class],
]);

test('super admin with a resident membership can access the panel', function () {
    $user = User::factory()->superAdmin()->create();

    Membership::factory()->role(EnumRoleUser::RESIDENT)->create([
        'user_id' => $user->id,
        'condominium_id' => $this->condo->id,
    ]);

    actingAsJwt($user, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/occurrences')
        ->assertOk();
});

test('management roles can access the panel', function (EnumRoleUser $role) {
    actingAsRole($this->condo, $role)
        ->getJson('/api/v1/occurrences')
        ->assertOk();
})->with([
    'syndic' => [EnumRoleUser::SYNDIC],
    'company_admin' => [EnumRoleUser::COMPANY_ADMIN],
]);

test('super admin without membership can access the panel', function () {
    actingAsJwt(User::factory()->superAdmin()->create(), ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/occurrences')
        ->assertOk();
});

test('whatsapp messages are listed for the syndic', function () {
    actingAsRole($this->condo, EnumRoleUser::SYNDIC)
        ->getJson('/api/v1/whatsapp/messages')
        ->assertOk();
});

test('whatsapp messages are listed for a super admin', function () {
    actingAsJwt(User::factory()->superAdmin()->create(), ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/whatsapp/messages')
        ->assertOk();
});

test('company admin gets 403 on whatsapp messages', function () {
    actingAsRole($this->condo, EnumRoleUser::COMPANY_ADMIN)
        ->getJson('/api/v1/whatsapp/messages')
        ->assertForbidden();
});
