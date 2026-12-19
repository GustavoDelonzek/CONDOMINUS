<?php

use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| Race tests (#10): two requests at the same time, one reservation
|--------------------------------------------------------------------------
|
| A race cannot happen inside one test: RefreshDatabase runs the test in a
| single transaction on a single connection. So each side of the race is a
| separate PHP process (tests/Support/reservation-race-worker.php) with its
| own connection, like two webhook jobs of the bot. The data they share is
| committed through the connection "race", which RefreshDatabase does not
| wrap, and deleted at the end.
|
| Barrier files keep the timing from being luck: the workers start
| together ("go"), and in the naive case each one checks before any of
| them inserts. How each test proves its point is written above it.
*/

const RACE_SP = 'America/Sao_Paulo';

beforeEach(function () {
    config(['database.connections.race' => config('database.connections.'.config('database.default'))]);
    DB::purge('race');

    $this->dir = sys_get_temp_dir().'/reservation-race-'.Str::random(8);
    mkdir($this->dir);

    $this->condo = Condominium::factory()->connection('race')->create(['timezone' => RACE_SP]);
    $block = Block::factory()->connection('race')->create(['condominium_id' => $this->condo->id]);
    $this->units = collect(range(1, 5))->map(fn () => Unit::factory()->connection('race')->create([
        'condominium_id' => $this->condo->id,
        'block_id' => $block->id,
    ]));
    $this->users = collect(range(1, 5))->map(fn () => User::factory()->connection('race')->create());
    $this->area = CommonArea::factory()->connection('race')->create([
        'condominium_id' => $this->condo->id,
        'booking_rules' => [
            'slots' => [['label' => 'Noite', 'start' => '18:00', 'end' => '23:00']],
            'min_advance_hours' => 0,
            'max_reservations_per_unit_per_month' => 1,
            'requires_approval' => true,
        ],
    ]);

    // A night of the next month, inside the advance window.
    $night = CarbonImmutable::now(RACE_SP)->startOfMonth()->addMonth()->addDay()->setTime(18, 0);
    $this->night = [$night, $night->setTime(23, 0)];
});

afterEach(function () {
    DB::connection('race')->table('condominiums')->where('id', $this->condo->id)->delete();
    DB::connection('race')->table('users')->whereIn('id', $this->users->pluck('id'))->delete();
    DB::disconnect('race');

    array_map('unlink', glob($this->dir.'/*'));
    rmdir($this->dir);
});

function raceWorker(array $job): Process
{
    $config = config('database.connections.race');

    $process = new Process(
        [PHP_BINARY, base_path('tests/Support/reservation-race-worker.php'), json_encode($job + ['dir' => test()->dir])],
        base_path(),
        [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_DATABASE' => $config['database'],
            'DB_USERNAME' => $config['username'],
            'DB_PASSWORD' => (string) $config['password'],
        ],
        timeout: 60,
    );
    $process->start();

    return $process;
}

function raceJob(string $mode, string $name, int $unit, CarbonImmutable $start, CarbonImmutable $end, array $extra = []): array
{
    return [
        'mode' => $mode,
        'name' => $name,
        'area' => test()->area->id,
        'unit' => test()->units[$unit]->id,
        'user' => test()->users[$unit]->id,
        'start' => $start->toIso8601String(),
        'end' => $end->toIso8601String(),
    ] + $extra;
}

function waitUntil(callable $condition, string $what): void
{
    $deadline = microtime(true) + 20;
    while (! $condition()) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out waiting for {$what}.");
        }
        usleep(5_000);
    }
}

/**
 * Releases the workers together and returns what each one printed.
 *
 * @param  list<Process>  $workers
 * @return list<array>
 */
function runRace(array $workers): array
{
    waitUntil(fn () => count(glob(test()->dir.'/*.ready')) === count($workers), 'the workers');
    touch(test()->dir.'/go');

    return array_map(function (Process $worker) {
        $worker->wait();
        expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput());

        return json_decode(trim($worker->getOutput()), true);
    }, $workers);
}

function raceReservations(): \Illuminate\Support\Collection
{
    return DB::connection('race')->table('reservations')->where('common_area_id', test()->area->id)->get();
}

/*
| Five units ask for the same night at the same time through the service:
| one gets it, the other four are told the period is taken. The lock on
| the area makes them take turns, and the constraint stands behind it.
*/
it('gives one night asked by five units at once to exactly one of them', function () {
    [$start, $end] = $this->night;

    $results = runRace(array_map(
        fn (int $i) => raceWorker(raceJob('book', "w{$i}", $i, $start, $end)),
        range(0, 4),
    ));

    expect(collect($results)->where('ok', true))->toHaveCount(1)
        ->and(collect($results)->where('ok', false)->pluck('code')->unique()->all())->toBe(['SLOT_TAKEN'])
        ->and(raceReservations())->toHaveCount(1);
});

/*
| The bug of #10 replayed: the old check-then-insert, without the lock.
| Both workers check, both see the night free (checked_free), and only
| then do they insert. Without the exclusion constraint both inserts would
| pass and the night would be booked twice. With it, Postgres refuses the
| second one (23P01): the guarantee holds even for code that forgets the
| lock.
*/
it('refuses in the database the second of two bookings that both saw the night free', function () {
    [$start, $end] = $this->night;

    $results = runRace([
        raceWorker(raceJob('naive', 'a', 0, $start, $end, ['peers' => 2])),
        raceWorker(raceJob('naive', 'b', 1, $start, $end, ['peers' => 2])),
    ]);

    expect(collect($results)->pluck('checked_free')->all())->toBe([true, true])
        ->and(collect($results)->where('ok', true))->toHaveCount(1)
        ->and(collect($results)->where('ok', false)->pluck('sqlstate')->all())->toBe(['23P01'])
        ->and(raceReservations())->toHaveCount(1);
});

/*
| The service against a writer it does not know about (one that skipped
| the lock): the writer brings a canceled reservation of the night back to
| pending by hand and holds its transaction open. The service locks the
| area, checks, sees nothing (not committed yet), inserts, and waits on
| the constraint; the test sees it waiting before letting the writer
| commit. (An insert by the writer would not show this: through the
| foreign key it locks the area row, so the service would wait at its
| lock on the area and then see the row in its check.) The refusal of the constraint reaches the resident as the same
| friendly SLOT_TAKEN, not as an error.
*/
it('turns a refusal of the constraint into SLOT_TAKEN', function () {
    [$start, $end] = $this->night;

    $holder = raceWorker(raceJob('hold', 'holder', 0, $start, $end));
    waitUntil(fn () => file_exists($this->dir.'/holder.held'), 'the holder');

    touch($this->dir.'/go');
    $booker = raceWorker(raceJob('book', 'booker', 1, $start, $end));

    $database = config('database.connections.race.database');
    waitUntil(fn () => DB::connection('race')->scalar(
        "select count(*) from pg_stat_activity where datname = ? and wait_event_type = 'Lock'",
        [$database],
    ) > 0, 'the booking to wait on the lock');
    touch($this->dir.'/release');

    $holder->wait();
    $booker->wait();
    expect($booker->getExitCode())->toBe(0, $booker->getErrorOutput());

    expect(json_decode(trim($booker->getOutput()), true))->toBe(['ok' => false, 'code' => 'SLOT_TAKEN', 'via_constraint' => true])
        ->and(raceReservations())->toHaveCount(1);
});

/*
| The monthly limit (1 per unit per month here) is a rule the database
| cannot express. The same unit asks for two different nights of the same
| month at once: the lock on the area makes the second request count the
| first, so only one passes.
*/
it('keeps the monthly limit when the same unit books two nights at once', function () {
    [$start, $end] = $this->night;

    $results = runRace([
        raceWorker(raceJob('book', 'first', 0, $start, $end)),
        raceWorker(raceJob('book', 'second', 0, $start->addDay(), $end->addDay())),
    ]);

    expect(collect($results)->where('ok', true))->toHaveCount(1)
        ->and(collect($results)->where('ok', false)->pluck('code')->all())->toBe(['MONTHLY_LIMIT'])
        ->and(raceReservations())->toHaveCount(1);
});
