<?php

use App\Enums\ReservationStatus;
use App\Exceptions\ApiErrorCode;
use App\Exceptions\CodedUnprocessableEntityHttpException;
use App\Http\Enums\EnumRoleUser;
use App\Http\Services\OccurrenceService;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Services\Reservations\BookingRuleViolation;
use App\Services\Reservations\ReservationLifecycleService;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/*
| #72: every JSON 4xx carries a stable `code`, for the panel to translate
| without reading the English `message`. message and errors stay as they
| were.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->syndic = User::factory()->create();
    $this->client = actingAsSyndic($this->condo, $this->syndic);
});

describe('specific codes', function () {
    it('codes an invalid status transition of an occurrence, keeping the message', function () {
        $occurrence = Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'status' => 'closed']);

        $this->client->patchJson("/api/v1/occurrences/{$occurrence->id}", ['status' => 'in_progress', 'notify_resident' => false])
            ->assertUnprocessable()
            ->assertJsonPath('code', ApiErrorCode::INVALID_STATUS_TRANSITION)
            ->assertJsonPath('message', 'Invalid status transition from "closed" to "in_progress".');
    });

    it('codes a public reply to a closed occurrence', function () {
        $occurrence = Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'status' => 'closed']);

        $this->client->postJson("/api/v1/occurrences/{$occurrence->id}/events", ['type' => 'public_reply', 'body' => 'Mais uma coisa.'])
            ->assertUnprocessable()
            ->assertJsonPath('code', ApiErrorCode::OCCURRENCE_CLOSED)
            ->assertJsonPath('message', 'The occurrence is closed and no longer accepts public replies.');
    });

    it('codes information from the resident on a closed occurrence', function () {
        $occurrence = Occurrence::factory()->create(['condominium_id' => $this->condo->id, 'status' => 'closed']);

        try {
            app(OccurrenceService::class)->addResidentInfo($occurrence, 'Mais uma coisa.');
            $this->fail('Accepted information on a closed occurrence.');
        } catch (UnprocessableEntityHttpException $e) {
            expect($e)->toBeInstanceOf(CodedUnprocessableEntityHttpException::class)
                ->and($e->errorCode())->toBe(ApiErrorCode::OCCURRENCE_CLOSED);
        }
    });

    it('codes an invalid status transition of a reservation', function () {
        $reservation = Reservation::factory()->create(['condominium_id' => $this->condo->id, 'status' => 'canceled']);

        $this->client->patchJson("/api/v1/reservations/{$reservation->id}", ['status' => 'confirmed'])
            ->assertUnprocessable()
            ->assertJsonPath('code', ApiErrorCode::INVALID_STATUS_TRANSITION);
    });

    it('keeps the coded exceptions catchable as before', function () {
        $reservation = Reservation::factory()->create(['condominium_id' => $this->condo->id, 'status' => 'pending']);

        try {
            app(ReservationLifecycleService::class)->transition($reservation, ReservationStatus::DENIED);
            $this->fail('Denied without a reason.');
        } catch (UnprocessableEntityHttpException $e) {
            expect($e)->toBeInstanceOf(CodedUnprocessableEntityHttpException::class)
                ->and($e->errorCode())->toBe(ApiErrorCode::DENIAL_REASON_REQUIRED);
        }
    });

    it('codes the condominium checks of the panel routes', function () {
        actingAsJwt($this->syndic)->withoutHeader('X-Condo-Id')->getJson('/api/v1/blocks')
            ->assertNotFound()
            ->assertJsonPath('code', ApiErrorCode::CONDOMINIUM_HEADER_INVALID);

        actingAsJwt($this->syndic, ['X-Condo-Id' => 'not-a-uuid'])->getJson('/api/v1/blocks')
            ->assertNotFound()
            ->assertJsonPath('code', ApiErrorCode::CONDOMINIUM_HEADER_INVALID);

        actingAsJwt($this->syndic, ['X-Condo-Id' => (string) Str::uuid()])->getJson('/api/v1/blocks')
            ->assertForbidden()
            ->assertJsonPath('code', ApiErrorCode::MEMBERSHIP_INVALID)
            ->assertJsonPath('message', 'Invalid membership.');
    });

    it('codes a role that does not reach the panel', function () {
        $resident = User::factory()->create();
        Membership::factory()->role(EnumRoleUser::RESIDENT)->create(['user_id' => $resident->id, 'condominium_id' => $this->condo->id]);

        actingAsJwt($resident, ['X-Condo-Id' => $this->condo->id])->getJson('/api/v1/blocks')
            ->assertForbidden()
            ->assertJsonPath('code', ApiErrorCode::ROLE_INSUFFICIENT);
    });
});

describe('booking rules', function () {
    it('keeps the code of a broken reservation rule', function () {
        $area = CommonArea::factory()->inactive()->create(['condominium_id' => $this->condo->id]);
        $unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);

        $this->client->postJson('/api/v1/reservations', [
            'common_area_id' => $area->id,
            'unit_id' => $unit->id,
            'start_time' => now()->addDays(3)->setTime(18, 0)->toIso8601String(),
            'end_time' => now()->addDays(3)->setTime(23, 0)->toIso8601String(),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', BookingRuleViolation::AREA_INACTIVE)
            ->assertJsonValidationErrors('start_time');
    });
});

describe('generic codes', function () {
    it('codes a validation error, keeping message and errors', function () {
        $this->client->postJson('/api/v1/blocks', [])
            ->assertUnprocessable()
            ->assertJsonPath('code', ApiErrorCode::VALIDATION_FAILED)
            ->assertJsonStructure(['status_code', 'message', 'errors', 'code']);
    });

    it('codes a request without a token', function () {
        $this->withHeaders(['Authorization' => ''])->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', ApiErrorCode::UNAUTHENTICATED)
            ->assertJsonPath('message', 'Unauthenticated.');
    });

    it('codes a record that does not exist', function () {
        $this->client->getJson('/api/v1/blocks/'.Str::uuid())
            ->assertNotFound()
            ->assertJsonPath('code', ApiErrorCode::NOT_FOUND);
    });

    it('codes a generic access denial of a service', function () {
        // A company admin reaches the panel, but only the syndic writes.
        $admin = User::factory()->create();
        Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create(['user_id' => $admin->id, 'condominium_id' => $this->condo->id]);

        actingAsJwt($admin, ['X-Condo-Id' => $this->condo->id])->postJson('/api/v1/blocks', ['name' => 'Bloco Z'])
            ->assertForbidden()
            ->assertJsonPath('code', ApiErrorCode::FORBIDDEN)
            ->assertJsonPath('message', 'Access denied for this action.');
    });

    it('codes a method the route does not accept', function () {
        $this->client->deleteJson('/api/v1/reservations')
            ->assertStatus(405)
            ->assertJsonPath('code', ApiErrorCode::METHOD_NOT_ALLOWED);
    });

    it('codes a throttled request', function () {
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/login', ['email' => 'ninguem@example.com', 'password' => 'wrong-password']);
        }

        $this->postJson('/api/v1/login', ['email' => 'ninguem@example.com', 'password' => 'wrong-password'])
            ->assertTooManyRequests()
            ->assertJsonPath('code', ApiErrorCode::TOO_MANY_REQUESTS);
    });

    it('codes a webhook call without the secret', function () {
        $this->postJson('/api/v1/whatsapp/webhook/unknown', [])
            ->assertUnauthorized()
            ->assertJsonPath('code', ApiErrorCode::UNAUTHENTICATED);
    });
});
