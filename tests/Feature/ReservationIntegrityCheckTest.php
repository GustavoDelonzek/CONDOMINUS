<?php

use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
| reservations:check-integrity (#78): what would abort the migration
| 2026_12_19_000009 on a database with old reservations.
|
| The test database is already migrated, so the constraints refuse the bad
| rows. Each test brings the table back to the state before the migration
| by dropping the constraints (and NOT NULLs, and the cancel columns) with
| ALTER TABLE inside the test: DDL is transactional in Postgres, so the
| RefreshDatabase rollback restores the schema at the end of the test.
*/

const INTEGRITY_SP = 'America/Sao_Paulo';

beforeEach(function () {
    $this->condo = Condominium::factory()->create(['timezone' => INTEGRITY_SP]);
    $this->area = CommonArea::factory()->create(['condominium_id' => $this->condo->id]);
    $this->otherArea = CommonArea::factory()->create(['condominium_id' => $this->condo->id]);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->resident = User::factory()->create();
});

function integrityAt(string $time): CarbonImmutable
{
    return CarbonImmutable::parse("2027-01-10 {$time}", INTEGRITY_SP);
}

/** A reservation of the area from $start to $end (local times on 10/01/2027), created at $createdAt. */
function integrityReservation(string $start, string $end, string $status, string $createdAt, array $extra = []): Reservation
{
    return Reservation::factory()->create([
        'condominium_id' => test()->condo->id,
        'common_area_id' => test()->area->id,
        'unit_id' => test()->unit->id,
        'user_id' => test()->resident->id,
        'start_time' => integrityAt($start),
        'end_time' => integrityAt($end),
        'status' => $status,
        'created_at' => CarbonImmutable::parse($createdAt, INTEGRITY_SP),
        ...$extra,
    ]);
}

/** The table as the old bot left it: no exclusion constraint. */
function dropOverlapConstraint(): void
{
    DB::statement('ALTER TABLE reservations DROP CONSTRAINT reservations_no_overlap');
}

/** The table before 000009: start, end and status nullable, no CHECKs. */
function dropNotNullAndChecks(): void
{
    DB::statement('ALTER TABLE reservations DROP CONSTRAINT reservations_end_after_start');
    DB::statement('ALTER TABLE reservations DROP CONSTRAINT reservations_status_valid');
    DB::statement('ALTER TABLE reservations DROP CONSTRAINT reservations_unit_unless_block');
    DB::statement('ALTER TABLE reservations ALTER COLUMN start_time DROP NOT NULL');
    DB::statement('ALTER TABLE reservations ALTER COLUMN end_time DROP NOT NULL');
    DB::statement('ALTER TABLE reservations ALTER COLUMN status DROP NOT NULL');
}

/** Adds the constraint back as the migration does; the SQLSTATE if it fails. */
function readdOverlapConstraint(): ?string
{
    try {
        DB::transaction(fn () => DB::statement(<<<'SQL'
            ALTER TABLE reservations ADD CONSTRAINT reservations_no_overlap
            EXCLUDE USING gist (common_area_id WITH =, tstzrange(start_time, end_time, '[)') WITH &&)
            WHERE (status IN ('pending', 'confirmed', 'blocked') AND deleted_at IS NULL)
            SQL));
    } catch (QueryException $e) {
        return $e->getCode();
    }

    return null;
}

it('passes on clean data', function () {
    integrityReservation('10:00', '11:00', 'confirmed', '2027-01-01 09:00');
    integrityReservation('11:00', '12:00', 'pending', '2027-01-02 09:00');

    $this->artisan('reservations:check-integrity')
        ->expectsOutputToContain('Nenhuma reserva viola as restrições')
        ->assertSuccessful();
});

it('lists overlaps without changing anything by default', function () {
    dropOverlapConstraint();
    $old = integrityReservation('10:00', '12:00', 'confirmed', '2027-01-01 09:00');
    $new = integrityReservation('11:00', '13:00', 'pending', '2027-01-02 09:00');

    $this->artisan('reservations:check-integrity')
        ->expectsOutputToContain('Sobrepostas a uma reserva mais antiga')
        ->expectsOutputToContain('Nada foi alterado')
        ->assertFailed();

    expect($old->fresh()->status)->toBe('confirmed')
        ->and($new->fresh()->status)->toBe('pending')
        ->and(readdOverlapConstraint())->toBe('23P01');
});

it('keeps the oldest of each overlap and cancels the others with a system reason', function () {
    dropOverlapConstraint();
    Log::spy();

    // A is the oldest. B overlaps A; C overlaps B but not A, so it stays:
    // B is canceled, overlap is not transitive. D (blocked) overlaps A.
    $a = integrityReservation('10:00', '12:00', 'pending', '2027-01-01 09:00');
    $b = integrityReservation('11:00', '13:00', 'confirmed', '2027-01-02 09:00');
    $c = integrityReservation('12:00', '14:00', 'confirmed', '2027-01-03 09:00');
    $d = integrityReservation('09:00', '10:30', 'blocked', '2027-01-04 09:00', ['unit_id' => null, 'user_id' => null]);

    // Do not count: they do not hold the period, are deleted or in another area.
    $canceled = integrityReservation('10:00', '12:00', 'canceled', '2026-12-01 09:00');
    $deleted = integrityReservation('10:00', '12:00', 'confirmed', '2026-12-02 09:00');
    $deleted->delete();
    $other = integrityReservation('10:00', '12:00', 'confirmed', '2027-01-05 09:00', ['common_area_id' => $this->otherArea->id]);

    $this->artisan('reservations:check-integrity --fix')->assertSuccessful();

    expect($a->fresh()->status)->toBe('pending')
        ->and($c->fresh()->status)->toBe('confirmed')
        ->and($other->fresh()->status)->toBe('confirmed')
        ->and($canceled->fresh()->status)->toBe('canceled')
        ->and(Reservation::withTrashed()->find($deleted->id)->status)->toBe('confirmed');

    foreach ([$b, $d] as $loser) {
        $loser = $loser->fresh();
        expect($loser->status)->toBe('canceled')
            ->and($loser->canceled_at)->not->toBeNull()
            ->and($loser->canceled_by)->toBeNull()
            ->and($loser->cancel_reason)->toBe("Cancelada pelo sistema: conflito de horário com a reserva RS-{$a->number}, feita antes.");
    }

    Log::shouldHaveReceived('warning')->twice();

    // The migration would pass now, and a second run finds nothing.
    expect(readdOverlapConstraint())->toBeNull();
    $this->artisan('reservations:check-integrity')->assertSuccessful();
});

it('breaks a tie of created_at by id', function () {
    dropOverlapConstraint();
    $first = integrityReservation('10:00', '12:00', 'pending', '2027-01-01 09:00');
    $second = integrityReservation('10:00', '12:00', 'pending', '2027-01-01 09:00');
    [$keep, $lose] = strcmp($first->id, $second->id) < 0 ? [$first, $second] : [$second, $first];

    $this->artisan('reservations:check-integrity --fix')->assertSuccessful();

    expect($keep->fresh()->status)->toBe('pending')
        ->and($lose->fresh()->status)->toBe('canceled');
});

it('cancels the ones without status and fails on the ones only a person can fix', function () {
    // tstzrange() itself refuses end < start, so the exclusion goes too.
    dropOverlapConstraint();
    dropNotNullAndChecks();
    $noStatus = integrityReservation('10:00', '11:00', 'pending', '2027-01-01 09:00');
    $noStart = integrityReservation('12:00', '13:00', 'pending', '2027-01-01 09:00');
    $backwards = integrityReservation('14:00', '15:00', 'pending', '2027-01-01 09:00');
    $unknown = integrityReservation('16:00', '17:00', 'pending', '2027-01-01 09:00');
    DB::table('reservations')->where('id', $noStatus->id)->update(['status' => null]);
    DB::table('reservations')->where('id', $noStart->id)->update(['start_time' => null]);
    DB::table('reservations')->where('id', $backwards->id)->update(['end_time' => integrityAt('13:00')]);
    DB::table('reservations')->where('id', $unknown->id)->update(['status' => 'approved']);

    $this->artisan('reservations:check-integrity --fix')
        ->expectsOutputToContain('Precisam de correção manual')
        ->expectsOutputToContain('início ou fim nulo')
        ->expectsOutputToContain('fim não é depois do início')
        ->expectsOutputToContain('status desconhecido "approved"')
        ->assertFailed();

    expect($noStatus->fresh()->status)->toBe('canceled')
        ->and($noStatus->fresh()->cancel_reason)->toBe('Cancelada pelo sistema: reserva sem status.')
        ->and(DB::table('reservations')->where('id', $noStart->id)->value('start_time'))->toBeNull()
        ->and(DB::table('reservations')->where('id', $unknown->id)->value('status'))->toBe('approved');
});

it('records the reason in decision_reason on the schema before the migration', function () {
    dropOverlapConstraint();
    $old = integrityReservation('10:00', '12:00', 'confirmed', '2027-01-01 09:00');
    $new = integrityReservation('11:00', '13:00', 'confirmed', '2027-01-02 09:00');
    DB::statement('ALTER TABLE reservations DROP COLUMN canceled_by, DROP COLUMN canceled_at, DROP COLUMN cancel_reason');

    $this->artisan('reservations:check-integrity --fix')->assertSuccessful();

    $row = DB::table('reservations')->where('id', $new->id)->first();
    expect($row->status)->toBe('canceled')
        ->and($row->decision_reason)->toBe("Cancelada pelo sistema: conflito de horário com a reserva RS-{$old->number}, feita antes.")
        ->and($row->decided_at)->not->toBeNull()
        ->and(DB::table('reservations')->where('id', $old->id)->value('status'))->toBe('confirmed');
});

it('keeps the syndic decision on the schema before the migration', function () {
    dropOverlapConstraint();
    $old = integrityReservation('10:00', '12:00', 'pending', '2027-01-01 09:00');
    $decidedAt = CarbonImmutable::parse('2027-01-03 10:00', INTEGRITY_SP);
    $new = integrityReservation('11:00', '13:00', 'confirmed', '2027-01-02 09:00', [
        'decided_at' => $decidedAt,
        'decision_reason' => 'Aprovada.',
    ]);
    DB::statement('ALTER TABLE reservations DROP COLUMN canceled_by, DROP COLUMN canceled_at, DROP COLUMN cancel_reason');

    $this->artisan('reservations:check-integrity --fix')->assertSuccessful();

    $row = DB::table('reservations')->where('id', $new->id)->first();
    expect($row->status)->toBe('canceled')
        ->and($row->decision_reason)->toBe('Aprovada.')
        ->and(CarbonImmutable::parse($row->decided_at)->equalTo($decidedAt))->toBeTrue()
        ->and(DB::table('reservations')->where('id', $old->id)->value('status'))->toBe('pending');
});
