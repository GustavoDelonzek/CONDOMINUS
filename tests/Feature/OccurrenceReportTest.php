<?php

use App\Http\Enums\EnumRoleUser;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;

/*
| #32: GET /v1/reports/occurrences?from&to. Occurrences opened in the period
| per category and status, median and mean time to the first reply and to
| the resolution, rating (#29). Management only, scoped to the X-Condo-Id
| condominium, days in the condominium's time zone, cached for 60 s.
*/

beforeEach(function () {
    // 12:00 of 19/12 in São Paulo.
    $this->now = CarbonImmutable::parse('2026-12-19 15:00:00', 'UTC');
    $this->travelTo($this->now);

    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->other = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->client = actingAsSyndic($this->condo);
});

function reportOccurrences(Condominium $condo, int $count, array $attributes = [])
{
    $unit = Unit::factory()->create(['condominium_id' => $condo->id]);
    $user = User::factory()->create();

    return Occurrence::factory()->count($count)->create(array_merge([
        'condominium_id' => $condo->id,
        'unit_id' => $unit->id,
        'user_id' => $user->id,
    ], $attributes));
}

function reportSwitchUser(): void
{
    app()->forgetInstance('tymon.jwt');
    app('auth')->forgetGuards();
}

test('residents get 403 and management gets the report', function () {
    $resident = User::factory()->create();
    Membership::factory()->resident()->create(['user_id' => $resident->id, 'condominium_id' => $this->condo->id]);

    actingAsJwt($resident, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/reports/occurrences')
        ->assertForbidden();

    reportSwitchUser();
    $admin = User::factory()->create();
    Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create(['user_id' => $admin->id, 'condominium_id' => $this->condo->id]);

    actingAsJwt($admin, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/reports/occurrences')
        ->assertOk();
});

test('a syndic of another condominium gets 403', function () {
    actingAsSyndic($this->other)
        ->withHeader('X-Condo-Id', $this->condo->id)
        ->getJson('/api/v1/reports/occurrences')
        ->assertForbidden();
});

test('an empty period has zeros, every category and status, and no times', function () {
    $this->client->getJson('/api/v1/reports/occurrences?from=2026-12-01&to=2026-12-15')
        ->assertOk()
        ->assertExactJson([
            'status_code' => 200,
            'data' => [
                'period' => [
                    'from' => '2026-12-01',
                    'to' => '2026-12-15',
                    'days' => 15,
                    'timezone' => 'America/Sao_Paulo',
                    'starts_at' => '2026-12-01T03:00:00.000000Z',
                    'ends_at' => '2026-12-16T03:00:00.000000Z',
                ],
                'opened' => [
                    'total' => 0,
                    'by_category' => [
                        'maintenance' => 0,
                        'cleaning' => 0,
                        'noise' => 0,
                        'security' => 0,
                        'leak' => 0,
                        'common_areas' => 0,
                        'service' => 0,
                        'other' => 0,
                    ],
                    'by_status' => ['open' => 0, 'in_progress' => 0, 'resolved' => 0, 'closed' => 0],
                ],
                'first_response' => ['count' => 0, 'median_seconds' => null, 'average_seconds' => null],
                'resolution' => ['count' => 0, 'median_seconds' => null, 'average_seconds' => null],
                'rating' => ['requested' => 0, 'count' => 0, 'satisfied' => 0, 'average' => null],
                // No occurrence before the period: nothing to compare.
                'previous' => null,
                'series' => array_map(fn (int $day) => [
                    'date' => sprintf('2026-12-%02d', $day),
                    'opened' => 0,
                    'first_response_count' => 0,
                    'first_response_median_seconds' => null,
                    'resolution_count' => 0,
                    'resolution_median_seconds' => null,
                ], range(1, 15)),
                'generated_at' => '2026-12-19T15:00:00.000000Z',
            ],
        ]);
});

test('without dates the period is the last 30 days, today included', function () {
    $this->client->getJson('/api/v1/reports/occurrences')
        ->assertOk()
        ->assertJsonPath('data.period.from', '2026-11-20')
        ->assertJsonPath('data.period.to', '2026-12-19')
        ->assertJsonPath('data.period.days', 30)
        ->assertJsonPath('data.period.ends_at', '2026-12-20T03:00:00.000000Z');

    $this->client->getJson('/api/v1/reports/occurrences?to=2026-12-10')
        ->assertOk()
        ->assertJsonPath('data.period.from', '2026-11-11')
        ->assertJsonPath('data.period.to', '2026-12-10');
});

test('opened counts per category and status cover the occurrences created in the period', function () {
    $inPeriod = $this->now->subDays(3);

    reportOccurrences($this->condo, 60, ['created_at' => $inPeriod]);
    reportOccurrences($this->condo, 45, ['created_at' => $inPeriod, 'category' => 'leak', 'status' => 'in_progress']);
    reportOccurrences($this->condo, 4, ['created_at' => $inPeriod, 'category' => 'noise', 'status' => 'resolved', 'resolved_at' => $inPeriod]);
    reportOccurrences($this->condo, 2, ['created_at' => $inPeriod, 'category' => 'service', 'status' => 'closed', 'closed_at' => $inPeriod]);
    // Out: created before the period, deleted, another condominium.
    reportOccurrences($this->condo, 5, ['created_at' => $this->now->subDays(40)]);
    reportOccurrences($this->condo, 3, ['created_at' => $inPeriod])->each->delete();
    reportOccurrences($this->other, 20, ['created_at' => $inPeriod, 'category' => 'cleaning']);

    $this->client->getJson('/api/v1/reports/occurrences')
        ->assertOk()
        ->assertJsonPath('data.opened.total', 111)
        ->assertJsonPath('data.opened.by_category', [
            'maintenance' => 60,
            'cleaning' => 0,
            'noise' => 4,
            'security' => 0,
            'leak' => 45,
            'common_areas' => 0,
            'service' => 2,
            'other' => 0,
        ])
        ->assertJsonPath('data.opened.by_status', ['open' => 60, 'in_progress' => 45, 'resolved' => 4, 'closed' => 2]);
});

test('median and mean time to the first reply cover the replies of the period', function () {
    // Replied in the period after 1 h, 2 h, 10 h and 100 h: median 6 h, mean 28.25 h.
    foreach ([1, 2, 10, 100] as $hours) {
        $created = $this->now->subDays(10);
        reportOccurrences($this->condo, 1, [
            'status' => 'in_progress',
            'created_at' => $created,
            'first_response_at' => $created->addHours($hours),
        ]);
    }
    // Created before the period, replied in it after 20 days: counts.
    reportOccurrences($this->condo, 1, [
        'status' => 'in_progress',
        'created_at' => $this->now->subDays(40),
        'first_response_at' => $this->now->subDays(20),
    ]);
    // Replied before the period, not replied, another condominium.
    reportOccurrences($this->condo, 1, ['created_at' => $this->now->subDays(80), 'first_response_at' => $this->now->subDays(40)]);
    reportOccurrences($this->condo, 1);
    reportOccurrences($this->other, 1, ['created_at' => $this->now->subHours(1001), 'first_response_at' => $this->now->subHour()]);

    $this->client->getJson('/api/v1/reports/occurrences')
        ->assertOk()
        ->assertJsonPath('data.first_response', [
            'count' => 5,
            'median_seconds' => 10 * 3600,
            'average_seconds' => (int) round((1 + 2 + 10 + 100 + 480) * 3600 / 5),
        ]);
});

test('resolution time covers the occurrences resolved in the period', function () {
    $created = $this->now->subDays(10);
    // Resolved after 1, 3 and 8 days (one of them closed afterwards).
    reportOccurrences($this->condo, 1, ['status' => 'resolved', 'created_at' => $created, 'resolved_at' => $created->addDay()]);
    reportOccurrences($this->condo, 1, ['status' => 'resolved', 'created_at' => $created, 'resolved_at' => $created->addDays(3)]);
    reportOccurrences($this->condo, 1, ['status' => 'closed', 'created_at' => $created, 'resolved_at' => $created->addDays(8), 'closed_at' => $this->now]);
    // Out: closed without being resolved, resolved before the period,
    // reopened (in progress with a stale stamp), another condominium.
    reportOccurrences($this->condo, 1, ['status' => 'closed', 'created_at' => $created, 'closed_at' => $created->addDay()]);
    reportOccurrences($this->condo, 1, ['status' => 'resolved', 'created_at' => $this->now->subDays(80), 'resolved_at' => $this->now->subDays(40)]);
    reportOccurrences($this->condo, 1, ['status' => 'in_progress', 'created_at' => $created, 'resolved_at' => $created->addHour()]);
    reportOccurrences($this->other, 1, ['status' => 'resolved', 'created_at' => $created, 'resolved_at' => $created->addHour()]);

    $this->client->getJson('/api/v1/reports/occurrences')
        ->assertOk()
        ->assertJsonPath('data.resolution', [
            'count' => 3,
            'median_seconds' => 3 * 86400,
            'average_seconds' => 4 * 86400,
        ]);
});

test('rating counts the questions and scores of the period', function () {
    $inPeriod = $this->now->subDays(2);
    $rated = fn (int $score, CarbonImmutable $at, Condominium $condo) => reportOccurrences($condo, 1, [
        'status' => 'resolved',
        'resolved_at' => $at,
        'rating_requested_at' => $at,
        'rating' => $score,
        'rated_at' => $at,
    ]);

    $rated(5, $inPeriod, $this->condo);
    $rated(4, $inPeriod, $this->condo);
    $rated(2, $inPeriod, $this->condo);
    // Asked, not answered yet.
    reportOccurrences($this->condo, 1, ['status' => 'resolved', 'resolved_at' => $inPeriod, 'rating_requested_at' => $inPeriod]);
    // Before the period, another condominium.
    $rated(1, $this->now->subDays(40), $this->condo);
    $rated(1, $inPeriod, $this->other);

    $this->client->getJson('/api/v1/reports/occurrences')
        ->assertOk()
        ->assertJsonPath('data.rating', ['requested' => 4, 'count' => 3, 'satisfied' => 2, 'average' => 3.67]);
});

test('replies, resolutions and ratings after the end of a past period are left out', function () {
    // Period 01/12 to 10/12; everything below was created in it but
    // answered, resolved and rated on 11/12 at 00:00 (the exclusive end).
    $created = CarbonImmutable::parse('2026-12-05 15:00:00', 'UTC');
    $after = CarbonImmutable::parse('2026-12-11 03:00:00', 'UTC');
    reportOccurrences($this->condo, 1, [
        'status' => 'resolved',
        'created_at' => $created,
        'first_response_at' => $after,
        'resolved_at' => $after,
        'rating_requested_at' => $after,
        'rating' => 5,
        'rated_at' => $after,
    ]);

    $this->client->getJson('/api/v1/reports/occurrences?from=2026-12-01&to=2026-12-10')
        ->assertOk()
        ->assertJsonPath('data.opened.total', 1)
        ->assertJsonPath('data.first_response.count', 0)
        ->assertJsonPath('data.resolution.count', 0)
        ->assertJsonPath('data.rating', ['requested' => 0, 'count' => 0, 'satisfied' => 0, 'average' => null]);
});

test('previous has the same numbers for the period of the same length right before (FRONTEND#51)', function () {
    $utc = fn (string $at) => CarbonImmutable::parse($at, 'UTC');

    // Before the previous period (16/11 to 30/11): only history.
    reportOccurrences($this->condo, 1, ['created_at' => $utc('2026-11-10 12:00')]);
    // Previous period.
    reportOccurrences($this->condo, 1, [
        'created_at' => $utc('2026-11-20 12:00'),
        'first_response_at' => $utc('2026-11-20 13:00'),
        'status' => 'resolved',
        'resolved_at' => $utc('2026-11-21 12:00'),
        'rating_requested_at' => $utc('2026-11-21 12:00'),
        'rating' => 5,
        'rated_at' => $utc('2026-11-22 12:00'),
    ]);
    // 30/11 at 23:30 in São Paulo: still the previous period.
    reportOccurrences($this->condo, 2, [
        'created_at' => $utc('2026-12-01 02:30'),
        'first_response_at' => $utc('2026-12-01 02:40'),
    ]);
    // The period itself.
    reportOccurrences($this->condo, 3, ['created_at' => $utc('2026-12-03 12:00')]);
    // Another condominium.
    reportOccurrences($this->other, 7, ['created_at' => $utc('2026-11-20 12:00'), 'first_response_at' => $utc('2026-11-20 12:05')]);

    $this->client->getJson('/api/v1/reports/occurrences?from=2026-12-01&to=2026-12-15')
        ->assertOk()
        ->assertJsonPath('data.opened.total', 3)
        ->assertJsonPath('data.previous', [
            'period' => [
                'from' => '2026-11-16',
                'to' => '2026-11-30',
                'days' => 15,
                'starts_at' => '2026-11-16T03:00:00.000000Z',
                'ends_at' => '2026-12-01T03:00:00.000000Z',
            ],
            'opened' => ['total' => 3],
            // 10 min, 10 min and 1 h.
            'first_response' => ['count' => 3, 'median_seconds' => 600, 'average_seconds' => 1600],
            'resolution' => ['count' => 1, 'median_seconds' => 86400, 'average_seconds' => 86400],
            'rating' => ['requested' => 1, 'count' => 1, 'satisfied' => 1, 'average' => 5],
        ]);
});

test('series has every day of the period, in the condominium time zone (FRONTEND#51)', function () {
    $utc = fn (string $at) => CarbonImmutable::parse($at, 'UTC');

    // 01/12 at 23:00 in São Paulo.
    reportOccurrences($this->condo, 1, ['created_at' => $utc('2026-12-02 02:00')]);
    reportOccurrences($this->condo, 1, ['created_at' => $utc('2026-12-03 11:00'), 'first_response_at' => $utc('2026-12-03 12:00')]);
    reportOccurrences($this->condo, 1, ['created_at' => $utc('2026-12-03 11:00'), 'first_response_at' => $utc('2026-12-03 11:20')]);
    reportOccurrences($this->condo, 1, [
        'created_at' => $utc('2026-12-03 12:00'),
        'status' => 'closed',
        'resolved_at' => $utc('2026-12-05 12:00'),
        'closed_at' => $utc('2026-12-06 12:00'),
    ]);
    // Closed without being resolved: not a resolution.
    reportOccurrences($this->condo, 1, ['created_at' => $utc('2026-12-03 12:00'), 'status' => 'closed', 'closed_at' => $utc('2026-12-05 12:00')]);
    reportOccurrences($this->other, 4, ['created_at' => $utc('2026-12-03 12:00')]);

    $series = $this->client->getJson('/api/v1/reports/occurrences?from=2026-12-01&to=2026-12-07')
        ->assertOk()
        ->json('data.series');

    expect($series)->toHaveCount(7)
        ->and(array_column($series, 'date'))->toBe([
            '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07',
        ])
        ->and(array_column($series, 'opened'))->toBe([1, 0, 4, 0, 0, 0, 0])
        ->and($series[2])->toMatchArray([
            'first_response_count' => 2,
            // 20 min and 1 h.
            'first_response_median_seconds' => 2400,
        ])
        ->and($series[4])->toMatchArray([
            'resolution_count' => 1,
            'resolution_median_seconds' => 2 * 86400,
        ])
        ->and($series[5]['resolution_count'])->toBe(0)
        ->and($series[5]['resolution_median_seconds'])->toBeNull();
});

test('the period is whole days in the condominium time zone', function () {
    // 18/12 at 23:59 and 19/12 at 00:00 in São Paulo.
    reportOccurrences($this->condo, 1, ['created_at' => CarbonImmutable::parse('2026-12-19 02:59:00', 'UTC')]);
    reportOccurrences($this->condo, 1, ['created_at' => CarbonImmutable::parse('2026-12-19 03:00:00', 'UTC')]);

    $this->client->getJson('/api/v1/reports/occurrences?from=2026-12-19&to=2026-12-19')
        ->assertOk()
        ->assertJsonPath('data.period.starts_at', '2026-12-19T03:00:00.000000Z')
        ->assertJsonPath('data.opened.total', 1);

    $this->client->getJson('/api/v1/reports/occurrences?from=2026-12-18&to=2026-12-18')
        ->assertOk()
        ->assertJsonPath('data.opened.total', 1);

    // East of UTC: 15:00 UTC of 19/12 is already 20/12 in Tokyo.
    $this->condo->update(['timezone' => 'Asia/Tokyo']);

    $this->client->getJson('/api/v1/reports/occurrences')
        ->assertOk()
        ->assertJsonPath('data.period.to', '2026-12-20')
        ->assertJsonPath('data.period.timezone', 'Asia/Tokyo')
        ->assertJsonPath('data.period.ends_at', '2026-12-20T15:00:00.000000Z');
});

test('the same 30 days give the same median as the dashboard summary', function () {
    foreach ([1, 3, 50] as $hours) {
        $created = $this->now->subDays(5);
        reportOccurrences($this->condo, 1, ['status' => 'in_progress', 'created_at' => $created, 'first_response_at' => $created->addHours($hours)]);
    }

    $summary = $this->client->getJson('/api/v1/dashboard/summary')->json('data.kpis.occurrences');
    $report = $this->client->getJson('/api/v1/reports/occurrences')->json('data');

    expect($report['first_response']['median_seconds'])->toBe($summary['median_first_response_seconds'])
        ->and($report['first_response']['count'])->toBe($summary['responded_in_period'])
        ->and($report['rating'])->toBe($summary['rating']);
});

test('the report is cached for 60 seconds per condominium and period', function () {
    reportOccurrences($this->condo, 2);
    reportOccurrences($this->other, 7);

    $this->client->getJson('/api/v1/reports/occurrences')->assertJsonPath('data.opened.total', 2);

    reportSwitchUser();
    actingAsSyndic($this->other)->getJson('/api/v1/reports/occurrences')
        ->assertJsonPath('data.opened.total', 7);
    reportSwitchUser();
    $this->client = actingAsSyndic($this->condo);

    reportOccurrences($this->condo, 1);

    $this->travel(59)->seconds();
    $this->client->getJson('/api/v1/reports/occurrences')->assertJsonPath('data.opened.total', 2);
    $this->client->getJson('/api/v1/reports/occurrences?from=2026-12-19')->assertJsonPath('data.opened.total', 3);

    $this->travel(2)->seconds();
    $this->client->getJson('/api/v1/reports/occurrences')->assertJsonPath('data.opened.total', 3);
});

test('dates are validated', function (string $query, string $field) {
    $this->client->getJson('/api/v1/reports/occurrences?'.$query)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'bad format' => ['from=19/12/2026', 'from'],
    'not a date' => ['to=2026-13-01', 'to'],
    'to before from' => ['from=2026-12-10&to=2026-12-09', 'to'],
    'longer than 366 days' => ['from=2025-01-01&to=2026-01-02', 'from'],
    'from too far back without to' => ['from=2025-01-01', 'from'],
    'future from without to' => ['from=2027-01-10', 'from'],
]);

test('a period of exactly 366 days is accepted', function () {
    $this->client->getJson('/api/v1/reports/occurrences?from=2025-01-01&to=2026-01-01')
        ->assertOk()
        ->assertJsonPath('data.period.days', 366);
});
