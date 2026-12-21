<?php

use App\Enums\AnnouncementRecipientStatus;
use App\Http\Enums\EnumRoleUser;
use App\Http\Services\OccurrenceService;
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
use App\Models\WhatsappInstance;
use App\Notifications\PanelNotification;
use App\Services\Announcements\AnnouncementSender;
use App\Services\Reservations\ReservationLifecycleService;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Cache;

/*
| FRONTEND#58: the bell of the panel. Notifications per user (Laravel's
| database notifications, with the condominium in its own column), written
| from the events that already exist: new occurrence, resident's reply,
| reservation asked, completed or canceled, announcement sent. Every active
| syndic and company admin of the condominium gets one, but the person who
| did it. Listing (paginated, unread only), unread count, mark one and mark
| all as read, scoped to the user and to X-Condo-Id.
*/

const NOTIF_SP = 'America/Sao_Paulo';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', NOTIF_SP));
    $this->condo = Condominium::factory()->create(['timezone' => NOTIF_SP]);
    $this->syndic = User::factory()->create(['full_name' => 'Marina Síndica']);
    $this->client = actingAsSyndic($this->condo, $this->syndic);
    $this->block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->block->id, 'number' => '101']);
    $this->resident = User::factory()->create(['full_name' => 'Ana Ribeiro']);
    Membership::factory()->resident()->create([
        'user_id' => $this->resident->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->area = CommonArea::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Salão de Festas']);
});

function notifOccurrence(array $attributes = []): Occurrence
{
    return Occurrence::factory()->create([
        'condominium_id' => test()->condo->id,
        'unit_id' => test()->unit->id,
        'user_id' => test()->resident->id,
        'description' => 'Vazamento na garagem, perto da vaga 14.',
        'status' => 'open',
        ...$attributes,
    ]);
}

function notifReservation(string $status = 'pending', array $attributes = []): Reservation
{
    return Reservation::factory()->status($status)->create([
        'condominium_id' => test()->condo->id,
        'common_area_id' => test()->area->id,
        'unit_id' => test()->unit->id,
        'user_id' => test()->resident->id,
        'start_time' => CarbonImmutable::parse('2027-01-02 11:00', NOTIF_SP),
        'end_time' => CarbonImmutable::parse('2027-01-02 16:00', NOTIF_SP),
        ...$attributes,
    ]);
}

/** @return \Illuminate\Support\Collection<int, DatabaseNotification> */
function notifOf(User $user)
{
    return DatabaseNotification::query()->where('notifiable_id', $user->id)->orderBy('created_at')->orderBy('id')->get();
}

describe('what is notified', function () {
    test('a new occurrence goes to every active manager of the condominium, but not to residents or other condominiums', function () {
        $admin = User::factory()->create();
        Membership::factory()->role(EnumRoleUser::COMPANY_ADMIN)->create(['user_id' => $admin->id, 'condominium_id' => $this->condo->id]);
        $inactive = User::factory()->create();
        Membership::factory()->syndic()->inactive()->create(['user_id' => $inactive->id, 'condominium_id' => $this->condo->id]);
        $otherSyndic = User::factory()->create();
        Membership::factory()->syndic()->create(['user_id' => $otherSyndic->id, 'condominium_id' => Condominium::factory()->create()->id]);

        $occurrence = notifOccurrence();

        $notification = notifOf($this->syndic)->sole();
        expect($notification->type)->toBe(PanelNotification::OCCURRENCE_CREATED)
            ->and($notification->condominium_id)->toBe($this->condo->id)
            ->and($notification->read_at)->toBeNull()
            ->and($notification->data)->toMatchArray([
                'kind' => PanelNotification::OCCURRENCE_CREATED,
                'title' => "Nova ocorrência {$occurrence->protocol}",
                'body' => 'Ana Ribeiro · Bloco A - 101: Vazamento na garagem, perto da vaga 14.',
                'subject' => ['type' => 'occurrence', 'id' => $occurrence->id, 'protocol' => $occurrence->protocol],
            ]);

        expect(notifOf($admin))->toHaveCount(1)
            ->and(notifOf($inactive))->toBeEmpty()
            ->and(notifOf($otherSyndic))->toBeEmpty()
            ->and(notifOf($this->resident))->toBeEmpty();
    });

    test('the resident adding information is a reply; the syndic\'s own reply and notes are not notified', function () {
        $occurrence = notifOccurrence();
        $service = app(OccurrenceService::class);

        $service->addResidentInfo($occurrence, "O elevador parou de novo hoje cedo,\ncom duas pessoas dentro.");
        $this->client->postJson("/api/v1/occurrences/{$occurrence->id}/events", [
            'type' => 'internal_note',
            'body' => 'Chamar a manutenção.',
        ])->assertCreated();

        $notifications = notifOf($this->syndic);
        expect($notifications->pluck('type')->all())->toBe([PanelNotification::OCCURRENCE_CREATED, PanelNotification::OCCURRENCE_RESIDENT_REPLIED]);

        $reply = $notifications->firstWhere('type', PanelNotification::OCCURRENCE_RESIDENT_REPLIED);
        expect($reply->data['title'])->toBe("Ana Ribeiro respondeu {$occurrence->protocol}")
            ->and($reply->data['body'])->toBe('“O elevador parou de novo hoje cedo, com duas pessoas dentro.”');
    });

    test('a reservation waiting for approval is notified, one confirmed at once or a block is not', function () {
        $reservation = notifReservation();
        notifReservation('confirmed', ['start_time' => CarbonImmutable::parse('2027-01-03 11:00', NOTIF_SP), 'end_time' => CarbonImmutable::parse('2027-01-03 16:00', NOTIF_SP)]);
        notifReservation('blocked', ['user_id' => null, 'unit_id' => null, 'start_time' => CarbonImmutable::parse('2027-01-04 11:00', NOTIF_SP), 'end_time' => CarbonImmutable::parse('2027-01-04 16:00', NOTIF_SP)]);

        $notification = notifOf($this->syndic)->sole();
        expect($notification->type)->toBe(PanelNotification::RESERVATION_REQUESTED)
            ->and($notification->data['title'])->toBe('Reserva pedida: Salão de Festas')
            ->and($notification->data['body'])->toBe('Ana Ribeiro pediu 02/01, das 11:00 às 16:00.')
            ->and($notification->data['subject'])->toEqual(['type' => 'reservation', 'id' => $reservation->id, 'protocol' => $reservation->protocol]);
    });

    test('completed and canceled by the resident are notified; the syndic\'s own decision is not', function () {
        $lifecycle = app(ReservationLifecycleService::class);

        $toCancel = notifReservation();
        $lifecycle->cancelByResident($toCancel, $this->resident);

        $finished = notifReservation('confirmed', [
            'start_time' => CarbonImmutable::parse('2026-12-18 11:00', NOTIF_SP),
            'end_time' => CarbonImmutable::parse('2026-12-18 16:00', NOTIF_SP),
        ]);
        $lifecycle->completeFinished();

        $toDeny = notifReservation('pending', ['start_time' => CarbonImmutable::parse('2027-01-05 11:00', NOTIF_SP), 'end_time' => CarbonImmutable::parse('2027-01-05 16:00', NOTIF_SP)]);
        $this->client->patchJson("/api/v1/reservations/{$toDeny->id}", ['status' => 'denied', 'reason' => 'Manutenção'])->assertOk();

        $kinds = notifOf($this->syndic)->pluck('type')->all();
        expect($kinds)->toBe([
            PanelNotification::RESERVATION_REQUESTED,
            PanelNotification::RESERVATION_CANCELED,
            PanelNotification::RESERVATION_COMPLETED,
            PanelNotification::RESERVATION_REQUESTED,
        ]);

        $byType = notifOf($this->syndic)->keyBy('type');
        expect($byType[PanelNotification::RESERVATION_CANCELED]->data['body'])->toBe('Ana Ribeiro cancelou Salão de Festas, 02/01, das 11:00 às 16:00.')
            ->and($byType[PanelNotification::RESERVATION_COMPLETED]->data['title'])->toBe("Reserva {$finished->protocol} concluída")
            ->and($byType[PanelNotification::RESERVATION_COMPLETED]->data['body'])->toBe('Salão de Festas · Ana Ribeiro · Bloco A - 101.');
    });

    test('an announcement is notified once its sending is over, with how many it reached', function () {
        fakeWhatsApp();
        WhatsappInstance::create([
            'condominium_id' => $this->condo->id,
            'instance_id' => 'condo-inst',
            'instance_token' => 'token',
            'status' => 'connected',
        ]);
        $this->resident->update(['phone_number' => '+5541977770001']);
        // Asked not to get announcements: skipped, counts as not reached.
        $optedOut = User::factory()->create();
        Membership::factory()->resident()->create([
            'user_id' => $optedOut->id,
            'condominium_id' => $this->condo->id,
            'unit_id' => $this->unit->id,
            'announcements_opted_out_at' => now(),
        ]);

        $announcement = Announcement::factory()->create(['condominium_id' => $this->condo->id, 'title' => 'Limpeza da caixa d’água', 'author_id' => $this->syndic->id]);
        AnnouncementRecipient::create(['announcement_id' => $announcement->id, 'user_id' => $this->resident->id]);
        AnnouncementRecipient::create(['announcement_id' => $announcement->id, 'user_id' => $optedOut->id]);

        $sender = app(AnnouncementSender::class);
        $sender->sendNext($this->condo->id);
        // Not over yet: nothing in the bell.
        expect(notifOf($this->syndic))->toBeEmpty();
        $this->travel(1)->minutes();
        $sender->sendNext($this->condo->id);

        expect(AnnouncementRecipient::where('status', AnnouncementRecipientStatus::PENDING->value)->count())->toBe(0);

        $notification = notifOf($this->syndic)->sole();
        expect($notification->type)->toBe(PanelNotification::ANNOUNCEMENT_SENT)
            ->and($notification->data['title'])->toBe('Comunicado entregue')
            ->and($notification->data['body'])->toBe('“Limpeza da caixa d’água” chegou a 1 de 2 moradores. 1 não recebeu.')
            ->and($notification->data['extra'])->toEqual(['sent' => 1, 'total' => 2])
            ->and($notification->data['subject'])->toEqual(['type' => 'announcement', 'id' => $announcement->id]);
    });
});

describe('the bell endpoints', function () {
    test('list newest first, with the unread count, only the user\'s of this condominium', function () {
        $first = notifOccurrence();
        $this->travel(1)->minutes();
        $second = notifOccurrence(['description' => 'Lâmpada queimada no hall.']);

        // Another manager's and another condominium's are not listed.
        $colleague = User::factory()->create();
        Membership::factory()->syndic()->create(['user_id' => $colleague->id, 'condominium_id' => $this->condo->id]);
        $other = Condominium::factory()->create();
        Membership::factory()->syndic()->create(['user_id' => $this->syndic->id, 'condominium_id' => $other->id]);
        Occurrence::factory()->create(['condominium_id' => $other->id]);

        $this->client->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread', 2)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.subject.id', $second->id)
            ->assertJsonPath('data.0.kind', PanelNotification::OCCURRENCE_CREATED)
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.1.subject.id', $first->id);

        $this->client->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread', 2);
    });

    test('notifications born in the same second are listed in the order they happened', function () {
        // The clock is frozen: every created_at is the same, so only the id
        // (UUID v7, time-ordered) can tell which came last.
        $occurrences = collect(range(1, 5))->map(fn (int $i) => notifOccurrence(['description' => "Ocorrência número {$i}."]));

        $listed = collect($this->client->getJson('/api/v1/notifications')->assertOk()->json('data'))->pluck('subject.id')->all();

        expect($listed)->toBe($occurrences->reverse()->pluck('id')->values()->all());
    });

    test('mark one as read, filter the unread ones, and mark all', function () {
        notifOccurrence();
        $this->travel(1)->minutes();
        notifOccurrence(['description' => 'Portão travado.']);
        [$newest, $oldest] = [notifOf($this->syndic)->last(), notifOf($this->syndic)->first()];

        $this->client->patchJson("/api/v1/notifications/{$newest->id}/read")
            ->assertOk()
            ->assertJsonPath('data.id', $newest->id)
            ->assertJsonPath('data.read_at', now()->toJSON());

        $this->client->getJson('/api/v1/notifications?unread=1')
            ->assertOk()
            ->assertJsonPath('unread', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $oldest->id);

        $this->client->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.marked', 1)
            ->assertJsonPath('data.unread', 0);

        $this->client->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 0);
        expect(notifOf($this->syndic)->whereNull('read_at'))->toBeEmpty();
    });

    test('someone else\'s notification, or another condominium\'s, answers 404 and stays unread', function () {
        $colleague = User::factory()->create();
        Membership::factory()->syndic()->create(['user_id' => $colleague->id, 'condominium_id' => $this->condo->id]);
        notifOccurrence();
        $theirs = notifOf($colleague)->sole();

        $other = Condominium::factory()->create();
        Membership::factory()->syndic()->create(['user_id' => $this->syndic->id, 'condominium_id' => $other->id]);
        Occurrence::factory()->create(['condominium_id' => $other->id]);
        $otherCondo = DatabaseNotification::where('condominium_id', $other->id)->where('notifiable_id', $this->syndic->id)->sole();

        $this->client->patchJson("/api/v1/notifications/{$theirs->id}/read")->assertNotFound();
        $this->client->patchJson("/api/v1/notifications/{$otherCondo->id}/read")->assertNotFound();
        $this->client->patchJson('/api/v1/notifications/not-a-uuid/read')->assertNotFound();
        // Mark all is per condominium too.
        $this->client->postJson('/api/v1/notifications/read-all')->assertJsonPath('data.marked', 1);

        expect($theirs->fresh()->read_at)->toBeNull()
            ->and($otherCondo->fresh()->read_at)->toBeNull();
    });

    test('residents cannot reach the bell', function () {
        actingAsJwt($this->resident, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/notifications')
            ->assertForbidden();
    });

    test('the summary carries the user\'s unread count, never cached', function () {
        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.notifications.unread', 0);

        notifOccurrence();

        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.notifications.unread', 1);
    });
});

describe('the menu counters drop after the syndic acts', function () {
    test('deciding a reservation or answering an occurrence drops the cached summary', function (string $store) {
        // The database store (the .env of development) does not create a
        // missing key on increment: the version must move there too.
        config(['cache.default' => $store]);
        Cache::store($store)->flush();

        $reservation = notifReservation();
        $occurrence = notifOccurrence();

        $this->client->getJson('/api/v1/dashboard/summary')
            ->assertJsonPath('data.pending.reservations.total', 1)
            ->assertJsonPath('data.pending.occurrences.total', 1);

        $this->client->patchJson("/api/v1/reservations/{$reservation->id}", ['status' => 'confirmed'])->assertOk();
        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.pending.reservations.total', 0);

        // Answered without the WhatsApp notice: counts at once (#95).
        $this->client->postJson("/api/v1/occurrences/{$occurrence->id}/events", [
            'type' => 'public_reply',
            'body' => 'Já chamamos o encanador.',
            'notify_resident' => false,
        ])->assertCreated();
        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.pending.occurrences.total', 0);
    })->with(['array', 'database']);

    test('what comes from the bot still waits for the cache', function () {
        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.pending.occurrences.total', 0);
        notifOccurrence();
        $this->client->getJson('/api/v1/dashboard/summary')->assertJsonPath('data.pending.occurrences.total', 0);
    });
});
