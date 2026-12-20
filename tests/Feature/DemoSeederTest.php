<?php

use App\Enums\OccurrenceEventType;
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

/** Rows per table touched by the demo seed, to compare two runs. */
function demoCounts(): array
{
    return [
        'condominiums' => Condominium::count(),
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

it('runs twice without duplicating anything, on another day too', function () {
    $this->seed(DemoSeeder::class);
    $first = demoCounts();

    Carbon::setTestNow(CarbonImmutable::now()->addDays(3));
    $this->seed(DemoSeeder::class);

    expect(demoCounts())->toBe($first);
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
