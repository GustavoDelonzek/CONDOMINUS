<?php

use App\Enums\OccurrenceEventType;
use App\Enums\OccurrenceStatus;
use App\Http\Enums\EnumRoleUser;
use App\Http\Services\OccurrenceService;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/*
| #39: append-only timeline of an occurrence, status transitions in one
| place, public reply separated from internal note.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->syndic = User::factory()->create(['full_name' => 'Síndica Ana']);
    Membership::factory()->syndic()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
    ]);
    $this->resident = User::factory()->create(['phone_number' => '+5541999998888']);
    $this->occurrence = Occurrence::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->resident->id,
    ]);
});

function asSyndic(): Tests\TestCase
{
    return actingAsJwt(test()->syndic, ['X-Condo-Id' => test()->condo->id]);
}

/**
 * Without notifying unless asked: the resident's notice (#16) adds its own
 * events, covered in OccurrenceNotificationTest.
 */
function patchOccurrence(array $payload): Illuminate\Testing\TestResponse
{
    return asSyndic()->patchJson('/api/v1/occurrences/'.test()->occurrence->id, ['notify_resident' => false, ...$payload]);
}

function eventTypes(Occurrence $occurrence): array
{
    return $occurrence->events()->get()->map(fn (OccurrenceEvent $e) => $e->type->value)->all();
}

describe('status machine', function () {
    test('allowed transitions', function (OccurrenceStatus $from, array $to) {
        expect($from->allowedTransitions())->toBe($to);
    })->with([
        'open' => [OccurrenceStatus::OPEN, [OccurrenceStatus::IN_PROGRESS, OccurrenceStatus::RESOLVED, OccurrenceStatus::CLOSED]],
        'in progress' => [OccurrenceStatus::IN_PROGRESS, [OccurrenceStatus::RESOLVED, OccurrenceStatus::CLOSED]],
        'resolved (reopen or close)' => [OccurrenceStatus::RESOLVED, [OccurrenceStatus::IN_PROGRESS, OccurrenceStatus::CLOSED]],
        'closed is final' => [OccurrenceStatus::CLOSED, []],
    ]);

    test('the resource exposes the allowed transitions', function () {
        patchOccurrence(['status' => 'resolved', 'close_reason' => 'resolved_elsewhere'])
            ->assertOk()
            ->assertJsonPath('data.allowed_transitions', ['in_progress', 'closed']);
    });
});

describe('created event', function () {
    test('every new occurrence starts its timeline with "created"', function () {
        expect($this->occurrence->events()->sole())
            ->type->toBe(OccurrenceEventType::CREATED)
            ->actor_user_id->toBe($this->resident->id)
            ->condominium_id->toBe($this->condo->id);
    });

    test('the bot creates the occurrence with its "created" event', function () {
        $whatsapp = fakeWhatsApp();
        $user = User::factory()->create(['phone_number' => '+5541988887777']);
        Membership::factory()->create([
            'user_id' => $user->id,
            'condominium_id' => $this->condo->id,
            'unit_id' => App\Models\Unit::factory()->create(['condominium_id' => $this->condo->id])->id,
        ]);

        foreach (['oi', '1', 'Vazamento', 'Água no corredor', 'pular', '1'] as $text) {
            sendFromWhatsApp('5541988887777@s.whatsapp.net', $text, $this->condo, $whatsapp);
        }

        $occurrence = Occurrence::where('user_id', $user->id)->sole();
        expect(eventTypes($occurrence))->toBe(['created'])
            ->and($occurrence->events()->sole()->payload)->toBe(['channel' => 'whatsapp', 'category' => 'leak', 'priority' => 'high']);
    });
});

describe('transitions through PATCH', function () {
    test('a status change is recorded with from and to', function () {
        patchOccurrence(['status' => 'in_progress'])->assertOk();

        $event = $this->occurrence->events()->get()->last();
        expect($event->type)->toBe(OccurrenceEventType::STATUS_CHANGED)
            ->and($event->payload)->toEqual(['from' => 'open', 'to' => 'in_progress', 'reopened' => false])
            ->and($event->actor_user_id)->toBe($this->syndic->id)
            ->and($event->actor_type->value)->toBe('syndic');
    });

    test('the same status is not a transition and records nothing', function () {
        patchOccurrence(['status' => 'open', 'priority' => 'high'])->assertOk();

        expect(eventTypes($this->occurrence))->toBe(['created'])
            ->and($this->occurrence->fresh()->priority)->toBe('high');
    });

    test('an invalid transition is refused and records nothing', function () {
        $this->occurrence->forceFill(['status' => 'closed'])->save();

        patchOccurrence(['status' => 'in_progress', 'admin_response' => 'Reabrindo'])->assertUnprocessable();

        expect($this->occurrence->fresh())
            ->status->toBe('closed')
            ->admin_response->toBeNull()
            ->and(eventTypes($this->occurrence))->toBe(['created']);
    });

    test('resolve stamps resolved_at, close stamps closed_at', function () {
        Carbon::setTestNow('2026-12-10 10:00:00');
        patchOccurrence(['status' => 'resolved', 'close_reason' => 'resolved_elsewhere'])->assertOk()
            ->assertJsonPath('data.resolved_at', fn ($v) => $v !== null);

        Carbon::setTestNow('2026-12-11 10:00:00');
        patchOccurrence(['status' => 'closed'])->assertOk();

        $occurrence = $this->occurrence->fresh();
        expect($occurrence->resolved_at->toDateString())->toBe('2026-12-10')
            ->and($occurrence->closed_at->toDateString())->toBe('2026-12-11');
    });

    test('resolved -> in_progress reopens and clears resolved_at', function () {
        patchOccurrence(['status' => 'resolved', 'close_reason' => 'resolved_elsewhere'])->assertOk();
        patchOccurrence(['status' => 'in_progress'])->assertOk();

        $occurrence = $this->occurrence->fresh();
        expect($occurrence->status)->toBe('in_progress')
            ->and($occurrence->resolved_at)->toBeNull()
            ->and($occurrence->events()->get()->last()->payload)
            ->toEqual(['from' => 'resolved', 'to' => 'in_progress', 'reopened' => true]);
    });

    test('the service refuses a transition the enum does not allow', function () {
        app(OccurrenceService::class)->transition($this->occurrence, OccurrenceStatus::OPEN);
    })->throws(Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException::class);
});

describe('admin_response compatibility', function () {
    test('an answer becomes a public reply and the last answer is kept in admin_response', function () {
        $first = now()->addHour()->startOfSecond();
        Carbon::setTestNow($first);
        patchOccurrence(['status' => 'in_progress', 'admin_response' => 'Técnico agendado.'])->assertOk();

        Carbon::setTestNow($first->copy()->addHours(2));
        patchOccurrence(['status' => 'in_progress', 'admin_response' => 'Técnico chegou.'])
            ->assertOk()
            ->assertJsonPath('data.admin_response', 'Técnico chegou.');

        $occurrence = $this->occurrence->fresh();
        $replies = $occurrence->events()->where('type', 'public_reply')->pluck('body')->all();

        expect(eventTypes($occurrence))->toBe(['created', 'status_changed', 'public_reply', 'public_reply'])
            ->and($replies)->toBe(['Técnico agendado.', 'Técnico chegou.'])
            ->and($occurrence->first_response_at->equalTo($first))->toBeTrue()
            ->and($occurrence->responded_at->equalTo($first->copy()->addHours(2)))->toBeTrue();
    });

    test('sending the same answer again records and notifies it again', function () {
        $whatsapp = fakeWhatsApp();
        WhatsappInstance::create([
            'condominium_id' => $this->condo->id,
            'instance_id' => 'condo-inst',
            'instance_token' => 'token',
            'status' => 'connected',
        ]);

        $payload = ['status' => 'in_progress', 'admin_response' => 'Técnico agendado.', 'notify_resident' => true];
        patchOccurrence($payload)->assertOk();
        patchOccurrence($payload)->assertOk();

        expect($this->occurrence->events()->where('type', 'public_reply')->count())->toBe(2)
            ->and($whatsapp->sent)->toHaveCount(2);
    });
});

describe('POST /occurrences/{id}/events', function () {
    test('an internal note does not touch the public answer nor first_response_at', function () {
        asSyndic()->postJson("/api/v1/occurrences/{$this->occurrence->id}/events", [
            'type' => 'internal_note',
            'body' => 'Liguei pro encanador, volta sexta.',
            'notify_resident' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'internal_note')
            ->assertJsonPath('data.visibility', 'internal')
            ->assertJsonPath('data.actor.full_name', 'Síndica Ana');

        expect($this->occurrence->fresh())
            ->admin_response->toBeNull()
            ->first_response_at->toBeNull()
            ->and(MessageLog::count())->toBe(0);
    });

    test('a public reply sets first_response_at once and notifies with protocol and status', function () {
        $whatsapp = fakeWhatsApp();
        WhatsappInstance::create([
            'condominium_id' => $this->condo->id,
            'instance_id' => 'condo-inst',
            'instance_token' => 'token',
            'status' => 'connected',
        ]);

        Carbon::setTestNow('2026-12-10 10:00:00');
        asSyndic()->postJson("/api/v1/occurrences/{$this->occurrence->id}/events", [
            'type' => 'public_reply',
            'body' => 'O encanador vem amanhã às 9h.',
            'notify_resident' => true,
        ])->assertCreated()->assertJsonPath('data.visibility', 'public');

        Carbon::setTestNow('2026-12-10 11:00:00');
        asSyndic()->postJson("/api/v1/occurrences/{$this->occurrence->id}/events", [
            'type' => 'public_reply',
            'body' => 'Confirmado.',
            'notify_resident' => false,
        ])->assertCreated();

        $occurrence = $this->occurrence->fresh();
        expect($occurrence->first_response_at->format('H:i'))->toBe('10:00')
            ->and($occurrence->admin_response)->toBe('Confirmado.')
            ->and($whatsapp->sent)->toHaveCount(1)
            ->and($whatsapp->sent[0]['text'])
            ->toContain($occurrence->protocol)
            ->toContain('Status: *Aberta*')
            ->toContain('O encanador vem amanhã às 9h.');
    });

    test('only public replies and internal notes can be posted', function (array $payload) {
        asSyndic()->postJson("/api/v1/occurrences/{$this->occurrence->id}/events", $payload)
            ->assertUnprocessable();

        expect(eventTypes($this->occurrence))->toBe(['created']);
    })->with([
        'system type' => [['type' => 'status_changed', 'body' => 'x']],
        'notification' => [['type' => 'notification_sent', 'body' => 'x']],
        'no body' => [['type' => 'internal_note']],
    ]);

    test('a closed occurrence refuses public replies but takes internal notes', function () {
        $this->occurrence->forceFill(['status' => 'closed', 'admin_response' => 'Resolvido.'])->save();
        $url = "/api/v1/occurrences/{$this->occurrence->id}/events";

        asSyndic()->postJson($url, ['type' => 'public_reply', 'body' => 'Mais uma coisa.', 'notify_resident' => true])
            ->assertUnprocessable();
        patchOccurrence(['status' => 'closed', 'admin_response' => 'Mais uma coisa.', 'notify_resident' => true])
            ->assertUnprocessable();
        patchOccurrence(['status' => 'closed', 'admin_response' => 'Resolvido.'])->assertUnprocessable();
        patchOccurrence(['status' => 'closed', 'priority' => 'low'])->assertOk();
        asSyndic()->postJson($url, ['type' => 'internal_note', 'body' => 'Arquivado.'])->assertCreated();

        expect(eventTypes($this->occurrence))->toBe(['created', 'internal_note'])
            ->and($this->occurrence->fresh()->admin_response)->toBe('Resolvido.')
            ->and(MessageLog::count())->toBe(0);
    });

    test('closing with a final answer still records the reply', function () {
        patchOccurrence(['status' => 'closed', 'close_reason' => 'duplicate', 'admin_response' => 'Duplicada da OC-1.'])->assertOk();

        expect(eventTypes($this->occurrence))->toBe(['created', 'status_changed', 'public_reply']);
    });

    test('company admin cannot write on an occurrence', function () {
        $user = User::factory()->create();
        Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create([
            'user_id' => $user->id,
            'condominium_id' => $this->condo->id,
        ]);

        actingAsJwt($user, ['X-Condo-Id' => $this->condo->id])
            ->postJson("/api/v1/occurrences/{$this->occurrence->id}/events", ['type' => 'internal_note', 'body' => 'x'])
            ->assertForbidden();
    });
});

describe('GET /occurrences/{id}/events', function () {
    test('lists the whole timeline in order, internal notes included', function () {
        patchOccurrence(['status' => 'in_progress', 'admin_response' => 'Vamos verificar.'])->assertOk();
        asSyndic()->postJson("/api/v1/occurrences/{$this->occurrence->id}/events", [
            'type' => 'internal_note',
            'body' => 'Chamar zelador.',
        ])->assertCreated();
        patchOccurrence(['status' => 'resolved'])->assertOk();

        asSyndic()->getJson("/api/v1/occurrences/{$this->occurrence->id}/events")
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.*.type', ['created', 'status_changed', 'public_reply', 'internal_note', 'status_changed'])
            ->assertJsonPath('data.0.actor_type', 'resident')
            ->assertJsonPath('data.2.body', 'Vamos verificar.')
            ->assertJsonPath('data.3.visibility', 'internal');
    });

    test('company admin can read the timeline', function () {
        $user = User::factory()->create();
        Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create([
            'user_id' => $user->id,
            'condominium_id' => $this->condo->id,
        ]);

        actingAsJwt($user, ['X-Condo-Id' => $this->condo->id])
            ->getJson("/api/v1/occurrences/{$this->occurrence->id}/events")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    test('leaves out the error text of a notice failure recorded before #70', function () {
        $this->occurrence->events()->create([
            'condominium_id' => $this->condo->id,
            'type' => OccurrenceEventType::NOTIFICATION_FAILED,
            'actor_type' => 'system',
            'payload' => ['events' => [], 'reason' => 'send_failed', 'error' => 'RuntimeException: token XYZ'],
        ]);

        asSyndic()->getJson("/api/v1/occurrences/{$this->occurrence->id}/events")
            ->assertOk()
            ->assertJsonPath('data.1.type', 'notification_failed')
            ->assertJsonPath('data.1.payload', ['events' => [], 'reason' => 'send_failed']);
    });
});

describe('append-only', function () {
    test('the model refuses to update an event', function () {
        $event = $this->occurrence->events()->sole();
        $event->body = 'changed';
        $event->save();
    })->throws(LogicException::class, 'append-only');

    test('the database refuses to update an event', function () {
        OccurrenceEvent::query()->update(['body' => 'changed']);
    })->throws(QueryException::class, 'append-only');

    test('clearing the actor does not open a way to rewrite the event', function () {
        OccurrenceEvent::query()->update(['actor_user_id' => null, 'body' => 'changed']);
    })->throws(QueryException::class, 'append-only');

    test('hard deleting the author keeps the event without its actor', function () {
        asSyndic()->postJson("/api/v1/occurrences/{$this->occurrence->id}/events", [
            'type' => 'internal_note',
            'body' => 'Chamar zelador.',
        ])->assertCreated();

        $this->syndic->forceDelete();

        $note = $this->occurrence->events()->where('type', 'internal_note')->sole();
        expect($note->actor_user_id)->toBeNull()
            ->and($note->body)->toBe('Chamar zelador.');
    });

    test('hard deleting the resident removes the occurrence and its events', function () {
        $this->resident->forceDelete();

        expect(OccurrenceEvent::count())->toBe(0);
    });

    test('events go away with their occurrence', function () {
        $this->occurrence->forceDelete();

        expect(OccurrenceEvent::count())->toBe(0);
    });
});

describe('what the resident may see (#70)', function () {
    it('never includes internal notes nor the record of notices', function () {
        expect(OccurrenceEventType::INTERNAL_NOTE->isVisibleToResident())->toBeFalse()
            ->and(OccurrenceEventType::NOTIFICATION_SENT->isVisibleToResident())->toBeFalse()
            ->and(OccurrenceEventType::NOTIFICATION_FAILED->isVisibleToResident())->toBeFalse()
            ->and(OccurrenceEventType::visibleToResident())->toBe([
                OccurrenceEventType::CREATED,
                OccurrenceEventType::STATUS_CHANGED,
                OccurrenceEventType::PUBLIC_REPLY,
                OccurrenceEventType::RESIDENT_INFO,
                OccurrenceEventType::ATTACHMENT_ADDED,
            ]);
    });

    it('filters the timeline with the visibleToResident scope', function () {
        foreach (OccurrenceEventType::cases() as $type) {
            if ($type !== OccurrenceEventType::CREATED) {
                $this->occurrence->events()->create([
                    'condominium_id' => $this->condo->id,
                    'type' => $type,
                    'actor_type' => 'system',
                    'body' => $type->value,
                ]);
            }
        }

        expect($this->occurrence->events()->visibleToResident()->pluck('type')->all())->toBe([
            OccurrenceEventType::CREATED,
            OccurrenceEventType::STATUS_CHANGED,
            OccurrenceEventType::PUBLIC_REPLY,
            OccurrenceEventType::RESIDENT_INFO,
            OccurrenceEventType::ATTACHMENT_ADDED,
        ]);
    });
});
