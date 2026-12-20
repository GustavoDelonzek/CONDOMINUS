<?php

use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
| #80: occurrences, reservations and messages show the name each
| condominium gave to the person (memberships.display_name, #15), with
| full_name as fallback; never the name typed by another condominium.
| All names and numbers are fictitious.
*/

beforeEach(function () {
    fakeWhatsApp();
    $this->condoA = Condominium::factory()->create();
    $this->condoB = Condominium::factory()->create();
    $this->person = User::factory()->create(['full_name' => 'Nome Global', 'phone_number' => '+5541900003333']);

    foreach ([[$this->condoA, 'Ana do 101'], [$this->condoB, 'Ana Souza (B)']] as [$condo, $name]) {
        Membership::factory()->create([
            'user_id' => $this->person->id,
            'condominium_id' => $condo->id,
            'display_name' => $name,
        ]);
        Occurrence::factory()->create(['condominium_id' => $condo->id, 'user_id' => $this->person->id]);
        Reservation::factory()->create(['condominium_id' => $condo->id, 'user_id' => $this->person->id]);
        MessageLog::create([
            'condominium_id' => $condo->id,
            'user_id' => $this->person->id,
            'phone_number' => $this->person->phone_number,
            'direction' => 'inbound',
            'status' => 'received',
            'content' => 'Oi',
        ]);
    }
});

it('shows the name each condominium gave in the listings', function (Condominium $condo, string $name, string $other) {
    $client = actingAsSyndic($condo);

    foreach (['/api/v1/occurrences', '/api/v1/reservations', '/api/v1/whatsapp/messages'] as $url) {
        $response = $client->getJson($url)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.full_name', $name);

        expect($response->getContent())->not->toContain($other)
            ->and($response->getContent())->not->toContain('Nome Global');
    }
})->with([
    'condominium A' => fn () => [$this->condoA, 'Ana do 101', 'Ana Souza (B)'],
    'condominium B' => fn () => [$this->condoB, 'Ana Souza (B)', 'Ana do 101'],
]);

it('falls back to the person name when the condominium gave none', function () {
    $condo = Condominium::factory()->create();
    Membership::factory()->create(['user_id' => $this->person->id, 'condominium_id' => $condo->id, 'display_name' => null]);
    Occurrence::factory()->create(['condominium_id' => $condo->id, 'user_id' => $this->person->id]);

    actingAsSyndic($condo)->getJson('/api/v1/occurrences')->assertOk()
        ->assertJsonPath('data.0.user.full_name', 'Nome Global');
});

it('falls back to the person name when there is no link in the condominium', function () {
    $condo = Condominium::factory()->create();
    Reservation::factory()->create(['condominium_id' => $condo->id, 'user_id' => $this->person->id]);

    actingAsSyndic($condo)->getJson('/api/v1/reservations')->assertOk()
        ->assertJsonPath('data.0.user.full_name', 'Nome Global');
});

it('prefers the link of the unit of the record', function () {
    $unit = Unit::factory()->create(['condominium_id' => $this->condoA->id]);
    $this->travel(1)->minutes();
    Membership::factory()->create([
        'user_id' => $this->person->id,
        'condominium_id' => $this->condoA->id,
        'unit_id' => $unit->id,
        'display_name' => 'Ana da unidade',
    ]);
    Occurrence::query()->where('condominium_id', $this->condoA->id)->update(['unit_id' => $unit->id]);

    actingAsSyndic($this->condoA)->getJson('/api/v1/occurrences')->assertOk()
        ->assertJsonPath('data.0.user.full_name', 'Ana da unidade');
});

it('picks the same link every time when two were created together', function () {
    $user = User::factory()->create(['full_name' => 'Nome Global']);
    $condo = Condominium::factory()->create();
    $at = now()->startOfSecond();

    foreach (['ffffffff-0000-4000-8000-000000000000' => 'Bia do 202', '00000000-0000-4000-8000-000000000000' => 'Bia do 101'] as $id => $name) {
        Membership::factory()->create([
            'id' => $id,
            'user_id' => $user->id,
            'condominium_id' => $condo->id,
            'unit_id' => Unit::factory()->create(['condominium_id' => $condo->id])->id,
            'display_name' => $name,
            'created_at' => $at,
        ]);
    }

    expect($user->fresh()->displayNameIn($condo->id))->toBe('Bia do 101');
});

it('shows the condominium name in the answers to an edit', function () {
    $client = actingAsSyndic($this->condoB);
    $occurrence = Occurrence::where('condominium_id', $this->condoB->id)->firstOrFail();
    $reservation = Reservation::where('condominium_id', $this->condoB->id)->firstOrFail();

    $client->patchJson('/api/v1/occurrences/'.$occurrence->id, ['status' => 'in_progress', 'notify_resident' => false])
        ->assertOk()
        ->assertJsonPath('data.user.full_name', 'Ana Souza (B)');
    $client->patchJson('/api/v1/reservations/'.$reservation->id, ['status' => 'confirmed', 'notify_resident' => false])
        ->assertOk()
        ->assertJsonPath('data.user.full_name', 'Ana Souza (B)');
});

it('loads the names without a query per row', function (string $url, callable $create) {
    $condo = Condominium::factory()->create();
    $client = actingAsSyndic($condo);

    $queriesFor = function (int $rows) use ($condo, $client, $url, $create) {
        foreach (range(1, $rows) as $i) {
            $user = User::factory()->create();
            Membership::factory()->create(['user_id' => $user->id, 'condominium_id' => $condo->id, 'display_name' => "Pessoa {$i}"]);
            $create($condo, $user);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $client->getJson($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    // Warm-up: the first request of a test loads what is cached afterwards.
    $client->getJson($url)->assertOk();

    $one = $queriesFor(1);
    $many = $queriesFor(4);

    expect($many)->toBe($one);
})->with([
    'occurrences' => ['/api/v1/occurrences', fn ($condo, $user) => Occurrence::factory()->create(['condominium_id' => $condo->id, 'user_id' => $user->id])],
    'reservations' => ['/api/v1/reservations', fn ($condo, $user) => Reservation::factory()->create(['condominium_id' => $condo->id, 'user_id' => $user->id])],
    'messages' => ['/api/v1/whatsapp/messages', fn ($condo, $user) => MessageLog::create([
        'condominium_id' => $condo->id,
        'user_id' => $user->id,
        'phone_number' => $user->phone_number,
        'direction' => 'inbound',
        'status' => 'received',
        'content' => 'Oi',
    ])],
]);
