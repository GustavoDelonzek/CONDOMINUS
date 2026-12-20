<?php

use App\Enums\OccurrenceCloseReason;
use App\Enums\OccurrenceEventType;
use App\Enums\OccurrenceStatus;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\User;

/*
| #74: closing an occurrence without working on it (open -> resolved,
| open -> closed, in_progress -> closed) needs a reason, recorded in the
| status_changed event. The normal path needs none.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->syndic = User::factory()->create();
    Membership::factory()->syndic()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
    ]);
    $this->occurrence = Occurrence::factory()->create(['condominium_id' => $this->condo->id]);
});

function closeOccurrence(array $payload, ?string $status = null): Illuminate\Testing\TestResponse
{
    if ($status !== null) {
        test()->occurrence->forceFill(['status' => $status])->save();
    }

    return actingAsJwt(test()->syndic, ['X-Condo-Id' => test()->condo->id])
        ->patchJson('/api/v1/occurrences/'.test()->occurrence->id, ['notify_resident' => false, ...$payload]);
}

function lastStatusEvent(): ?App\Models\OccurrenceEvent
{
    return test()->occurrence->events()->where('type', OccurrenceEventType::STATUS_CHANGED)->get()->last();
}

test('which transitions need a reason', function (OccurrenceStatus $from, array $to) {
    expect($from->transitionsRequiringReason())->toBe($to);
})->with([
    'open' => [OccurrenceStatus::OPEN, [OccurrenceStatus::RESOLVED, OccurrenceStatus::CLOSED]],
    'in progress' => [OccurrenceStatus::IN_PROGRESS, [OccurrenceStatus::CLOSED]],
    'resolved' => [OccurrenceStatus::RESOLVED, []],
    'closed' => [OccurrenceStatus::CLOSED, []],
]);

test('a direct close without a reason is refused and changes nothing', function (string $from, string $to) {
    closeOccurrence(['status' => $to], $from)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('close_reason');

    expect($this->occurrence->fresh())
        ->status->toBe($from)
        ->resolved_at->toBeNull()
        ->closed_at->toBeNull()
        ->and(lastStatusEvent())->toBeNull();
})->with([
    'open -> resolved' => ['open', 'resolved'],
    'open -> closed' => ['open', 'closed'],
    'in_progress -> closed' => ['in_progress', 'closed'],
]);

test('an unknown reason is refused', function () {
    closeOccurrence(['status' => 'closed', 'close_reason' => 'spam'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('close_reason');

    expect($this->occurrence->fresh()->status)->toBe('open');
});

test('a direct close records the reason in the timeline', function (string $from, string $to) {
    closeOccurrence(['status' => $to, 'close_reason' => 'duplicate', 'close_reason_note' => '  Mesma da OC-1. '], $from)
        ->assertOk()
        ->assertJsonPath('data.status', $to);

    expect(lastStatusEvent()->payload)->toEqual([
        'from' => $from,
        'to' => $to,
        'reopened' => false,
        'reason' => 'duplicate',
        'reason_note' => 'Mesma da OC-1.',
    ]);
})->with([
    'open -> resolved' => ['open', 'resolved'],
    'open -> closed' => ['open', 'closed'],
    'in_progress -> closed' => ['in_progress', 'closed'],
]);

test('the note is optional for a listed reason', function () {
    closeOccurrence(['status' => 'closed', 'close_reason' => 'unfounded'])->assertOk();

    expect(lastStatusEvent()->payload)->toEqual(['from' => 'open', 'to' => 'closed', 'reopened' => false, 'reason' => 'unfounded']);
});

test('"other" needs a note', function (array $payload) {
    closeOccurrence(['status' => 'closed', 'close_reason' => 'other', ...$payload])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('close_reason_note');

    expect($this->occurrence->fresh()->status)->toBe('open');
})->with([
    'missing' => [[]],
    'blank' => [['close_reason_note' => '   ']],
]);

test('"other" with a note is recorded', function () {
    closeOccurrence(['status' => 'closed', 'close_reason' => 'other', 'close_reason_note' => 'Morador mudou-se.'])->assertOk();

    expect(lastStatusEvent()->payload)
        ->toMatchArray(['reason' => 'other', 'reason_note' => 'Morador mudou-se.']);
});

test('the normal path needs no reason', function () {
    closeOccurrence(['status' => 'in_progress'])->assertOk();
    closeOccurrence(['status' => 'resolved'])->assertOk();
    closeOccurrence(['status' => 'closed'])->assertOk();

    expect($this->occurrence->fresh()->status)->toBe('closed')
        ->and($this->occurrence->events()->where('type', OccurrenceEventType::STATUS_CHANGED)->get()
            ->every(fn ($event) => ! array_key_exists('reason', $event->payload)))->toBeTrue();
});

test('a reason sent on a transition that needs none is not recorded', function () {
    closeOccurrence(['status' => 'in_progress', 'close_reason' => 'duplicate'])->assertOk();

    expect(lastStatusEvent()->payload)->toEqual(['from' => 'open', 'to' => 'in_progress', 'reopened' => false]);
});

test('"other" without a note is ignored on a transition that needs no reason', function () {
    closeOccurrence(['status' => 'in_progress', 'close_reason' => 'other'])->assertOk();

    expect(lastStatusEvent()->payload)->toEqual(['from' => 'open', 'to' => 'in_progress', 'reopened' => false]);
});

test('the occurrence exposes which transitions need a reason', function () {
    closeOccurrence(['status' => 'in_progress'])
        ->assertOk()
        ->assertJsonPath('data.allowed_transitions', ['resolved', 'closed'])
        ->assertJsonPath('data.transitions_requiring_reason', ['closed']);

    actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/occurrences')
        ->assertOk()
        ->assertJsonPath('data.0.transitions_requiring_reason', ['closed'])
        ->assertJsonPath('meta.close_reasons', OccurrenceCloseReason::options())
        ->assertJsonPath('meta.close_reasons.3', ['value' => 'other', 'label' => 'Outro', 'requires_note' => true]);
});

test('the timeline shows the reason to the panel', function () {
    closeOccurrence(['status' => 'closed', 'close_reason' => 'resolved_elsewhere']);

    actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
        ->getJson("/api/v1/occurrences/{$this->occurrence->id}/events")
        ->assertOk()
        ->assertJsonPath('data.1.payload.reason', 'resolved_elsewhere');
});
