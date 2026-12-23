<?php

use App\Enums\OccurrenceEventType;
use App\Models\Block;
use App\Models\BotConversation;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Services\Reservations\BookingRules;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

/** Rows per table touched by the demo seed, to compare two runs. */
function demoCounts(): array
{
    return [
        'condominiums' => Condominium::count(),
        'blocks' => Block::count(),
        'units' => Unit::count(),
        'users' => User::count(),
        'memberships' => Membership::count(),
        'common_areas' => CommonArea::count(),
        'occurrences' => Occurrence::count(),
        'occurrence_events' => OccurrenceEvent::count(),
        'reservations' => Reservation::count(),
    ];
}

it('seeds a demonstration condominium with history for the panel', function () {
    $this->seed(DemoSeeder::class);

    $condo = Condominium::where('name', DemoSeeder::CONDOMINIUM)->firstOrFail();
    expect($condo->timezone)->toBe('America/Sao_Paulo')
        ->and($condo->blocks()->count())->toBe(2)
        ->and($condo->units()->count())->toBe(16);

    $syndic = User::where('email', DemoSeeder::SYNDIC_EMAIL)->firstOrFail();
    expect(Membership::where('user_id', $syndic->id)->where('condominium_id', $condo->id)->value('role'))->toBe('syndic')
        ->and($syndic->password)->not->toBeNull();

    $residents = Membership::where('condominium_id', $condo->id)->where('role', 'resident')->with('user')->get();
    expect($residents)->toHaveCount(10);
    // Fictitious phones only, in the +55 11 90000-01xx range.
    $residents->each(fn (Membership $m) => expect($m->user->phone_number)->toMatch('/^\+55119000001\d\d$/'));

    // One porter (#90): no unit, no panel login, fictitious phone.
    $porter = Membership::where('condominium_id', $condo->id)->where('role', 'porter')->with('user')->sole();
    expect($porter)
        ->unit_id->toBeNull()
        ->is_active->toBeTrue()
        ->and($porter->user->phone_number)->toBe(DemoSeeder::PORTER_PHONE)->toMatch('/^\+55119000001\d\d$/')
        ->and($porter->user->email)->toBeNull()
        ->and($porter->user->password)->toBeNull();

    $condo->commonAreas->each(fn (CommonArea $area) => expect(BookingRules::from($area->booking_rules)->slots[0]['label'])->not->toBe(BookingRules::WHOLE_DAY));

    $statuses = Occurrence::where('condominium_id', $condo->id)->pluck('status')->countBy();
    expect($statuses->keys()->sort()->values()->all())->toBe(['closed', 'in_progress', 'open', 'resolved']);

    $leak = Occurrence::where('condominium_id', $condo->id)->where('description', 'like', 'Água pingando%')->firstOrFail();
    expect($leak->events->pluck('type')->map->value->all())->toBe([
        'created', 'public_reply', 'status_changed', 'internal_note', 'public_reply', 'status_changed', 'status_changed',
    ])
        ->and($leak->first_response_at->lt($leak->resolved_at))->toBeTrue()
        ->and($leak->closed_at->lt(now()->subDays(10)))->toBeTrue();

    $duplicate = Occurrence::where('condominium_id', $condo->id)->where('status', 'closed')
        ->whereHas('events', fn ($q) => $q->where('type', OccurrenceEventType::STATUS_CHANGED->value)->where('payload->reason', 'duplicate'))
        ->exists();
    expect($duplicate)->toBeTrue();

    $reservationStatuses = Reservation::where('condominium_id', $condo->id)->pluck('status')->unique()->sort()->values()->all();
    expect($reservationStatuses)->toBe(['canceled', 'completed', 'confirmed', 'denied', 'expired', 'pending']);
    expect(Reservation::where('condominium_id', $condo->id)->where('status', 'pending')->where('start_time', '>', now())->count())->toBe(2);

    // The telemetry of the evaluation (#48) only holds what participants did.
    expect(BotConversation::count())->toBe(0)
        ->and(MessageLog::count())->toBe(0);
});

/** The seeded reservations still ahead and holding their period, by status. */
function demoLiveReservations(): array
{
    return Reservation::where('condominium_id', Condominium::where('name', DemoSeeder::CONDOMINIUM)->value('id'))
        ->where('start_time', '>', now())
        ->whereIn('status', ['pending', 'confirmed'])
        ->pluck('status')->countBy()->sortKeys()->all();
}

it('runs twice without duplicating anything', function () {
    $this->seed(DemoSeeder::class);
    $first = demoCounts();

    $this->seed(DemoSeeder::class);

    expect(demoCounts())->toBe($first);
});

it('keeps the history on another day and brings back the reservations ahead', function (string $time) {
    // At any hour of the day: it used to fail from 21:00 to midnight (#106).
    Carbon::setTestNow(CarbonImmutable::now(DemoSeeder::TIMEZONE)->setTimeFromTimeString($time)->utc());
    Queue::fake();
    $this->seed(DemoSeeder::class);
    $first = demoCounts();

    // Days later the scheduler has expired the queue and completed the past ones.
    Carbon::setTestNow(CarbonImmutable::now()->addDays(3));
    $this->artisan('reservations:expire-pending')->assertSuccessful();
    $this->artisan('reservations:complete')->assertSuccessful();
    expect(demoLiveReservations())->not->toHaveKey('pending');

    $this->seed(DemoSeeder::class);

    expect(collect(demoCounts())->except('reservations')->all())->toBe(collect($first)->except('reservations')->all())
        ->and(demoLiveReservations())->toBe(['confirmed' => 2, 'pending' => 2]);

    // A pending one is made "now": it lasts the full 48h.
    Reservation::where('status', 'pending')->where('start_time', '>', now())->get()
        ->each(fn (Reservation $r) => expect($r->created_at->gt(now()->subHour()))->toBeTrue());
})->with(['00:02', '10:00', '20:30', '21:30', '23:30']);

it('moves a refreshed reservation off a period someone already holds', function () {
    Queue::fake();
    $this->seed(DemoSeeder::class);
    Carbon::setTestNow(CarbonImmutable::now()->addDays(3));
    $this->artisan('reservations:expire-pending')->assertSuccessful();

    // A participant asked for the evening of the Salão the seed wants.
    $salao = CommonArea::where('name', 'Salão de Festas')->firstOrFail();
    $date = now('America/Sao_Paulo')->startOfDay()->addDays(6)->format('Y-m-d');
    $participant = Membership::whereHas('user', fn ($q) => $q->where('phone_number', '+5511900000103'))->firstOrFail();
    Reservation::create([
        'condominium_id' => $salao->condominium_id,
        'user_id' => $participant->user_id,
        'unit_id' => $participant->unit_id,
        'common_area_id' => $salao->id,
        'start_time' => CarbonImmutable::parse("{$date} 18:00", 'America/Sao_Paulo')->utc(),
        'end_time' => CarbonImmutable::parse("{$date} 23:00", 'America/Sao_Paulo')->utc(),
        'status' => 'pending',
        'notes' => 'Reserva do participante.',
    ]);

    $this->seed(DemoSeeder::class);

    $party = Reservation::where('notes', 'like', 'Festa de 15 anos%')->where('status', 'pending')->sole();
    expect($party->start_time->setTimezone('America/Sao_Paulo')->format('Y-m-d H:i'))
        ->toBe(CarbonImmutable::parse($date)->addDay()->format('Y-m-d').' 18:00');
});

it('keeps the changes made in the panel', function () {
    $this->seed(DemoSeeder::class);

    $area = CommonArea::where('name', 'Churrasqueira')->firstOrFail();
    $area->update(['booking_rules' => [...$area->booking_rules, 'fee' => 95.0]]);
    $ana = Membership::whereHas('user', fn ($q) => $q->where('phone_number', '+5511900000101'))->firstOrFail();
    $ana->update(['display_name' => 'Ana R.']);

    $this->seed(DemoSeeder::class);

    expect((float) $area->fresh()->booking_rules['fee'])->toBe(95.0)
        ->and($ana->fresh()->display_name)->toBe('Ana R.');
});

it('does not bring back people removed in the panel', function () {
    $this->seed(DemoSeeder::class);

    $ana = Membership::whereHas('user', fn ($q) => $q->where('phone_number', '+5511900000101'))->firstOrFail();
    $ana->delete();
    $bruno = User::where('phone_number', '+5511900000102')->firstOrFail();
    Membership::where('user_id', $bruno->id)->delete();
    $bruno->delete();
    $daniel = Membership::whereHas('user', fn ($q) => $q->where('phone_number', '+5511900000104'))->firstOrFail();
    $daniel->update(['unit_id' => Unit::where('number', '402')->whereHas('block', fn ($q) => $q->where('name', 'Bloco A'))->value('id')]);
    $counts = demoCounts();

    $this->seed(DemoSeeder::class);

    expect(demoCounts())->toBe($counts)
        ->and(Membership::where('user_id', $ana->user_id)->count())->toBe(0)
        ->and(Membership::where('user_id', $daniel->user_id)->count())->toBe(1);
});

it('does not notify the fictitious syndic of new occurrences', function () {
    $this->seed(DemoSeeder::class);

    $syndic = User::where('email', DemoSeeder::SYNDIC_EMAIL)->firstOrFail();
    expect(Membership::where('user_id', $syndic->id)->value('notify_new_occurrences'))->toBeFalse();
});

it('keeps the default seeder apart', function () {
    // DatabaseSeeder hashes with PHP's default bcrypt cost, not the tests' one.
    config(['hashing.bcrypt.rounds' => password_get_info(password_hash('x', PASSWORD_DEFAULT))['options']['cost']]);
    app('hash')->forgetDrivers();
    $this->seed();

    expect(Condominium::where('name', DemoSeeder::CONDOMINIUM)->exists())->toBeFalse();
});

it('restores the clock after seeding', function () {
    $frozen = CarbonImmutable::parse('2027-01-10 12:00:00');
    Carbon::setTestNow($frozen);

    $this->seed(DemoSeeder::class);

    expect(now()->equalTo($frozen))->toBeTrue();
});
