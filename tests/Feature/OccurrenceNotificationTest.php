<?php

use App\Enums\MessageStatus;
use App\Enums\OccurrenceEventType;
use App\Jobs\SendOccurrenceNotification;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\OutgoingMessage;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/*
| #16 (occurrences): every public reply and relevant status change tells
| the resident, by default, with protocol, status in Portuguese and the
| syndic's text; the outcome lands in the timeline.
*/

beforeEach(function () {
    $this->whatsapp = fakeWhatsApp();
    $this->condo = Condominium::factory()->create();
    $this->syndic = User::factory()->create();
    Membership::factory()->syndic()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
    ]);
    $this->resident = User::factory()->create(['phone_number' => '+5541999998888']);
    $this->occurrence = Occurrence::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->resident->id,
        'title' => 'Vazamento: água no teto',
        'status' => 'open',
    ]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);
});

function notifyPatch(array $payload): Illuminate\Testing\TestResponse
{
    return actingAsJwt(test()->syndic, ['X-Condo-Id' => test()->condo->id])
        ->patchJson('/api/v1/occurrences/'.test()->occurrence->id, $payload);
}

function notifyPost(array $payload): Illuminate\Testing\TestResponse
{
    return actingAsJwt(test()->syndic, ['X-Condo-Id' => test()->condo->id])
        ->postJson('/api/v1/occurrences/'.test()->occurrence->id.'/events', $payload);
}

/** @return list<OccurrenceEvent> */
function notificationEvents(Occurrence $occurrence): array
{
    return $occurrence->events()
        ->whereIn('type', ['notification_sent', 'notification_failed'])
        ->get()->all();
}

describe('what notifies', function () {
    test('a status change alone notifies, without a notify flag', function (string $status, string $label) {
        // A direct close needs a reason (#74); ignored for in_progress.
        notifyPatch(['status' => $status, 'close_reason' => 'resolved_elsewhere'])->assertOk();

        $protocol = $this->occurrence->fresh()->protocol;
        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->lastText())->toBe(
                "*Ocorrência {$protocol}* — Vazamento: água no teto\nStatus: *{$label}*"
            );
    })->with([
        ['in_progress', 'Em andamento'],
        ['resolved', 'Resolvida'],
        ['closed', 'Encerrada'],
    ]);

    test('a reopening says so', function () {
        $this->occurrence->forceFill(['status' => 'resolved'])->save();

        notifyPatch(['status' => 'in_progress'])->assertOk();

        expect($this->whatsapp->lastText())->toContain('Status: *Em andamento* (reaberta)');
    });

    test('status change and answer in the same save are one message', function () {
        notifyPatch(['status' => 'resolved', 'close_reason' => 'resolved_elsewhere', 'admin_response' => 'Cano trocado.'])->assertOk();

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->lastText())
            ->toContain($this->occurrence->fresh()->protocol)
            ->toContain('Status: *Resolvida*')
            ->toContain('Síndico: "Cano trocado."');

        $sent = $this->occurrence->events()->where('type', 'notification_sent')->sole();
        $triggers = $this->occurrence->events()->whereIn('type', ['status_changed', 'public_reply'])->pluck('id')->all();
        expect($sent->payload['events'])->toEqualCanonicalizing($triggers);
    });

    test('a public reply posted on the timeline notifies by default', function () {
        notifyPost(['type' => 'public_reply', 'body' => 'O encanador vem amanhã às 9h.'])->assertCreated();

        expect($this->whatsapp->lastText())
            ->toContain('Status: *Aberta*')
            ->toContain('Síndico: "O encanador vem amanhã às 9h."');
    });

    test('closing with a final answer notifies once', function () {
        notifyPatch(['status' => 'closed', 'close_reason' => 'resolved_elsewhere', 'admin_response' => 'Encerrada a pedido do morador.'])->assertOk();

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->lastText())->toContain('Status: *Encerrada*');
    });

    test('nothing to tell, nothing sent', function (array $payload) {
        notifyPatch($payload)->assertOk();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(notificationEvents($this->occurrence))->toBeEmpty();
    })->with([
        'priority only' => [['status' => 'open', 'priority' => 'high']],
        'empty answer' => [['status' => 'open', 'admin_response' => '  ']],
    ]);

    test('an internal note never notifies', function () {
        notifyPost(['type' => 'internal_note', 'body' => 'Liguei pro encanador.'])->assertCreated();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(notificationEvents($this->occurrence))->toBeEmpty();
    });

    test('the panel can opt out per save', function () {
        notifyPatch(['status' => 'in_progress', 'admin_response' => 'Visto.', 'notify_resident' => false])->assertOk();
        notifyPost(['type' => 'public_reply', 'body' => 'Mais um.', 'notify_resident' => false])->assertCreated();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(MessageLog::count())->toBe(0)
            ->and(notificationEvents($this->occurrence))->toBeEmpty();
    });

    test('a null notify_resident is rejected instead of silently switching the notice off', function () {
        notifyPatch(['status' => 'in_progress', 'notify_resident' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('notify_resident');
        notifyPost(['type' => 'public_reply', 'body' => 'Oi.', 'notify_resident' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('notify_resident');

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($this->occurrence->fresh()->status)->toBe('open');
    });
});

describe('outcome in the timeline', function () {
    test('a delivered message is recorded as notification_sent', function () {
        notifyPatch(['status' => 'in_progress'])->assertOk();

        $log = MessageLog::sole();
        $event = $this->occurrence->events()->get()->last();

        expect($log->status)->toBe(MessageStatus::SENT)
            ->and($event->type)->toBe(OccurrenceEventType::NOTIFICATION_SENT)
            ->and($event->actor_type->value)->toBe('system')
            ->and($event->payload['message_log_id'])->toBe($log->id);
    });

    test('the timeline endpoint shows it', function () {
        notifyPatch(['status' => 'in_progress'])->assertOk();

        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson("/api/v1/occurrences/{$this->occurrence->id}/events")
            ->assertOk()
            ->assertJsonPath('data.2.type', 'notification_sent');
    });

    test('without a WhatsApp instance it is recorded as notification_failed', function () {
        WhatsappInstance::query()->delete();

        notifyPatch(['status' => 'in_progress'])->assertOk();

        $event = $this->occurrence->events()->where('type', 'notification_failed')->sole();
        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($event->payload['reason'])->toBe('no_instance')
            ->and($event->payload['message_log_id'])->toBe(MessageLog::sole()->id);
    });

    test('without a resident to write to it is recorded as notification_failed', function () {
        $this->resident->delete();

        notifyPatch(['status' => 'in_progress'])->assertOk();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(MessageLog::count())->toBe(0)
            ->and($this->occurrence->events()->where('type', 'notification_failed')->sole()->payload['reason'])
            ->toBe('no_recipient');
    });

    test('a send that gives up is recorded as notification_failed, the error only in the log (#70)', function () {
        Log::spy();
        $message = OutgoingMessage::logged($this->condo->id, $this->resident->id, '5541999998888', 'oi');
        $job = new SendOccurrenceNotification('condo-inst', $message, $this->occurrence->id, ['trigger']);

        $job->failed(new RuntimeException('timeout at 10.0.0.5 with token abc'));

        $event = $this->occurrence->events()->where('type', 'notification_failed')->sole();
        expect(MessageLog::find($message->messageLogId)->status)->toBe(MessageStatus::FAILED)
            ->and($event->payload)->toEqual([
                'events' => ['trigger'],
                'message_log_id' => $message->messageLogId,
                'reason' => 'send_failed',
            ])
            ->and(json_encode($event->getAttributes()))->not->toContain('10.0.0.5');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($text, $context) => $text === 'Resident not told of an occurrence update'
                && $context['reason'] === 'send_failed'
                && str_contains($context['error'], 'timeout at 10.0.0.5'));
    });

    test('the timeline endpoint never shows an error text in a notification event (#70)', function () {
        WhatsappInstance::query()->delete();

        notifyPatch(['status' => 'in_progress'])->assertOk();

        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson("/api/v1/occurrences/{$this->occurrence->id}/events")
            ->assertOk()
            ->assertJsonPath('data.2.type', 'notification_failed')
            ->assertJsonPath('data.2.payload.reason', 'no_instance')
            ->assertJsonMissingPath('data.2.payload.error');
    });

    test('a permanent provider error is recorded once as notification_failed', function () {
        $message = OutgoingMessage::logged($this->condo->id, $this->resident->id, '5541999998888', 'oi');
        $job = new SendOccurrenceNotification('condo-inst', $message, $this->occurrence->id, []);
        $this->whatsapp->failNext(1, new RequestException(new Response(new GuzzleHttp\Psr7\Response(400))));

        // The real queue calls failed() after fail(); do the same here.
        $job->withFakeQueueInteractions()->handle($this->whatsapp);
        $job->assertFailed();
        $job->failed(new RuntimeException('bad number'));

        expect(notificationEvents($this->occurrence))->toHaveCount(1)
            ->and(notificationEvents($this->occurrence)[0]->type)->toBe(OccurrenceEventType::NOTIFICATION_FAILED);
    });

    test('a retry after a delivered message does not record it twice', function () {
        $message = OutgoingMessage::logged($this->condo->id, $this->resident->id, '5541999998888', 'oi');
        $job = new SendOccurrenceNotification('condo-inst', $message, $this->occurrence->id, []);

        $job->handle($this->whatsapp);
        $job->handle($this->whatsapp);

        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->occurrence->events()->where('type', 'notification_sent')->count())->toBe(1);
    });
});
