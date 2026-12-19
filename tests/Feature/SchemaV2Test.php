<?php

/*
|--------------------------------------------------------------------------
| Schema v2
|--------------------------------------------------------------------------
|
| Rules the database enforces on its own after the migrations rewrite
| (#15, #35, #37). Each constraint violation is the last statement of its
| test, because Postgres aborts the surrounding transaction after an error.
|
*/

use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

it('stores a WhatsApp-only resident without email or password', function () {
    $user = User::factory()->create(['email' => null, 'password' => null]);

    expect($user->fresh())
        ->email->toBeNull()
        ->password->toBeNull();
});

it('gives new condominiums the Sao Paulo timezone by default', function () {
    $condo = Condominium::factory()->create();

    expect($condo->fresh()->timezone)->toBe('America/Sao_Paulo');
});

it('keeps the instant of a timestamp written with a non-UTC offset', function () {
    $local = CarbonImmutable::parse('2026-12-19 14:00', 'America/Sao_Paulo');
    $occurrence = Occurrence::factory()->create(['resolved_at' => $local]);

    // 14:00 in Sao Paulo is 17:00 UTC. A column without time zone would drop
    // the offset and read back 14:00 UTC, three hours off.
    expect($occurrence->fresh()->resolved_at->equalTo($local))->toBeTrue()
        ->and($occurrence->fresh()->resolved_at->utc()->format('H:i'))->toBe('17:00');
});

it('compares query bindings in their own offset', function () {
    $occurrence = Occurrence::factory()->create([
        'resolved_at' => CarbonImmutable::parse('2026-12-19 17:00', 'UTC'),
    ]);
    $saoPaulo = fn (string $time) => CarbonImmutable::parse("2026-12-19 {$time}", 'America/Sao_Paulo');

    // 17:00 UTC is 14:00 in Sao Paulo: after 13:59 there, not after 14:01.
    expect(Occurrence::where('resolved_at', '>', $saoPaulo('13:59'))->pluck('id')->all())->toBe([$occurrence->id])
        ->and(Occurrence::where('resolved_at', '>', $saoPaulo('14:01'))->exists())->toBeFalse();
});

it('requires a condominium on every membership', function () {
    Membership::factory()->create(['condominium_id' => null]);
})->throws(QueryException::class, 'condominium_id');

it('rejects a second active syndic membership in the same condominium', function () {
    $existing = Membership::factory()->syndic()->create();

    // unit_id is null for both rows; NULLS NOT DISTINCT makes them collide.
    Membership::factory()->syndic()->create([
        'user_id' => $existing->user_id,
        'condominium_id' => $existing->condominium_id,
    ]);
})->throws(QueryException::class, 'memberships_unique_active');

it('allows recreating a membership after the old one was soft deleted', function () {
    $old = Membership::factory()->syndic()->create();
    $old->delete();

    $new = Membership::factory()->syndic()->create([
        'user_id' => $old->user_id,
        'condominium_id' => $old->condominium_id,
    ]);

    expect(Membership::withTrashed()->where('user_id', $old->user_id)->count())->toBe(2)
        ->and($new->exists)->toBeTrue();
});

it('allows the same protocol number in different condominiums', function () {
    $a = Occurrence::factory()->create();
    $b = Occurrence::factory()->create();

    expect([$a->number, $b->number])->toBe([1, 1])
        ->and($a->condominium_id)->not->toBe($b->condominium_id);
});

it('rejects a repeated protocol number within one condominium', function () {
    $first = Occurrence::factory()->create();
    $second = Occurrence::factory()->create(['condominium_id' => $first->condominium_id]);

    Occurrence::whereKey($second->id)->update(['number' => $first->number]);
})->throws(QueryException::class, 'occurrences_condominium_id_number_unique');
