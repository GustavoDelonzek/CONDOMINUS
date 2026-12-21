<?php

use App\Bot\BotFlow;
use App\Bot\ConversationOutcome;
use App\Http\Enums\EnumRoleUser;
use App\Models\Block;
use App\Models\BotConversation;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use Carbon\CarbonImmutable;

/*
| #32: GET /v1/dashboard/summary, the home of the panel. Pending block
| (unanswered occurrences, pending reservations), KPIs of the period with
| the median time to the first reply, WhatsApp state. Management only,
| scoped to the X-Condo-Id condominium, cached for 60 s.
*/

beforeEach(function () {
    // 12:00 in São Paulo. The default period (30 days) starts on 20/11 at
    // 00:00 there, 03:00 UTC.
    $this->now = CarbonImmutable::parse('2026-12-19 15:00:00', 'UTC');
    $this->travelTo($this->now);

    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->other = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->client = actingAsSyndic($this->condo);
});

/**
 * Occurrences of $condo sharing one unit and one resident, so a hundred of
 * them do not create a hundred units.
 */
function dashboardOccurrences(Condominium $condo, int $count, array $attributes = [])
{
    $unit = Unit::factory()->create(['condominium_id' => $condo->id]);
    $user = User::factory()->create();

    return Occurrence::factory()->count($count)->create(array_merge([
        'condominium_id' => $condo->id,
        'unit_id' => $unit->id,
        'user_id' => $user->id,
    ], $attributes));
}

/**
 * The test app reuses the JWT parser and guard across requests; reset them
 * as a fresh request would (see RateLimitTest).
 */
function dashboardSwitchUser(): void
{
    app()->forgetInstance('tymon.jwt');
    app('auth')->forgetGuards();
}

function dashboardReservations(Condominium $condo, int $count, string $status = 'pending')
{
    $area = CommonArea::factory()->create(['condominium_id' => $condo->id]);
    $unit = Unit::factory()->create(['condominium_id' => $condo->id]);
    $user = User::factory()->create();

    return Reservation::factory()->count($count)->status($status)->create([
        'condominium_id' => $condo->id,
        'common_area_id' => $area->id,
        'unit_id' => $unit->id,
        'user_id' => $user->id,
    ]);
}

test('residents get 403 and management gets the summary', function () {
    $resident = User::factory()->create();
    Membership::factory()->resident()->create(['user_id' => $resident->id, 'condominium_id' => $this->condo->id]);

    actingAsJwt($resident, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/dashboard/summary')
        ->assertForbidden();

    dashboardSwitchUser();
    $admin = User::factory()->create();
    Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create(['user_id' => $admin->id, 'condominium_id' => $this->condo->id]);

    actingAsJwt($admin, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/dashboard/summary')
        ->assertOk();
});

test('a syndic of another condominium gets 403', function () {
    actingAsSyndic($this->other)
        ->withHeader('X-Condo-Id', $this->condo->id)
        ->getJson('/api/v1/dashboard/summary')
        ->assertForbidden();
});

test('an empty condominium has zeros, no median and empty lists', function () {
    $this->client->getJson('/api/v1/dashboard/summary')
        ->assertOk()
        ->assertExactJson([
            'status_code' => 200,
            'data' => [
                'period' => [
                    'days' => 30,
                    'from' => '2026-11-20T03:00:00.000000Z',
                    'to' => '2026-12-19T15:00:00.000000Z',
                    'date_from' => '2026-11-20',
                    'date_to' => '2026-12-19',
                    'timezone' => 'America/Sao_Paulo',
                ],
                'kpis' => [
                    'occurrences' => [
                        'open' => 0,
                        'in_progress' => 0,
                        'resolved_in_period' => 0,
                        'median_first_response_seconds' => null,
                        'responded_in_period' => 0,
                        'rating' => ['requested' => 0, 'count' => 0, 'satisfied' => 0, 'average' => null],
                    ],
                    'reservations' => ['pending' => 0, 'oldest_pending_at' => null],
                    'bot' => ['conversations' => 0, 'completed' => 0, 'messages_received' => 0],
                    // No occurrence nor conversation before the period: nothing to compare.
                    'previous' => null,
                    'series' => array_map(fn (string $date) => [
                        'date' => $date,
                        'responded' => 0,
                        'median_first_response_seconds' => null,
                        'resolved' => 0,
                        'bot_conversations' => 0,
                    ], [
                        ...array_map(fn (int $day) => sprintf('2026-11-%02d', $day), range(20, 30)),
                        ...array_map(fn (int $day) => sprintf('2026-12-%02d', $day), range(1, 19)),
                    ]),
                ],
                'pending' => [
                    'occurrences' => ['total' => 0, 'items' => []],
                    'reservations' => ['total' => 0, 'items' => []],
                ],
                'whatsapp' => ['status' => 'not_configured', 'connected' => false, 'disconnected_since' => null, 'checked_at' => null],
                'condominium' => ['units' => 0, 'blocks' => 0],
                'generated_at' => '2026-12-19T15:00:00.000000Z',
                'notifications' => ['unread' => 0],
            ],
        ]);
});

test('counts are right with more than 100 records and ignore other condominiums', function () {
    $inPeriod = $this->now->subDays(3);
    $beforePeriod = $this->now->subDays(40);

    // 60 open: 50 without a reply, 10 already answered.
    dashboardOccurrences($this->condo, 50);
    dashboardOccurrences($this->condo, 10, ['first_response_at' => $inPeriod, 'created_at' => $inPeriod->subHour()]);
    dashboardOccurrences($this->condo, 45, ['status' => 'in_progress']);
    // Resolved in the period, also when closed afterwards.
    dashboardOccurrences($this->condo, 30, ['status' => 'resolved', 'resolved_at' => $inPeriod]);
    dashboardOccurrences($this->condo, 2, ['status' => 'closed', 'resolved_at' => $inPeriod, 'closed_at' => $inPeriod]);
    // Out: resolved before the period, closed without being resolved, deleted.
    dashboardOccurrences($this->condo, 5, ['status' => 'resolved', 'resolved_at' => $beforePeriod]);
    dashboardOccurrences($this->condo, 2, ['status' => 'closed', 'closed_at' => $inPeriod]);
    dashboardOccurrences($this->condo, 3)->each->delete();

    dashboardReservations($this->condo, 105);
    dashboardReservations($this->condo, 5, 'confirmed');

    // Another condominium: nothing of it may show up.
    dashboardOccurrences($this->other, 20);
    dashboardOccurrences($this->other, 4, ['status' => 'resolved', 'resolved_at' => $inPeriod]);
    dashboardReservations($this->other, 3);

    $response = $this->client->getJson('/api/v1/dashboard/summary')->assertOk();

    expect($response->json('data.kpis.occurrences'))->toMatchArray([
        'open' => 60,
        'in_progress' => 45,
        'resolved_in_period' => 32,
        'responded_in_period' => 10,
    ])
        ->and($response->json('data.kpis.reservations.pending'))->toBe(105)
        ->and($response->json('data.pending.occurrences.total'))->toBe(50)
        ->and($response->json('data.pending.occurrences.items'))->toHaveCount(5)
        ->and($response->json('data.pending.reservations.total'))->toBe(105)
        ->and($response->json('data.pending.reservations.items'))->toHaveCount(5);

    $ownIds = Occurrence::where('condominium_id', $this->condo->id)->pluck('id')->all();
    expect(collect($response->json('data.pending.occurrences.items'))->pluck('id')->diff($ownIds))->toBeEmpty();
});

test('median time to the first reply covers the replies of the period', function () {
    // Replied in the period after 1 h, 2 h, 10 h and 100 h: median 6 h.
    foreach ([1, 2, 10, 100] as $hours) {
        $created = $this->now->subDays(10);
        dashboardOccurrences($this->condo, 1, [
            'status' => 'in_progress',
            'created_at' => $created,
            'first_response_at' => $created->addHours($hours),
        ]);
    }

    // Replied before the period: left out however slow it was.
    dashboardOccurrences($this->condo, 1, [
        'created_at' => $this->now->subDays(80),
        'first_response_at' => $this->now->subDays(40),
    ]);
    // Not replied yet.
    dashboardOccurrences($this->condo, 1);
    // Another condominium, replied after 1000 h inside the period.
    dashboardOccurrences($this->other, 1, [
        'created_at' => $this->now->subHours(1001),
        'first_response_at' => $this->now->subHour(),
    ]);

    $this->client->getJson('/api/v1/dashboard/summary')
        ->assertOk()
        ->assertJsonPath('data.kpis.occurrences.median_first_response_seconds', 6 * 3600)
        ->assertJsonPath('data.kpis.occurrences.responded_in_period', 4);
});

test('the period is whole days in the condominium time zone', function () {
    // Resolved yesterday at 23:59 in São Paulo and today at 00:00.
    dashboardOccurrences($this->condo, 1, ['status' => 'resolved', 'resolved_at' => CarbonImmutable::parse('2026-12-19 02:59:00', 'UTC')]);
    dashboardOccurrences($this->condo, 1, ['status' => 'resolved', 'resolved_at' => CarbonImmutable::parse('2026-12-19 03:00:00', 'UTC')]);

    $this->client->getJson('/api/v1/dashboard/summary?days=1')
        ->assertOk()
        ->assertJsonPath('data.period.days', 1)
        ->assertJsonPath('data.period.from', '2026-12-19T03:00:00.000000Z')
        ->assertJsonPath('data.kpis.occurrences.resolved_in_period', 1);

    $this->client->getJson('/api/v1/dashboard/summary?days=2')
        ->assertOk()
        ->assertJsonPath('data.kpis.occurrences.resolved_in_period', 2);
});

test('the period follows a condominium east of UTC', function () {
    // 15:00 UTC is already 00:00 of 20/12 in Tokyo: the period of one day
    // starts there, and date_from is 20/12, not the UTC date.
    $this->condo->update(['timezone' => 'Asia/Tokyo']);
    dashboardOccurrences($this->condo, 1, ['status' => 'resolved', 'resolved_at' => CarbonImmutable::parse('2026-12-19 14:59:00', 'UTC')]);
    dashboardOccurrences($this->condo, 1, ['status' => 'resolved', 'resolved_at' => CarbonImmutable::parse('2026-12-19 15:00:00', 'UTC')]);

    $this->client->getJson('/api/v1/dashboard/summary?days=1')
        ->assertOk()
        ->assertJsonPath('data.period.from', '2026-12-19T15:00:00.000000Z')
        ->assertJsonPath('data.period.date_from', '2026-12-20')
        ->assertJsonPath('data.period.timezone', 'Asia/Tokyo')
        ->assertJsonPath('data.kpis.occurrences.resolved_in_period', 1);
});

test('pending occurrences are the unanswered open ones, the oldest first', function () {
    dashboardOccurrences($this->condo, 1, ['created_at' => $this->now->subHour()]);
    $oldest = dashboardOccurrences($this->condo, 1, [
        'created_at' => $this->now->subDays(3),
        'title' => 'Vazamento na garagem',
        'priority' => 'high',
    ])->first();
    $middle = dashboardOccurrences($this->condo, 1, ['created_at' => $this->now->subDay()])->first();
    // Answered, or already in progress: not pending.
    dashboardOccurrences($this->condo, 1, ['created_at' => $this->now->subDays(5), 'first_response_at' => $this->now->subDays(4)]);
    dashboardOccurrences($this->condo, 1, ['created_at' => $this->now->subDays(6), 'status' => 'in_progress']);

    $response = $this->client->getJson('/api/v1/dashboard/summary?limit=2')
        ->assertOk()
        ->assertJsonPath('data.pending.occurrences.total', 3);

    expect(collect($response->json('data.pending.occurrences.items'))->pluck('id')->all())->toBe([$oldest->id, $middle->id])
        ->and($response->json('data.pending.occurrences.items.0'))->toBe([
            'id' => $oldest->id,
            'protocol' => $oldest->protocol,
            'title' => 'Vazamento na garagem',
            'category' => 'maintenance',
            'priority' => 'high',
            'created_at' => '2026-12-16T15:00:00.000000Z',
            'age_seconds' => 3 * 86400,
            'resident' => ['id' => $oldest->user_id, 'name' => $oldest->user->full_name],
            'location' => "{$oldest->unit->block->name} - {$oldest->unit->number}",
        ]);
});

test('pending reservations come soonest event first', function () {
    $area = CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Salão de festas']);
    $make = fn (CarbonImmutable $start, string $status = 'pending') => Reservation::factory()->status($status)->create([
        'condominium_id' => $this->condo->id,
        'common_area_id' => $area->id,
        'start_time' => $start,
    ]);

    $later = $make($this->now->addDays(10));
    $sooner = $make($this->now->addDays(2));
    $make($this->now->addDays(1), 'confirmed');

    $response = $this->client->getJson('/api/v1/dashboard/summary')
        ->assertOk()
        ->assertJsonPath('data.pending.reservations.total', 2);

    expect(collect($response->json('data.pending.reservations.items'))->pluck('id')->all())->toBe([$sooner->id, $later->id])
        ->and($response->json('data.pending.reservations.items.0'))->toMatchArray([
            'protocol' => $sooner->protocol,
            'title' => 'Salão de festas',
            'common_area' => ['id' => $area->id, 'name' => 'Salão de festas'],
            'start_time' => '2026-12-21T15:00:00.000000Z',
            'end_time' => '2026-12-21T17:00:00.000000Z',
            'created_at' => '2026-12-19T15:00:00.000000Z',
            'age_seconds' => 0,
        ]);
});

test('bot numbers count conversations with a task and messages received in the period', function () {
    $user = User::factory()->create();
    $conversation = fn (Condominium $condo, ?BotFlow $flow) => BotConversation::factory()->create([
        'condominium_id' => $condo->id,
        'user_id' => $user->id,
        'flow' => $flow,
    ]);
    $message = fn (Condominium $condo, string $direction) => MessageLog::create([
        'condominium_id' => $condo->id,
        'user_id' => $user->id,
        'phone_number' => '+5541999990000',
        'direction' => $direction,
        'status' => $direction === 'inbound' ? 'received' : 'sent',
        'content' => 'oi',
    ]);

    // Before the period.
    $this->travelTo($this->now->subDays(40));
    $conversation($this->condo, BotFlow::OCCURRENCE)->close(ConversationOutcome::COMPLETED);
    $message($this->condo, 'inbound');

    $this->travelTo($this->now->subDays(2));
    $conversation($this->condo, BotFlow::OCCURRENCE)->close(ConversationOutcome::COMPLETED);
    $conversation($this->condo, BotFlow::RESERVATION)->close(ConversationOutcome::CANCELLED);
    // Only the menu: not a task.
    $conversation($this->condo, null)->close(ConversationOutcome::CANCELLED);
    $message($this->condo, 'inbound');
    $message($this->condo, 'inbound');
    $message($this->condo, 'outbound');
    $conversation($this->other, BotFlow::OCCURRENCE)->close(ConversationOutcome::COMPLETED);
    $message($this->other, 'inbound');

    $this->travelTo($this->now);
    // Still open.
    $conversation($this->condo, BotFlow::PROTOCOL);

    $this->client->getJson('/api/v1/dashboard/summary')
        ->assertOk()
        ->assertJsonPath('data.kpis.bot', ['conversations' => 3, 'completed' => 1, 'messages_received' => 2]);
});

test('previous has the numbers of the 30 days right before the period (FRONTEND#51)', function () {
    $utc = fn (string $at) => CarbonImmutable::parse($at, 'UTC');
    $user = User::factory()->create();

    // The previous period runs from 21/10 to 19/11 in São Paulo (03:00 UTC).
    dashboardOccurrences($this->condo, 3, ['created_at' => $utc('2026-11-01 12:00'), 'first_response_at' => $utc('2026-11-01 13:00')]);
    dashboardOccurrences($this->condo, 1, ['created_at' => $utc('2026-11-02 10:00'), 'first_response_at' => $utc('2026-11-02 12:00')]);
    dashboardOccurrences($this->condo, 1, ['status' => 'resolved', 'created_at' => $utc('2026-11-04 12:00'), 'resolved_at' => $utc('2026-11-05 12:00')]);
    // 19/11 at 23:59 in São Paulo: previous; 20/11 at 00:00: the period.
    dashboardOccurrences($this->condo, 1, ['created_at' => $utc('2026-11-20 02:00'), 'first_response_at' => $utc('2026-11-20 02:59')]);
    dashboardOccurrences($this->condo, 1, ['created_at' => $utc('2026-11-20 02:00'), 'first_response_at' => $utc('2026-11-20 03:00')]);
    // Before the previous period, and another condominium.
    dashboardOccurrences($this->condo, 1, ['created_at' => $utc('2026-10-20 12:00'), 'first_response_at' => $utc('2026-10-21 02:59')]);
    dashboardOccurrences($this->other, 5, ['created_at' => $utc('2026-11-01 12:00'), 'first_response_at' => $utc('2026-11-01 12:01')]);

    $this->travelTo($utc('2026-11-10 12:00'));
    BotConversation::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $user->id, 'flow' => BotFlow::OCCURRENCE])
        ->close(ConversationOutcome::COMPLETED);
    BotConversation::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $user->id, 'flow' => BotFlow::RATING]);
    $this->travelTo($this->now);

    $response = $this->client->getJson('/api/v1/dashboard/summary')->assertOk();

    expect($response->json('data.kpis.occurrences.responded_in_period'))->toBe(1)
        ->and($response->json('data.kpis.previous'))->toBe([
            'period' => [
                'days' => 30,
                'from' => '2026-10-21T03:00:00.000000Z',
                'to' => '2026-11-20T03:00:00.000000Z',
                'date_from' => '2026-10-21',
                'date_to' => '2026-11-19',
            ],
            'occurrences' => [
                'resolved_in_period' => 1,
                // 1 h, 1 h, 1 h, 2 h and 59 min.
                'median_first_response_seconds' => 3600,
                'responded_in_period' => 5,
                'rating' => ['requested' => 0, 'count' => 0, 'satisfied' => 0, 'average' => null],
            ],
            'bot' => ['conversations' => 1, 'completed' => 1, 'messages_received' => 0],
        ]);
});

test('series has every day of the period, today included, in the condominium time zone (FRONTEND#51)', function () {
    $utc = fn (string $at) => CarbonImmutable::parse($at, 'UTC');
    $user = User::factory()->create();

    // 18/12 at 23:30 in São Paulo.
    dashboardOccurrences($this->condo, 1, ['created_at' => $utc('2026-12-19 02:00'), 'first_response_at' => $utc('2026-12-19 02:30')]);
    dashboardOccurrences($this->condo, 1, ['created_at' => $utc('2026-12-18 12:00'), 'first_response_at' => $utc('2026-12-18 13:30')]);
    dashboardOccurrences($this->condo, 2, ['status' => 'resolved', 'resolved_at' => $utc('2026-12-19 14:00')]);
    dashboardOccurrences($this->other, 3, ['created_at' => $utc('2026-12-18 12:00'), 'first_response_at' => $utc('2026-12-18 12:01')]);
    BotConversation::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $user->id, 'flow' => BotFlow::RESERVATION]);
    BotConversation::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $user->id, 'flow' => null]);

    $series = $this->client->getJson('/api/v1/dashboard/summary')->assertOk()->json('data.kpis.series');

    expect($series)->toHaveCount(30)
        ->and($series[0]['date'])->toBe('2026-11-20')
        ->and($series[28])->toBe([
            'date' => '2026-12-18',
            'responded' => 2,
            // 30 min and 1 h 30 min.
            'median_first_response_seconds' => 3600,
            'resolved' => 0,
            'bot_conversations' => 0,
        ])
        ->and($series[29])->toBe([
            'date' => '2026-12-19',
            'responded' => 0,
            'median_first_response_seconds' => null,
            'resolved' => 2,
            'bot_conversations' => 1,
        ]);
});

test('a condominium with bot conversations before the period has a previous', function () {
    // Before the previous period too: there is history, with zeros to compare.
    $this->travelTo($this->now->subDays(75));
    BotConversation::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => User::factory()->create()->id, 'flow' => BotFlow::OCCURRENCE]);
    $this->travelTo($this->now);

    $this->client->getJson('/api/v1/dashboard/summary')
        ->assertOk()
        ->assertJsonPath('data.kpis.previous.bot.conversations', 0)
        ->assertJsonPath('data.kpis.previous.occurrences.median_first_response_seconds', null);
});

test('condominium has the number of units and blocks, without deleted ones nor other condominiums (FRONTEND#60)', function () {
    $blocks = Block::factory()->count(3)->create(['condominium_id' => $this->condo->id]);
    $blocks->first()->delete();
    $units = Unit::factory()->count(5)->create(['condominium_id' => $this->condo->id, 'block_id' => $blocks->last()->id]);
    $units->first()->delete();
    $otherBlock = Block::factory()->create(['condominium_id' => $this->other->id]);
    Unit::factory()->count(2)->create(['condominium_id' => $this->other->id, 'block_id' => $otherBlock->id]);

    $this->client->getJson('/api/v1/dashboard/summary')
        ->assertOk()
        ->assertJsonPath('data.condominium', ['units' => 4, 'blocks' => 2]);
});

test('whatsapp state comes from the stored instance', function (string $status, bool $connected) {
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-'.$this->condo->id,
        'instance_token' => 'token-ficticio',
        'status' => $status,
    ]);

    $this->client->getJson('/api/v1/dashboard/summary')
        ->assertOk()
        ->assertJsonPath('data.whatsapp', ['status' => $status, 'connected' => $connected, 'disconnected_since' => null, 'checked_at' => null]);
})->with([
    'connected' => ['open', true],
    'disconnected' => ['close', false],
    'connecting' => ['connecting', false],
]);

test('the summary is cached for 60 seconds per condominium', function () {
    dashboardOccurrences($this->condo, 2);
    dashboardOccurrences($this->other, 7);

    $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.kpis.occurrences.open', 2);

    // The other condominium does not get the cached numbers.
    dashboardSwitchUser();
    actingAsSyndic($this->other)->getJson('/api/v1/dashboard/summary')
        ->assertJsonPath('data.kpis.occurrences.open', 7);
    // Back to a syndic of the first one.
    dashboardSwitchUser();
    $this->client = actingAsSyndic($this->condo);

    dashboardOccurrences($this->condo, 1);

    $this->travel(59)->seconds();
    $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.kpis.occurrences.open', 2);
    // Another period, or another limit, is another entry.
    $this->client->getJson('/api/v1/dashboard/summary?days=7')->assertJsonPath('data.kpis.occurrences.open', 3);
    $this->client->getJson('/api/v1/dashboard/summary?limit=1')->assertJsonPath('data.kpis.occurrences.open', 3);

    $this->travel(2)->seconds();
    $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.kpis.occurrences.open', 3);
});

test('days and limit are validated', function () {
    $this->client->getJson('/api/v1/dashboard/summary?days=0')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('days');

    $this->client->getJson('/api/v1/dashboard/summary?limit=50')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('limit');
});
