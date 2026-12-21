<?php

use App\Jobs\SendOccurrenceNotification;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\User;
use App\Models\WhatsappInstance;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/*
| #95: a public reply only counts as an answer (first_response_at,
| responded_at, admin_response) once the resident gets it. A reply whose
| WhatsApp message failed stays in the timeline, but the occurrence keeps
| awaiting an answer: unanswered counter, "Sem resposta", deadline and
| response-time report. No channel (no_recipient) or the notice switched
| off: it counts at once.
*/

beforeEach(function () {
    $this->now = CarbonImmutable::parse('2026-12-19 13:00:00', 'UTC');
    $this->travelTo($this->now);

    $this->whatsapp = fakeWhatsApp();
    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->syndic = User::factory()->create();
    Membership::factory()->syndic()->create(['user_id' => $this->syndic->id, 'condominium_id' => $this->condo->id]);
    $this->resident = User::factory()->create(['phone_number' => '+5541999998888']);
    $this->occurrence = Occurrence::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->resident->id,
        'status' => 'open',
        'created_at' => $this->now->subHours(3),
    ]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);
});

function deliveryReply(string $body, array $extra = []): Illuminate\Testing\TestResponse
{
    return actingAsJwt(test()->syndic, ['X-Condo-Id' => test()->condo->id])
        ->postJson('/api/v1/occurrences/'.test()->occurrence->id.'/events', ['type' => 'public_reply', 'body' => $body, ...$extra]);
}

function deliveryPatch(array $payload): Illuminate\Testing\TestResponse
{
    return actingAsJwt(test()->syndic, ['X-Condo-Id' => test()->condo->id])
        ->patchJson('/api/v1/occurrences/'.test()->occurrence->id, $payload);
}

/** The WhatsApp refuses the next message for good ("o WhatsApp não aceitou a mensagem"). */
function refuseNextMessage(): void
{
    test()->whatsapp->failNext(1, new RequestException(new Response(new Psr7Response(400))));
}

function expectAwaitingAnswer(Occurrence $occurrence): void
{
    $occurrence->refresh();
    expect($occurrence->first_response_at)->toBeNull()
        ->and($occurrence->responded_at)->toBeNull()
        ->and($occurrence->admin_response)->toBeNull();
}

describe('a reply that did not reach the resident', function () {
    test('a refused message keeps the occurrence unanswered, the reply in the timeline', function () {
        refuseNextMessage();

        deliveryReply('O encanador vem amanhã.')->assertCreated();

        expectAwaitingAnswer($this->occurrence);
        $failed = $this->occurrence->events()->where('type', 'notification_failed')->sole();
        $reply = $this->occurrence->events()->where('type', 'public_reply')->sole();
        expect($failed->payload['reason'])->toBe('send_failed')
            ->and($failed->payload['events'])->toBe([$reply->id]);
    });

    test('a reply saved with the status, refused, keeps it unanswered', function () {
        refuseNextMessage();

        deliveryPatch(['status' => 'in_progress', 'admin_response' => 'Vamos ver.'])->assertOk();

        expectAwaitingAnswer($this->occurrence);
        expect($this->occurrence->status)->toBe('in_progress');
    });

    test('a condominium without a WhatsApp instance keeps it unanswered', function () {
        WhatsappInstance::query()->delete();

        deliveryReply('Vamos ver.')->assertCreated();

        expectAwaitingAnswer($this->occurrence);
    });

    test('a retry that gives up keeps it unanswered', function () {
        Queue::fake();
        deliveryReply('Vamos ver.')->assertCreated();
        $job = Queue::pushed(SendOccurrenceNotification::class)->sole();

        $job->failed(new RuntimeException('timeout'));

        expectAwaitingAnswer($this->occurrence);
    });

    test('it still counts as unanswered in the dashboard and the "Sem resposta" filter', function () {
        refuseNextMessage();
        deliveryReply('Vamos ver.')->assertCreated();

        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.pending.occurrences.total', 1)
            ->assertJsonPath('data.pending.occurrences.items.0.id', $this->occurrence->id)
            ->assertJsonPath('data.kpis.occurrences.responded_in_period', 0);

        // The panel's "Sem resposta" reads first_response_at of the listing.
        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/occurrences?status=open')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->occurrence->id)
            ->assertJsonPath('data.0.first_response_at', null);
    });

    test('the response-time report does not count it', function () {
        refuseNextMessage();
        deliveryReply('Vamos ver.')->assertCreated();

        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/reports/occurrences')
            ->assertOk()
            ->assertJsonPath('data.first_response.count', 0)
            ->assertJsonPath('data.first_response.median_seconds', null);
    });

    test('a status change alone never counts as an answer, even delivered', function () {
        deliveryPatch(['status' => 'in_progress'])->assertOk();

        expect($this->occurrence->events()->where('type', 'notification_sent')->count())->toBe(1);
        expectAwaitingAnswer($this->occurrence);
    });
});

describe('a reply that reached the resident', function () {
    test('a delivered reply counts at once with the sync queue', function () {
        deliveryReply('Vamos ver.')->assertCreated();

        $occurrence = $this->occurrence->refresh();
        expect($occurrence->first_response_at->equalTo($this->now))->toBeTrue()
            ->and($occurrence->responded_at->equalTo($this->now))->toBeTrue()
            ->and($occurrence->admin_response)->toBe('Vamos ver.');
    });

    test('it counts when WhatsApp accepts the message, not when it was written', function () {
        Queue::fake();
        deliveryReply('Vamos ver.')->assertCreated();
        expectAwaitingAnswer($this->occurrence);

        $this->travel(5)->minutes();
        Queue::pushed(SendOccurrenceNotification::class)->sole()->handle($this->whatsapp);

        $occurrence = $this->occurrence->refresh();
        expect($occurrence->first_response_at->equalTo($this->now->addMinutes(5)))->toBeTrue()
            ->and($occurrence->responded_at->equalTo($this->now->addMinutes(5)))->toBeTrue();
    });

    test('sending again after a failure counts at the time of the new send', function () {
        refuseNextMessage();
        deliveryReply('Vamos ver.')->assertCreated();
        expectAwaitingAnswer($this->occurrence);

        $this->travel(2)->hours();
        deliveryReply('Vamos ver (reenvio).')->assertCreated();

        $occurrence = $this->occurrence->refresh();
        expect($occurrence->first_response_at->equalTo($this->now->addHours(2)))->toBeTrue()
            ->and($occurrence->admin_response)->toBe('Vamos ver (reenvio).');

        Cache::flush();
        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/reports/occurrences')
            ->assertOk()
            ->assertJsonPath('data.first_response.count', 1)
            // Opened 3 h before the failed reply, answered 2 h after it.
            ->assertJsonPath('data.first_response.median_seconds', 5 * 3600);
    });

    test('a later failure does not undo an answer already delivered', function () {
        deliveryReply('Primeira.')->assertCreated();
        $this->travel(1)->hour();
        refuseNextMessage();
        deliveryReply('Segunda.')->assertCreated();

        $occurrence = $this->occurrence->refresh();
        expect($occurrence->first_response_at->equalTo($this->now))->toBeTrue()
            ->and($occurrence->responded_at->equalTo($this->now))->toBeTrue()
            ->and($occurrence->admin_response)->toBe('Primeira.');
    });
});

describe('no channel to the resident', function () {
    test('with no resident to write to (no_recipient) it counts as answered at once', function () {
        $this->resident->delete();

        deliveryReply('Vamos ver.')->assertCreated();

        $occurrence = $this->occurrence->refresh();
        expect($this->occurrence->events()->where('type', 'notification_failed')->sole()->payload['reason'])->toBe('no_recipient')
            ->and($occurrence->first_response_at->equalTo($this->now))->toBeTrue()
            ->and($occurrence->admin_response)->toBe('Vamos ver.');
    });

    test('a reply with the notice switched off counts as answered at once', function () {
        deliveryReply('Anotado.', ['notify_resident' => false])->assertCreated();
        deliveryPatch(['status' => 'open', 'admin_response' => 'Visto.', 'notify_resident' => false])->assertOk();

        $occurrence = $this->occurrence->refresh();
        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($occurrence->first_response_at->equalTo($this->now))->toBeTrue()
            ->and($occurrence->admin_response)->toBe('Visto.');
    });
});

function deliveryEvent(Occurrence $occurrence, string $type, CarbonImmutable $at, array $payload = [], ?string $body = null): App\Models\OccurrenceEvent
{
    // created_at is not fillable: the event happened at $at.
    $event = new App\Models\OccurrenceEvent;
    $event->forceFill([
        'occurrence_id' => $occurrence->id,
        'condominium_id' => $occurrence->condominium_id,
        'type' => $type,
        'actor_type' => $type === 'public_reply' ? 'syndic' : 'system',
        'body' => $body,
        'payload' => $payload === [] ? new stdClass : $payload,
        'created_at' => $at,
    ])->save();

    return $event;
}

function runRecountMigration(): void
{
    (require database_path('migrations/2026_12_21_000001_recount_occurrence_answers_not_delivered.php'))->up();
}

describe('data fix of the answers counted before #95', function () {
    test('it recounts from the timeline only the occurrences with an undelivered reply, and is idempotent', function () {
        $t = $this->now->subHours(2);
        $make = fn () => Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->resident->id,
            'status' => 'open',
            'created_at' => $t->subHour(),
        ]);

        // Only a failed reply: back to unanswered.
        $lost = $make();
        $reply = deliveryEvent($lost, 'public_reply', $t, body: 'Perdida.');
        deliveryEvent($lost, 'notification_failed', $t, ['events' => [$reply->id], 'reason' => 'send_failed']);
        $lost->forceFill(['first_response_at' => $t, 'responded_at' => $t, 'admin_response' => 'Perdida.'])->save();

        // A failed reply, then one delivered 5 min after it was written.
        $resent = $make();
        $first = deliveryEvent($resent, 'public_reply', $t, body: 'Primeira.');
        deliveryEvent($resent, 'notification_failed', $t, ['events' => [$first->id], 'reason' => 'no_instance']);
        $second = deliveryEvent($resent, 'public_reply', $t->addHour(), body: 'Segunda.');
        deliveryEvent($resent, 'notification_sent', $t->addHour()->addMinutes(5), ['events' => [$second->id]]);
        $resent->forceFill(['first_response_at' => $t, 'responded_at' => $t->addHour(), 'admin_response' => 'Segunda.'])->save();

        // No channel, delivered, and a stale value elsewhere: untouched.
        $noChannel = $make();
        $reply = deliveryEvent($noChannel, 'public_reply', $t, body: 'Sem canal.');
        deliveryEvent($noChannel, 'notification_failed', $t, ['events' => [$reply->id], 'reason' => 'no_recipient']);
        $noChannel->forceFill(['first_response_at' => $t, 'responded_at' => $t, 'admin_response' => 'Sem canal.'])->save();
        $delivered = $make();
        $reply = deliveryEvent($delivered, 'public_reply', $t, body: 'Entregue.');
        deliveryEvent($delivered, 'notification_sent', $t, ['events' => [$reply->id]]);
        $delivered->forceFill(['first_response_at' => $t->subMinute(), 'responded_at' => $t, 'admin_response' => 'Entregue.'])->save();

        runRecountMigration();
        runRecountMigration();

        expectAwaitingAnswer($lost);
        $resent->refresh();
        expect($resent->first_response_at->equalTo($t->addHour()->addMinutes(5)))->toBeTrue()
            ->and($resent->responded_at->equalTo($t->addHour()->addMinutes(5)))->toBeTrue()
            ->and($resent->admin_response)->toBe('Segunda.')
            ->and($noChannel->refresh()->first_response_at->equalTo($t))->toBeTrue()
            ->and($delivered->refresh()->first_response_at->equalTo($t->subMinute()))->toBeTrue();
    });
});
