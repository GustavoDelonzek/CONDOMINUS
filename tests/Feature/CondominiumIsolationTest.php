<?php

use App\Contracts\WhatsAppProviderInterface;
use App\Http\Middleware\CheckMembership;
use App\Models\Announcement;
use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Support\Facades\Route;

/*
| #49 (former #20-B): isolation between condominiums on every route under
| CheckMembership. A syndic of condominium A must never read, change or
| delete data of condominium B, and listings must never include B's rows.
|
| #45: CheckMembership puts the condominium in the TenantContext before the
| route binding, and the models filter by it (BelongsToCondominium). So:
| - X-Condo-Id of a condominium without an active link: 403
|   MEMBERSHIP_INVALID, before any lookup (the same for an id that exists
|   or not, so nothing is revealed);
| - X-Condo-Id of A and the id of a record of B: 404, as an id that does
|   not exist (the answer does not reveal that the id exists).
*/

/*
| Every route under CheckMembership. The guard test at the end of this file
| fails if a new route is added to the group without being listed here.
| `model` is the class of the route parameter (created in condominium B).
*/
function isolationRoutes(): array
{
    return [
        'dashboard summary' => ['GET', '/api/v1/dashboard/summary', null],
        'dashboard activity' => ['GET', '/api/v1/dashboard/activity', null],
        'search' => ['GET', '/api/v1/search', null],
        'occurrences report' => ['GET', '/api/v1/reports/occurrences', null],
        'membership settings update' => ['PATCH', '/api/v1/memberships/{membership}', Membership::class],
        'blocks index' => ['GET', '/api/v1/blocks', null],
        'blocks store' => ['POST', '/api/v1/blocks', null],
        'blocks show' => ['GET', '/api/v1/blocks/{block}', Block::class],
        'blocks update (put)' => ['PUT', '/api/v1/blocks/{block}', Block::class],
        'blocks update (patch)' => ['PATCH', '/api/v1/blocks/{block}', Block::class],
        'blocks destroy' => ['DELETE', '/api/v1/blocks/{block}', Block::class],
        'units index' => ['GET', '/api/v1/units', null],
        'units store' => ['POST', '/api/v1/units', null],
        'units show' => ['GET', '/api/v1/units/{unit}', Unit::class],
        'units update (put)' => ['PUT', '/api/v1/units/{unit}', Unit::class],
        'units update (patch)' => ['PATCH', '/api/v1/units/{unit}', Unit::class],
        'units destroy' => ['DELETE', '/api/v1/units/{unit}', Unit::class],
        'residents index' => ['GET', '/api/v1/residents', null],
        'residents store' => ['POST', '/api/v1/residents', null],
        'residents show' => ['GET', '/api/v1/residents/{resident}', Membership::class],
        'residents update (put)' => ['PUT', '/api/v1/residents/{resident}', Membership::class],
        'residents update (patch)' => ['PATCH', '/api/v1/residents/{resident}', Membership::class],
        'residents destroy' => ['DELETE', '/api/v1/residents/{resident}', Membership::class],
        'residents import preview' => ['POST', '/api/v1/residents/import/preview', null],
        'residents import commit' => ['POST', '/api/v1/residents/import/commit', null],
        'common areas index' => ['GET', '/api/v1/common-areas', null],
        'common areas store' => ['POST', '/api/v1/common-areas', null],
        'common areas show' => ['GET', '/api/v1/common-areas/{common_area}', CommonArea::class],
        'common areas update (put)' => ['PUT', '/api/v1/common-areas/{common_area}', CommonArea::class],
        'common areas update (patch)' => ['PATCH', '/api/v1/common-areas/{common_area}', CommonArea::class],
        'common areas destroy' => ['DELETE', '/api/v1/common-areas/{common_area}', CommonArea::class],
        'common area availability' => ['GET', '/api/v1/common-areas/{common_area}/availability', CommonArea::class],
        'common area blocks store' => ['POST', '/api/v1/common-areas/{common_area}/blocks', CommonArea::class],
        'reservations index' => ['GET', '/api/v1/reservations', null],
        'reservations store' => ['POST', '/api/v1/reservations', null],
        'reservations update status' => ['PATCH', '/api/v1/reservations/{reservation}', Reservation::class],
        'occurrences index' => ['GET', '/api/v1/occurrences', null],
        'occurrences update status' => ['PATCH', '/api/v1/occurrences/{occurrence}', Occurrence::class],
        'occurrence events index' => ['GET', '/api/v1/occurrences/{occurrence}/events', Occurrence::class],
        'occurrence events store' => ['POST', '/api/v1/occurrences/{occurrence}/events', Occurrence::class],
        'occurrence media show' => ['GET', '/api/v1/occurrences/{occurrence}/media/{media}', Occurrence::class],
        'whatsapp instance show' => ['GET', '/api/v1/whatsapp/instance', null],
        'whatsapp instance connect' => ['POST', '/api/v1/whatsapp/instance', null],
        'whatsapp invite link' => ['GET', '/api/v1/whatsapp/invite-link', null],
        'whatsapp messages' => ['GET', '/api/v1/whatsapp/messages', null],
        'announcements index' => ['GET', '/api/v1/announcements', null],
        'announcements store' => ['POST', '/api/v1/announcements', null],
        'announcements show' => ['GET', '/api/v1/announcements/{announcement}', Announcement::class],
        // The bell (FRONTEND#58): a notification of B is covered in PanelNotificationTest.
        'notifications index' => ['GET', '/api/v1/notifications', null],
        'notifications unread count' => ['GET', '/api/v1/notifications/unread-count', null],
        'notifications read all' => ['POST', '/api/v1/notifications/read-all', null],
        'notification read' => ['PATCH', '/api/v1/notifications/{notification}/read', null],
    ];
}

dataset('condo routes', isolationRoutes());

beforeEach(function () {
    $this->condoA = Condominium::factory()->create();
    $this->condoB = Condominium::factory()->create();
    $this->syndicA = User::factory()->create();

    Membership::factory()->syndic()->create([
        'user_id' => $this->syndicA->id,
        'condominium_id' => $this->condoA->id,
    ]);
});

function isolationUri(string $template, ?string $id): string
{
    return $id === null ? $template : preg_replace('/\{\w+\}/', $id, $template);
}

/*
|--------------------------------------------------------------------------
| X-Condo-Id of a condominium the user does not belong to
|--------------------------------------------------------------------------
*/

test('syndic of A gets 403 on every route with X-Condo-Id of B', function (string $method, string $template, ?string $model) {
    $id = $model ? $model::factory()->create(['condominium_id' => $this->condoB->id])->id : null;

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoB->id])
        ->json($method, isolationUri($template, $id))
        ->assertForbidden()
        ->assertJsonPath('code', 'MEMBERSHIP_INVALID');

    if ($model) {
        expect($model::query()->whereKey($id)->exists())->toBeTrue();
    }
})->with('condo routes');

test('inactive membership in B gets 403 on every route with X-Condo-Id of B', function (string $method, string $template, ?string $model) {
    Membership::factory()->syndic()->inactive()->create([
        'user_id' => $this->syndicA->id,
        'condominium_id' => $this->condoB->id,
    ]);

    $id = $model ? $model::factory()->create(['condominium_id' => $this->condoB->id])->id : null;

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoB->id])
        ->json($method, isolationUri($template, $id))
        ->assertForbidden()
        ->assertJsonPath('code', 'MEMBERSHIP_INVALID');
})->with('condo routes');

/*
|--------------------------------------------------------------------------
| X-Condo-Id of A, id of a resource of B
|--------------------------------------------------------------------------
*/

test('syndic of A cannot show, update or delete a resource of B by id', function (string $resource, string $model, array $payload) {
    $record = $model::factory()->create(['condominium_id' => $this->condoB->id]);
    $before = $record->fresh()->toArray();
    $uri = '/api/v1/'.$resource.'/'.$record->id;

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])->getJson($uri)->assertNotFound();
    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])->putJson($uri, $payload)->assertNotFound();
    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])->patchJson($uri, $payload)->assertNotFound();
    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])->deleteJson($uri)->assertNotFound();

    expect($record->fresh())->not->toBeNull()
        ->and($record->fresh()->toArray())->toBe($before);
})->with([
    'blocks' => ['blocks', Block::class, ['name' => 'Hijacked']],
    'units' => ['units', Unit::class, ['number' => '999', 'floor' => '99']],
    'common areas' => ['common-areas', CommonArea::class, ['name' => 'Hijacked']],
    'residents' => ['residents', Membership::class, ['relationship' => 'owner', 'status' => 'inactive']],
]);

test('syndic of A gets 404 on every route with the id of a record of B', function (string $method, string $template, string $model) {
    $record = $model::factory()->create(['condominium_id' => $this->condoB->id]);
    $before = $record->fresh()->toArray();

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->json($method, isolationUri($template, $record->id))
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    expect($record->fresh()->toArray())->toBe($before);
})->with(array_filter(isolationRoutes(), fn (array $route) => $route[2] !== null));

test('syndic of A cannot change the status of a reservation of B', function () {
    $reservation = Reservation::factory()->create(['condominium_id' => $this->condoB->id]);

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->patchJson('/api/v1/reservations/'.$reservation->id, ['status' => 'confirmed'])
        ->assertNotFound();

    expect($reservation->fresh()->status)->toBe('pending');
});

test('syndic of A cannot change the status of an occurrence of B', function () {
    $occurrence = Occurrence::factory()->create(['condominium_id' => $this->condoB->id]);

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->patchJson('/api/v1/occurrences/'.$occurrence->id, [
            'status' => 'resolved',
            'admin_response' => 'Hijacked',
        ])
        ->assertNotFound();

    $occurrence->refresh();
    expect($occurrence->status)->toBe('open')
        ->and($occurrence->admin_response)->toBeNull();
});

test('syndic of A cannot read or write the timeline of an occurrence of B', function () {
    $occurrence = Occurrence::factory()->create(['condominium_id' => $this->condoB->id]);
    $uri = '/api/v1/occurrences/'.$occurrence->id.'/events';

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->getJson($uri)
        ->assertNotFound();

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->postJson($uri, ['type' => 'internal_note', 'body' => 'Hijacked'])
        ->assertNotFound();

    expect($occurrence->events()->pluck('type')->map->value->all())->toBe(['created']);
});

/*
|--------------------------------------------------------------------------
| Store: cannot create inside B
|--------------------------------------------------------------------------
*/

test('syndic of A cannot create units or common areas in B via condominium_id', function (string $uri, string $model, Closure $payload) {
    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->postJson($uri, $payload($this->condoB))
        ->assertForbidden();

    expect($model::query()->where('condominium_id', $this->condoB->id)->exists())->toBeFalse();
})->with([
    'units' => ['/api/v1/units', Unit::class, fn (Condominium $condo) => [
        'condominium_id' => $condo->id,
        'block_id' => Block::factory()->create(['condominium_id' => $condo->id])->id,
        'number' => '101',
        'floor' => '1',
    ]],
    'common areas' => ['/api/v1/common-areas', CommonArea::class, fn (Condominium $condo) => [
        'condominium_id' => $condo->id,
        'name' => 'Salão',
    ]],
]);

test('block store ignores condominium_id in the body and creates in A', function () {
    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->postJson('/api/v1/blocks', ['name' => 'Bloco X', 'condominium_id' => $this->condoB->id])
        ->assertCreated();

    expect(Block::query()->where('name', 'Bloco X')->sole()->condominium_id)->toBe($this->condoA->id);
});

test('syndic of A cannot create a unit in A attached to a block of B', function () {
    $blockB = Block::factory()->create(['condominium_id' => $this->condoB->id]);

    $response = actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->postJson('/api/v1/units', [
            'condominium_id' => $this->condoA->id,
            'block_id' => $blockB->id,
            'number' => '101',
            'floor' => '1',
        ]);

    expect($response->status())->not->toBe(201)
        ->and(Unit::query()->where('block_id', $blockB->id)->exists())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Listings never include rows of B
|--------------------------------------------------------------------------
*/

test('listings only return rows of the current condominium', function (string $uri, string $model) {
    $ownIds = $model::factory()->count(2)->create(['condominium_id' => $this->condoA->id])->pluck('id')->all();
    $model::factory()->count(3)->create(['condominium_id' => $this->condoB->id]);

    $response = actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->getJson($uri)
        ->assertOk()
        ->assertJsonPath('meta.total', 2);

    expect(collect($response->json('data'))->pluck('id')->sort()->values()->all())
        ->toBe(collect($ownIds)->sort()->values()->all());
})->with([
    'blocks' => ['/api/v1/blocks', Block::class],
    'units' => ['/api/v1/units', Unit::class],
    'common areas' => ['/api/v1/common-areas', CommonArea::class],
    'reservations' => ['/api/v1/reservations', Reservation::class],
    'occurrences' => ['/api/v1/occurrences', Occurrence::class],
    'announcements' => ['/api/v1/announcements', Announcement::class],
]);

test('whatsapp messages only list logs of the current condominium', function () {
    $log = fn (Condominium $condo) => MessageLog::create([
        'condominium_id' => $condo->id,
        'user_id' => User::factory()->create()->id,
        'phone_number' => '5511999999999',
        'direction' => 'inbound',
        'content' => 'Mensagem de '.$condo->name,
    ]);

    $own = $log($this->condoA);
    $log($this->condoB);
    $log($this->condoB);

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->getJson('/api/v1/whatsapp/messages')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $own->id);
});

test('filters pointing to B do not widen the listing', function (string $uri) {
    $blockB = Block::factory()->create(['condominium_id' => $this->condoB->id]);
    Unit::factory()->create(['condominium_id' => $this->condoB->id, 'block_id' => $blockB->id]);
    $areaB = CommonArea::factory()->create(['condominium_id' => $this->condoB->id]);
    Reservation::factory()->create(['condominium_id' => $this->condoB->id, 'common_area_id' => $areaB->id]);

    $uri = strtr($uri, ['{block}' => $blockB->id, '{area}' => $areaB->id]);

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->getJson($uri)
        ->assertOk()
        ->assertJsonPath('meta.total', 0);
})->with([
    'units by block of B' => ['/api/v1/units?block_id={block}'],
    'reservations by common area of B' => ['/api/v1/reservations?common_area_id={area}'],
]);

test('condominium_id filter of B is rejected on blocks and units', function (string $uri) {
    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->getJson($uri.'?condominium_id='.$this->condoB->id)
        ->assertForbidden();
})->with([
    'blocks' => ['/api/v1/blocks'],
    'units' => ['/api/v1/units'],
]);

/*
|--------------------------------------------------------------------------
| WhatsApp instance: never read or touch B's instance
|--------------------------------------------------------------------------
*/

test('whatsapp instance status does not expose the instance of B', function () {
    WhatsappInstance::create([
        'condominium_id' => $this->condoB->id,
        'instance_id' => 'condo-'.$this->condoB->id,
        'instance_token' => 'token-b',
        'status' => 'open',
        'phone_number_connected' => '5511988887777',
    ]);

    $provider = Mockery::mock(WhatsAppProviderInterface::class);
    $provider->shouldNotReceive('getConnectionState');
    app()->instance(WhatsAppProviderInterface::class, $provider);

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->getJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('status', 'not_configured')
        ->assertJsonPath('phone_number_connected', null);
});

test('whatsapp connect creates the instance of A and leaves B untouched', function () {
    $instanceB = WhatsappInstance::create([
        'condominium_id' => $this->condoB->id,
        'instance_id' => 'condo-'.$this->condoB->id,
        'instance_token' => 'token-b',
        'status' => 'open',
        'phone_number_connected' => '5511988887777',
    ]);
    $before = $instanceB->fresh()->toArray();
    $nameA = 'condo-'.$this->condoA->id;

    $provider = Mockery::mock(WhatsAppProviderInterface::class);
    $provider->shouldReceive('createInstance')->once()->with($nameA)->andReturn(['hash' => 'token-a']);
    $provider->shouldReceive('setWebhook')->once()->with($nameA, Mockery::type('string'), Mockery::type('array'));
    $provider->shouldReceive('getConnectionState')->once()->with($nameA)->andReturn('connecting');
    $provider->shouldReceive('getQrCode')->once()->with($nameA)->andReturn('qr-a');
    app()->instance(WhatsAppProviderInterface::class, $provider);

    actingAsJwt($this->syndicA, ['X-Condo-Id' => $this->condoA->id])
        ->postJson('/api/v1/whatsapp/instance')
        ->assertOk()
        ->assertJsonPath('qrcode', 'qr-a');

    expect(WhatsappInstance::where('condominium_id', $this->condoA->id)->sole()->instance_id)->toBe($nameA)
        ->and($instanceB->fresh()->toArray())->toBe($before);
});

/*
|--------------------------------------------------------------------------
| Guard: the dataset covers 100% of the routes under CheckMembership
|--------------------------------------------------------------------------
*/

test('isolation dataset covers every route under CheckMembership', function () {
    $registered = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array(CheckMembership::class, $route->gatherMiddleware(), true))
        ->flatMap(fn ($route) => collect($route->methods())
            ->reject(fn ($method) => $method === 'HEAD')
            ->map(fn ($method) => $method.' /'.$route->uri()))
        ->sort()->values()->all();

    $covered = collect(isolationRoutes())
        ->map(fn ($route) => $route[0].' '.$route[1])
        ->sort()->values()->all();

    expect($covered)->toBe($registered);
});
