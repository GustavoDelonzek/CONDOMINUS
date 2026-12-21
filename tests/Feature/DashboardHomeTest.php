<?php

use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceEventType;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;

/*
| FRONTEND#61: the home of the panel with the KPIs first and the queue
| "Precisa da sua atenção" with actions on the row. The summary gains who
| asked and where, the oldest pending reservation and a chosen period; a
| decision or an answer drops its cache; GET /v1/dashboard/activity is the
| "Atividade recente" feed.
*/

beforeEach(function () {
    // 12:00 in São Paulo.
    $this->now = CarbonImmutable::parse('2026-12-19 15:00:00', 'UTC');
    $this->travelTo($this->now);

    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->other = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->syndic = User::factory()->create(['full_name' => 'Marina Souza']);
    $this->client = actingAsSyndic($this->condo, $this->syndic);

    $block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco B']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $block->id, 'number' => '402']);
    $this->resident = User::factory()->create(['full_name' => 'João Teixeira']);
    $this->area = CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Salão de festas']);
});

function homeReservation(array $attributes = []): Reservation
{
    $test = test();

    return Reservation::factory()->create(array_merge([
        'condominium_id' => $test->condo->id,
        'common_area_id' => $test->area->id,
        'unit_id' => $test->unit->id,
        'user_id' => $test->resident->id,
    ], $attributes));
}

function homeOccurrence(array $attributes = []): Occurrence
{
    $test = test();

    return Occurrence::factory()->create(array_merge([
        'condominium_id' => $test->condo->id,
        'unit_id' => $test->unit->id,
        'user_id' => $test->resident->id,
    ], $attributes));
}

describe('summary', function () {
    it('says who asked and where on each pending item, by the name this condominium gave', function () {
        Membership::factory()->resident()->create([
            'user_id' => $this->resident->id,
            'condominium_id' => $this->condo->id,
            'unit_id' => $this->unit->id,
            'display_name' => 'João T.',
        ]);
        homeOccurrence(['created_at' => $this->now->subHours(18)]);
        homeReservation();
        // A porter's occurrence has no unit.
        homeOccurrence(['unit_id' => null, 'created_at' => $this->now->subHour()]);

        $response = $this->client->getJson('/api/v1/dashboard/summary')->assertOk();

        expect($response->json('data.pending.occurrences.items.0.resident'))->toBe(['id' => $this->resident->id, 'name' => 'João T.'])
            ->and($response->json('data.pending.occurrences.items.0.location'))->toBe('Bloco B - 402')
            ->and($response->json('data.pending.occurrences.items.1.location'))->toBe('Portaria')
            ->and($response->json('data.pending.reservations.items.0.resident'))->toBe(['id' => $this->resident->id, 'name' => 'João T.'])
            ->and($response->json('data.pending.reservations.items.0.location'))->toBe('Bloco B - 402');
    });

    it('gives when the oldest pending reservation was asked', function () {
        homeReservation(['created_at' => $this->now->subHours(4)]);
        homeReservation(['created_at' => $this->now->subHours(18)]);
        homeReservation(['created_at' => $this->now->subDays(3), 'status' => 'confirmed']);

        $this->client->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.kpis.reservations.oldest_pending_at', '2026-12-18T21:00:00.000000Z');
    });

    it('takes a chosen period, both days inclusive in the condominium time zone', function () {
        // Opened on 01/12 (so there is a period before to compare) and
        // resolved on 10/12 and on 12/12 (São Paulo), and today.
        $opened = CarbonImmutable::parse('2026-12-01 12:00', 'America/Sao_Paulo');
        homeOccurrence(['created_at' => $opened, 'status' => 'resolved', 'resolved_at' => CarbonImmutable::parse('2026-12-10 12:00', 'America/Sao_Paulo')]);
        homeOccurrence(['created_at' => $opened, 'status' => 'resolved', 'resolved_at' => CarbonImmutable::parse('2026-12-12 23:59', 'America/Sao_Paulo')]);
        homeOccurrence(['created_at' => $opened, 'status' => 'resolved', 'resolved_at' => $this->now->subHour()]);

        $response = $this->client->getJson('/api/v1/dashboard/summary?from=2026-12-10&to=2026-12-12')
            ->assertOk()
            ->assertJsonPath('data.period.days', 3)
            ->assertJsonPath('data.period.from', '2026-12-10T03:00:00.000000Z')
            // Over: it ends at 00:00 of the day after the last one.
            ->assertJsonPath('data.period.to', '2026-12-13T03:00:00.000000Z')
            ->assertJsonPath('data.period.date_from', '2026-12-10')
            ->assertJsonPath('data.period.date_to', '2026-12-12')
            ->assertJsonPath('data.kpis.occurrences.resolved_in_period', 2)
            ->assertJsonPath('data.kpis.previous.period.date_from', '2026-12-07')
            ->assertJsonPath('data.kpis.previous.period.date_to', '2026-12-09');

        expect(collect($response->json('data.kpis.series'))->pluck('date')->all())
            ->toBe(['2026-12-10', '2026-12-11', '2026-12-12']);

        // Ending today, it ends now, and today counts.
        $this->client->getJson('/api/v1/dashboard/summary?from=2026-12-12&to=2026-12-19')
            ->assertOk()
            ->assertJsonPath('data.period.days', 8)
            ->assertJsonPath('data.period.to', '2026-12-19T15:00:00.000000Z')
            ->assertJsonPath('data.kpis.occurrences.resolved_in_period', 2);
    });

    it('validates the chosen period', function () {
        $this->client->getJson('/api/v1/dashboard/summary?from=2026-12-10')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->client->getJson('/api/v1/dashboard/summary?from=2026-12-10&to=2026-12-09')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->client->getJson('/api/v1/dashboard/summary?from=2025-01-01&to=2026-12-19')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('from');

        $this->client->getJson('/api/v1/dashboard/summary?from=2025-12-19&to=2026-12-19')
            ->assertOk()
            ->assertJsonPath('data.period.days', 366);
    });

    it('drops its cache when the syndic decides a reservation', function () {
        $reservation = homeReservation();
        homeReservation();

        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.pending.reservations.total', 2);
        $this->client->getJson('/api/v1/dashboard/summary?days=7')->assertJsonPath('data.pending.reservations.total', 2);

        $this->client->patchJson("/api/v1/reservations/{$reservation->id}", ['status' => 'confirmed'])->assertOk();

        // Every period and limit of the condominium, within the 60 s.
        $this->client->getJson('/api/v1/dashboard/summary')
            ->assertJsonPath('data.pending.reservations.total', 1)
            ->assertJsonPath('data.kpis.reservations.pending', 1);
        $this->client->getJson('/api/v1/dashboard/summary?days=7')->assertJsonPath('data.pending.reservations.total', 1);
    });

    it('drops its cache when an occurrence is answered, and only for its condominium', function () {
        $occurrence = homeOccurrence();
        Occurrence::factory()->create(['condominium_id' => $this->other->id]);

        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.pending.occurrences.total', 1);
        $otherKey = App\Http\Services\DashboardService::cacheKey($this->other->id, '30', 5);

        $occurrence->update(['first_response_at' => $this->now]);

        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.pending.occurrences.total', 0);
        expect(App\Http\Services\DashboardService::cacheKey($this->other->id, '30', 5))->toBe($otherKey);
    });
});

describe('activity', function () {
    it('is for the management only', function () {
        $resident = User::factory()->create();
        Membership::factory()->resident()->create(['user_id' => $resident->id, 'condominium_id' => $this->condo->id]);

        actingAsJwt($resident, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/dashboard/activity')
            ->assertForbidden();
    });

    it('is empty for a new condominium', function () {
        $this->client->getJson('/api/v1/dashboard/activity')
            ->assertOk()
            ->assertExactJson(['status_code' => 200, 'data' => []]);
    });

    it('lists what happened, newest first, with who did it', function () {
        $this->travelTo($this->now->subDays(3));
        $occurrence = homeOccurrence(['title' => 'Vazamento na garagem', 'channel' => 'whatsapp', 'category' => 'maintenance']);

        $this->travelTo($this->now->subDays(2));
        $occurrence->events()->create([
            'condominium_id' => $this->condo->id,
            'type' => OccurrenceEventType::PUBLIC_REPLY,
            'actor_type' => OccurrenceActor::SYNDIC,
            'actor_user_id' => $this->syndic->id,
            'body' => 'Vamos verificar.',
        ]);
        // Internal notes stay out.
        $occurrence->events()->create([
            'condominium_id' => $this->condo->id,
            'type' => OccurrenceEventType::INTERNAL_NOTE,
            'actor_type' => OccurrenceActor::SYNDIC,
            'actor_user_id' => $this->syndic->id,
            'body' => 'Chamar o encanador.',
        ]);

        $this->travelTo($this->now->subDay());
        $reservation = homeReservation();

        $this->travelTo($this->now->subHours(2));
        $announcement = Announcement::factory()->create([
            'condominium_id' => $this->condo->id,
            'author_id' => $this->syndic->id,
            'title' => 'Limpeza da caixa d’água',
        ]);
        foreach (['sent', 'sent', 'pending'] as $status) {
            AnnouncementRecipient::create([
                'announcement_id' => $announcement->id,
                'user_id' => User::factory()->create()->id,
                'status' => $status,
            ]);
        }

        $this->travelTo($this->now);
        $reservation->update(['status' => 'denied', 'decided_at' => $this->now, 'decided_by' => $this->syndic->id]);
        // Another condominium's activity stays out.
        Occurrence::factory()->create(['condominium_id' => $this->other->id]);

        $items = $this->client->getJson('/api/v1/dashboard/activity')->assertOk()->json('data');

        expect(collect($items)->pluck('type')->all())->toBe([
            'reservation_denied',
            'announcement_sent',
            'reservation_requested',
            'occurrence_replied',
            'occurrence_created',
        ]);

        expect($items[0])->toMatchArray([
            'occurred_at' => '2026-12-19T15:00:00.000000Z',
            'actor' => ['id' => $this->syndic->id, 'name' => 'Marina Souza', 'is_me' => true],
        ])->and($items[0]['subject'])->toMatchArray([
            'kind' => 'reservation',
            'id' => $reservation->id,
            'protocol' => $reservation->protocol,
            'title' => 'Salão de festas',
        ]);

        expect($items[1]['recipients'])->toBe(['total' => 3, 'sent' => 2, 'pending' => 1])
            ->and($items[1]['subject']['title'])->toBe('Limpeza da caixa d’água');

        expect($items[2]['actor'])->toBe(['id' => $this->resident->id, 'name' => 'João Teixeira', 'is_me' => false]);

        expect($items[4])->toMatchArray([
            'occurred_at' => '2026-12-16T15:00:00.000000Z',
            'channel' => 'whatsapp',
            'actor' => ['id' => $this->resident->id, 'name' => 'João Teixeira', 'is_me' => false],
            'subject' => [
                'kind' => 'occurrence',
                'id' => $occurrence->id,
                'protocol' => $occurrence->protocol,
                'title' => 'Vazamento na garagem',
                'category' => 'maintenance',
            ],
        ]);
    });

    it('keeps the newest rows up to the limit, which is validated', function () {
        foreach (range(1, 5) as $hours) {
            $this->travelTo($this->now->subHours($hours));
            homeOccurrence();
        }
        $this->travelTo($this->now);

        $items = $this->client->getJson('/api/v1/dashboard/activity?limit=3')->assertOk()->json('data');

        expect($items)->toHaveCount(3)
            ->and(collect($items)->pluck('occurred_at')->all())->toBe([
                '2026-12-19T14:00:00.000000Z',
                '2026-12-19T13:00:00.000000Z',
                '2026-12-19T12:00:00.000000Z',
            ]);

        $this->client->getJson('/api/v1/dashboard/activity?limit=50')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('limit');
    });
});
