<?php

/*
| One side of a race in ReservationRaceTest (#10). Runs in its own PHP
| process, so it has its own Postgres connection and its own transaction,
| like two webhook jobs of the bot running at the same time.
|
| php reservation-race-worker.php '<json>' where json has:
|   mode       book  ReservationBookingService::book()
|              naive the check-then-insert of the code before #10: no lock on
|                    the area; waits until every naive peer has checked
|                    before inserting, so all of them check before any
|                    inserts (the race made certain, not left to chance)
|              hold  a writer that skips the service: brings a canceled
|                    reservation of the night back to pending by hand and
|                    keeps its transaction open until the file "release"
|                    appears. An update, not an insert: an insert would
|                    take a key-share lock on the area (foreign key), which
|                    the service's lock on the area already waits for
|   dir        directory of the barrier files
|   name       this worker, in the barrier files
|   peers      (naive) how many naive workers to wait for
|   area, unit, user, start, end
|
| Barrier: writes "<name>.ready" and waits for "go" (not for hold). Prints
| one JSON line with the outcome.
*/

use App\Enums\ReservationStatus;
use App\Models\CommonArea;
use App\Models\Reservation;
use App\Services\Reservations\BookingRuleViolation;
use App\Services\Reservations\ReservationBookingService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    fwrite(STDERR, "Refusing to race outside a _test database.\n");
    exit(2);
}

$waitFor = function (callable $condition): void {
    $deadline = microtime(true) + 20;
    while (! $condition()) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "Barrier timed out.\n");
            exit(3);
        }
        usleep(5_000);
    }
};
$file = fn (string $name) => $job['dir'].'/'.$name;
$start = CarbonImmutable::parse($job['start']);
$end = CarbonImmutable::parse($job['end']);
$attributes = [
    'condominium_id' => CommonArea::findOrFail($job['area'])->condominium_id,
    'common_area_id' => $job['area'],
    'unit_id' => $job['unit'],
    'user_id' => $job['user'],
    'start_time' => $start,
    'end_time' => $end,
    'status' => ReservationStatus::PENDING->value,
];

if ($job['mode'] === 'hold') {
    $reservation = Reservation::create(['status' => ReservationStatus::CANCELED->value] + $attributes);
    DB::beginTransaction();
    DB::table('reservations')->where('id', $reservation->id)->update(['status' => ReservationStatus::PENDING->value]);
    touch($file($job['name'].'.held'));
    $waitFor(fn () => file_exists($file('release')));
    DB::commit();
    echo json_encode(['ok' => true]), "\n";
    exit(0);
}

touch($file($job['name'].'.ready'));
$waitFor(fn () => file_exists($file('go')));

if ($job['mode'] === 'book') {
    try {
        $reservation = app(ReservationBookingService::class)->book(
            CommonArea::findOrFail($job['area']), $job['unit'], $job['user'], $start, $end,
        );
        echo json_encode(['ok' => true, 'id' => $reservation->id]), "\n";
    } catch (BookingRuleViolation $violation) {
        echo json_encode([
            'ok' => false,
            'code' => $violation->reason,
            'via_constraint' => $violation->getPrevious() instanceof QueryException,
        ]), "\n";
    }
    exit(0);
}

// naive
$checkedFree = null;
try {
    DB::transaction(function () use ($job, $start, $end, $attributes, $file, $waitFor, &$checkedFree) {
        $checkedFree = ! Reservation::query()
            ->where('common_area_id', $job['area'])
            ->whereIn('status', ['pending', 'confirmed', 'blocked'])
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start)
            ->exists();

        touch($file($job['name'].'.checked'));
        $waitFor(fn () => count(glob($job['dir'].'/*.checked')) >= $job['peers']);

        if ($checkedFree) {
            Reservation::create($attributes);
        }
    });
    echo json_encode(['ok' => true, 'checked_free' => $checkedFree]), "\n";
} catch (QueryException $e) {
    echo json_encode(['ok' => false, 'checked_free' => $checkedFree, 'sqlstate' => $e->getCode()]), "\n";
}
