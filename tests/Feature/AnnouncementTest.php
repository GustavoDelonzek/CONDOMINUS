<?php

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Enums\AnnouncementRecipientStatus;
use App\Enums\MessageStatus;
use App\Exceptions\ApiErrorCode;
use App\Http\Enums\EnumRoleUser;
use App\Jobs\SendAnnouncements;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\Block;
use App\Models\BotConversation;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Announcements\AnnouncementConfirmation;
use App\Services\Announcements\AnnouncementSender;
use App\Services\Occurrences\OccurrenceRating;
use App\Services\Telemetry\TelemetryExport;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Announcements of the syndic on WhatsApp (#17)
|--------------------------------------------------------------------------
| Created in the panel for everyone or one block, sent one person at a
| time (20 to 45 s apart, 08:00-20:00, daily limit). "1" confirms the
| reading, "SAIR" (right after) or "PARAR" (any time) stops the
| announcements. Fictitious numbers only.
*/

const ANN_SP = 'America/Sao_Paulo';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', ANN_SP));
    $this->whatsapp = fakeWhatsApp();
    $this->condo = Condominium::factory()->create(['timezone' => ANN_SP]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);
    $this->blockA = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->blockB = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco B']);
    $this->syndic = User::factory()->create(['full_name' => 'Síndica Teste', 'phone_number' => '+5541977770000']);
    Membership::factory()->syndic()->create(['user_id' => $this->syndic->id, 'condominium_id' => $this->condo->id]);
});

function annResident(string $phone, ?Block $block = null, array $membership = [], array $user = []): User
{
    $block ??= test()->blockA;
    $person = User::factory()->create(['phone_number' => $phone, 'wa_jid' => null, ...$user]);
    Membership::factory()->resident()->create([
        'user_id' => $person->id,
        'condominium_id' => test()->condo->id,
        'unit_id' => Unit::factory()->create(['condominium_id' => test()->condo->id, 'block_id' => $block->id])->id,
        ...$membership,
    ]);

    return $person;
}

function annCreate(array $payload = [], ?User $as = null): Illuminate\Testing\TestResponse
{
    return actingAsJwt($as ?? test()->syndic, ['X-Condo-Id' => test()->condo->id])
        ->postJson('/api/v1/announcements', [
            'title' => 'Falta de água',
            'body' => 'Amanhã, das 8h às 12h, para limpeza da caixa.',
            'audience' => 'all',
            ...$payload,
        ]);
}

/**
 * One step of the sending chain, as the worker runs it: the unique lock
 * is released first (ShouldBeUniqueUntilProcessing).
 */
function annStep(?Condominium $condo = null): void
{
    $job = new SendAnnouncements(($condo ?? test()->condo)->id);
    (new UniqueLock(app(CacheRepository::class)))->release($job);
    $job->handle(app(AnnouncementSender::class));
}

function annText(bool $asks = true): string
{
    $text = "*Comunicado do condomínio*\n*Falta de água*\nAmanhã, das 8h às 12h, para limpeza da caixa.\n";

    return $text.($asks ? "\nResponda 1 para confirmar a leitura." : '')
        ."\nPara não receber mais comunicados, envie PARAR.";
}

describe('creating an announcement', function () {
    test('picks the active residents once each, skips the porter, the author and the other condominium', function () {
        Queue::fake([SendAnnouncements::class]);

        $ana = annResident('+5541977770001', user: ['full_name' => 'Ana']);
        // Two units: one message.
        Membership::factory()->resident()->create([
            'user_id' => $ana->id,
            'condominium_id' => $this->condo->id,
            'unit_id' => Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->blockB->id])->id,
        ]);
        $owner = annResident('+5541977770002', $this->blockB, ['role' => EnumRoleUser::LANDLORD->value]);
        annResident('+5541977770003', membership: ['is_active' => false]);
        annResident('+5541977770004', membership: ['unit_disputed_at' => now()]);
        $porter = User::factory()->create(['phone_number' => '+5541977770005']);
        Membership::factory()->role(EnumRoleUser::PORTER)->create(['user_id' => $porter->id, 'condominium_id' => $this->condo->id]);
        // The syndic is also a resident: not written to by their own announcement.
        Membership::factory()->resident()->create([
            'user_id' => $this->syndic->id,
            'condominium_id' => $this->condo->id,
            'unit_id' => Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->blockA->id])->id,
        ]);
        $other = Condominium::factory()->create();
        Membership::factory()->resident()->create([
            'user_id' => User::factory()->create(['phone_number' => '+5541977770006'])->id,
            'condominium_id' => $other->id,
            'unit_id' => Unit::factory()->create(['condominium_id' => $other->id])->id,
        ]);

        $response = annCreate()->assertCreated()
            ->assertJsonPath('data.title', 'Falta de água')
            ->assertJsonPath('data.audience', 'all')
            ->assertJsonPath('data.block', null)
            ->assertJsonPath('data.author.full_name', 'Síndica Teste')
            ->assertJsonPath('data.counts', ['total' => 2, 'pending' => 2, 'sent' => 0, 'failed' => 0, 'opted_out' => 0, 'confirmed' => 0]);

        $recipients = collect($response->json('data.recipients'));
        expect($recipients->pluck('user_id')->sort()->values()->all())->toBe(collect([$ana->id, $owner->id])->sort()->values()->all())
            ->and($recipients->firstWhere('user_id', $ana->id))->toMatchArray([
                'full_name' => 'Ana',
                'phone_masked' => '+55 41 9****-0001',
                'status' => 'pending',
                'confirmation_requested' => false,
                'sent_at' => null,
                'confirmed_at' => null,
            ])
            ->and($recipients->firstWhere('user_id', $ana->id)['units'])->toHaveCount(2)
            ->and($response->getContent())->not->toContain('977770001');

        Queue::assertPushedOn('notifications', SendAnnouncements::class, fn ($job) => $job->condominiumId === $this->condo->id);
    });

    test('for one block, only its residents', function () {
        Queue::fake([SendAnnouncements::class]);
        $a = annResident('+5541977770001');
        annResident('+5541977770002', $this->blockB);

        annCreate(['audience' => 'block', 'block_id' => $this->blockA->id])->assertCreated()
            ->assertJsonPath('data.block', ['id' => $this->blockA->id, 'name' => 'Bloco A'])
            ->assertJsonPath('data.counts.total', 1)
            ->assertJsonPath('data.recipients.0.user_id', $a->id);
    });

    test('validates the fields and the block of the condominium', function () {
        annResident('+5541977770001');
        $foreign = Block::factory()->create(['condominium_id' => Condominium::factory()->create()->id]);

        annCreate(['title' => '', 'body' => str_repeat('a', 2001), 'audience' => 'unit'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'body', 'audience']);
        // One line in the title: it goes in bold at the top of the message.
        annCreate(['title' => "Falta\nde água"])->assertUnprocessable()->assertJsonValidationErrors(['title']);
        annCreate(['title' => 'Falta *urgente*'])->assertUnprocessable()->assertJsonValidationErrors(['title']);
        annCreate(['audience' => 'block'])->assertUnprocessable()->assertJsonValidationErrors(['block_id']);
        annCreate(['audience' => 'block', 'block_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors(['block_id']);

        expect(Announcement::count())->toBe(0);
    });

    test('a block id with audience all is ignored', function () {
        Queue::fake([SendAnnouncements::class]);
        annResident('+5541977770001');
        annResident('+5541977770002', $this->blockB);

        annCreate(['block_id' => $this->blockA->id])->assertCreated()
            ->assertJsonPath('data.block', null)
            ->assertJsonPath('data.counts.total', 2);
    });

    test('nobody to send it to is a 422 and creates nothing', function () {
        annResident('+5541977770001', $this->blockB);

        annCreate(['audience' => 'block', 'block_id' => $this->blockA->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', ApiErrorCode::ANNOUNCEMENT_NO_RECIPIENTS)
            ->assertJsonPath('message', 'Nenhum morador ativo com telefone para receber este comunicado.');

        expect(Announcement::count())->toBe(0);
    });

    test('at most 5 a day per condominium, in its zone', function () {
        Queue::fake([SendAnnouncements::class]);
        annResident('+5541977770001');

        foreach (range(1, 5) as $i) {
            annCreate(['title' => "Aviso {$i}"])->assertCreated();
        }

        annCreate()->assertUnprocessable()
            ->assertJsonPath('code', ApiErrorCode::ANNOUNCEMENT_DAILY_LIMIT)
            ->assertJsonPath('message', 'Limite de 5 comunicados por dia atingido. Tente novamente amanhã.');
        expect(Announcement::count())->toBe(5);

        // 00:30 of the next day in São Paulo (03:30 UTC): a new day.
        $this->travelTo(CarbonImmutable::parse('2026-12-20 00:30', ANN_SP));
        annCreate()->assertCreated();
    });

    test('a person who left the announcements is listed as opted out', function () {
        Queue::fake([SendAnnouncements::class]);
        $out = annResident('+5541977770001', membership: ['announcements_opted_out_at' => now()]);
        annResident('+5541977770002');

        $response = annCreate()->assertCreated()
            ->assertJsonPath('data.counts.pending', 1)
            ->assertJsonPath('data.counts.opted_out', 1);

        expect(collect($response->json('data.recipients'))->firstWhere('user_id', $out->id)['status'])->toBe('opted_out');
    });

    test('a resident has no access', function () {
        annCreate(as: annResident('+5541977770001'))->assertForbidden();
    });

    test('one sending chain per condominium', function () {
        Queue::fake([SendAnnouncements::class]);
        annResident('+5541977770001');

        annCreate(['title' => 'Um'])->assertCreated();
        annCreate(['title' => 'Dois'])->assertCreated();

        // The second dispatch finds the first still queued and is dropped.
        Queue::assertPushed(SendAnnouncements::class, 1);
    });

    test('another condominium\'s announcement is not found', function () {
        $announcement = Announcement::create([
            'condominium_id' => Condominium::factory()->create()->id,
            'title' => 'Outro',
            'body' => 'Outro',
            'audience' => 'all',
        ]);
        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson("/api/v1/announcements/{$announcement->id}")
            ->assertNotFound();
    });
});

describe('listing', function () {
    test('newest first, paginated, with the counts per status', function () {
        Queue::fake([SendAnnouncements::class]);
        annResident('+5541977770001');
        annResident('+5541977770002');
        annCreate(['title' => 'Primeiro'])->assertCreated();
        $this->travel(1)->minutes();
        $second = annCreate(['title' => 'Segundo'])->json('data.id');

        // One sent and confirmed, one whose message then failed.
        [$r1, $r2] = AnnouncementRecipient::where('announcement_id', $second)->orderBy('id')->get()->all();
        $log = MessageLog::create(['condominium_id' => $this->condo->id, 'user_id' => $r2->user_id, 'phone_number' => '5541977770002', 'direction' => 'outbound', 'status' => MessageStatus::FAILED, 'content' => 'x']);
        $r1->update(['status' => 'sent', 'sent_at' => now(), 'confirmed_at' => now()]);
        $r2->update(['status' => 'sent', 'sent_at' => now(), 'message_log_id' => $log->id]);

        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/announcements?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Segundo')
            ->assertJsonPath('data.0.counts', ['total' => 2, 'pending' => 0, 'sent' => 1, 'failed' => 1, 'opted_out' => 0, 'confirmed' => 1])
            ->assertJsonMissingPath('data.0.recipients')
            ->assertJsonPath('meta.total', 2);

        $detail = actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson("/api/v1/announcements/{$second}")
            ->assertOk();
        $failed = collect($detail->json('data.recipients'))->firstWhere('id', $r2->id);
        expect($failed['status'])->toBe('failed')->and($failed['error'])->toBe('send_failed');
    });

    test('a person removed since keeps the name this condominium gave', function () {
        Queue::fake([SendAnnouncements::class]);
        $gone = annResident('+5541977770001', membership: ['display_name' => 'Ana do 101'], user: ['full_name' => 'Nome de Outro Condomínio']);
        $id = annCreate()->json('data.id');
        Membership::where('user_id', $gone->id)->delete();

        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson("/api/v1/announcements/{$id}")
            ->assertOk()
            ->assertJsonPath('data.recipients.0.full_name', 'Ana do 101')
            ->assertJsonPath('data.recipients.0.units', []);
    });
});

describe('gradual sending', function () {
    beforeEach(function () {
        $this->ana = annResident('+5541977770001', user: ['wa_jid' => '5541977770001@s.whatsapp.net']);
        $this->bia = annResident('+5541977770002');
        Queue::fake([SendAnnouncements::class]);
        annCreate()->assertCreated();
        Queue::fake([SendAnnouncements::class]);
    });

    test('one person per step, then the next step 20 to 45 seconds later', function () {
        annStep();

        $sent = AnnouncementRecipient::where('status', 'sent')->sole();
        $asks = $sent->user_id === $this->ana->id;
        expect($this->whatsapp->sent)->toHaveCount(1)
            ->and($this->whatsapp->lastText())->toBe(annText($asks))
            ->and($this->whatsapp->sent[0]['instance'])->toBe('condo-inst');
        Queue::assertPushed(SendAnnouncements::class, fn ($job) => $job->delay >= 20 && $job->delay <= 45);

        expect($sent->confirmation_requested)->toBe($asks)
            ->and($sent->sent_at)->not->toBeNull()
            ->and(MessageLog::find($sent->message_log_id)->status)->toBe(MessageStatus::SENT);

        // A second step right away (a dispatch while one ran) keeps the gap.
        Queue::fake([SendAnnouncements::class]);
        annStep();
        expect($this->whatsapp->sent)->toHaveCount(1);
        Queue::assertPushed(SendAnnouncements::class, fn ($job) => $job->delay === 20);

        $this->travel(20)->seconds();
        annStep();
        expect($this->whatsapp->sent)->toHaveCount(2)
            ->and(AnnouncementRecipient::where('status', 'pending')->count())->toBe(0)
            ->and(collect($this->whatsapp->sent)->pluck('to')->sort()->values()->all())
            ->toBe(['5541977770001@s.whatsapp.net', '5541977770002'])
            // Bia never wrote to the bot: her answer could not be matched, so nothing is asked.
            ->and(AnnouncementRecipient::where('user_id', $this->ana->id)->value('confirmation_requested'))->toBeTrue()
            ->and(AnnouncementRecipient::where('user_id', $this->bia->id)->value('confirmation_requested'))->toBeFalse();

        // Nothing left: the chain stops.
        Queue::fake([SendAnnouncements::class]);
        annStep();
        Queue::assertNothingPushed();
    });

    test('stops at the daily limit and goes on the next day', function () {
        config(['announcements.daily_messages' => 1]);

        annStep();
        Queue::fake([SendAnnouncements::class]);
        annStep();

        expect($this->whatsapp->sent)->toHaveCount(1);
        Queue::assertNothingPushed();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 08:00', ANN_SP));
        $this->artisan('announcements:send')->assertSuccessful();
        Queue::assertPushed(SendAnnouncements::class, 1);
        annStep();
        expect($this->whatsapp->sent)->toHaveCount(2);
    });

    test('nothing goes out after 20:00 nor before 08:00 in the condominium zone', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 20:01', ANN_SP));
        annStep();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 07:59', ANN_SP));
        annStep();

        expect($this->whatsapp->sent)->toBeEmpty();
        Queue::assertNothingPushed();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 08:00', ANN_SP));
        annStep();
        expect($this->whatsapp->sent)->toHaveCount(1);
    });

    test('without a WhatsApp instance they stay pending', function () {
        WhatsappInstance::query()->delete();

        annStep();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(AnnouncementRecipient::where('status', 'pending')->count())->toBe(2);
    });

    test('a person who left in the meantime is not written to', function () {
        Membership::where('user_id', $this->ana->id)->update(['is_active' => false]);
        Membership::where('user_id', $this->bia->id)->update(['announcements_opted_out_at' => now()]);

        annStep();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(AnnouncementRecipient::where('user_id', $this->ana->id)->value('status'))->toBe(AnnouncementRecipientStatus::FAILED)
            ->and(AnnouncementRecipient::where('user_id', $this->ana->id)->value('error'))->toBe('not_eligible')
            ->and(AnnouncementRecipient::where('user_id', $this->bia->id)->value('status'))->toBe(AnnouncementRecipientStatus::OPTED_OUT);
    });

    test('a person in the middle of a task is written to later', function () {
        Membership::where('user_id', $this->bia->id)->update(['is_active' => false]);
        $task = BotConversation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->ana->id,
            'phone' => '5541977770001',
            'state' => BotState::OCCURRENCE_DESCRIPTION,
            'flow' => BotFlow::OCCURRENCE,
        ]);

        annStep();

        $ana = AnnouncementRecipient::where('user_id', $this->ana->id)->sole();
        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($ana->status)->toBe(AnnouncementRecipientStatus::PENDING)
            ->and($ana->deferred_until->equalTo(now()->addMinutes(5)))->toBeTrue()
            ->and($task->fresh()->isOpen())->toBeTrue();
        Queue::assertPushed(SendAnnouncements::class, fn ($job) => $job->delay === 300);

        // Still busy an hour later: it goes, without asking for the "1".
        $this->travel(61)->minutes();
        $task->forceFill(['expires_at' => now()->addMinutes(30)])->save();
        annStep();

        expect($this->whatsapp->lastText())->toBe(annText(asks: false))
            ->and($ana->fresh()->confirmation_requested)->toBeFalse()
            ->and($task->fresh()->isOpen())->toBeTrue();
    });

    test('the menu shown just now after a task is not taken over', function () {
        Membership::where('user_id', $this->bia->id)->update(['is_active' => false]);
        // As the engine leaves it after "cancelar" or a finished task: no message yet.
        $menu = BotConversation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->ana->id,
            'phone' => '5541977770001',
            'state' => BotState::ANYTHING_ELSE,
        ]);
        $menu->forceFill(['message_count' => 0, 'last_activity_at' => now()])->save();

        annStep();
        expect($this->whatsapp->sent)->toBeEmpty()
            ->and($menu->fresh()->isOpen())->toBeTrue();
    });

    test('someone who has just written in the menu is not taken over', function () {
        Membership::where('user_id', $this->bia->id)->update(['is_active' => false]);
        $menu = BotConversation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->ana->id,
            'phone' => '5541977770001',
            'state' => BotState::MENU,
        ]);
        $menu->forceFill(['message_count' => 1, 'last_activity_at' => now()->subMinutes(2)])->save();

        annStep();
        expect($this->whatsapp->sent)->toBeEmpty();

        // Idle for 5 minutes: the menu gives way.
        $this->travel(5)->minutes();
        annStep();
        expect($this->whatsapp->lastText())->toBe(annText())
            ->and($menu->fresh()->isOpen())->toBeFalse()
            ->and(BotConversation::open()->where('user_id', $this->ana->id)->sole()->state)->toBe(BotState::ANNOUNCEMENT);
    });
});

describe('the answer in the bot', function () {
    beforeEach(function () {
        $this->ana = annResident('+5541977770001', user: ['wa_jid' => '5541977770001@s.whatsapp.net']);
        Queue::fake([SendAnnouncements::class]);
        annCreate()->assertCreated();
        annStep();
        $this->recipient = AnnouncementRecipient::sole();
    });

    test('"1" confirms the reading and is not a task of the evaluation', function () {
        sendFromWhatsApp('5541977770001@s.whatsapp.net', '1', $this->condo, $this->whatsapp);

        expect($this->whatsapp->lastText())->toBe(AnnouncementConfirmation::CONFIRMED)
            ->and($this->recipient->fresh()->confirmed_at)->not->toBeNull();

        // Not in the telemetry: neither a task nor time in the menu.
        expect((new TelemetryExport('salt'))->conversationRows($this->condo->id, null, null))->toBeEmpty();

        // The next "1" is the menu option again.
        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
        sendFromWhatsApp('5541977770001@s.whatsapp.net', '1', $this->condo, $this->whatsapp);
        expect(BotConversation::open()->where('user_id', $this->ana->id)->sole()->flow)->toBe(BotFlow::OCCURRENCE);
    });

    test('"SAIR" stops the announcements, the bot goes on', function () {
        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'SAIR', $this->condo, $this->whatsapp);

        expect($this->whatsapp->lastText())->toBe(AnnouncementConfirmation::OPTED_OUT)
            ->and(Membership::where('user_id', $this->ana->id)->value('announcements_opted_out_at'))->not->toBeNull()
            ->and($this->recipient->fresh()->confirmed_at)->toBeNull();

        // The next announcement skips her.
        annResident('+5541977770002');
        annCreate(['title' => 'Assembleia'])->assertCreated()->assertJsonPath('data.counts.opted_out', 1);

        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
        expect($this->whatsapp->lastText())->toContain('1');
    });

    test('anything else is not an answer and goes on as usual', function () {
        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);

        $open = BotConversation::open()->where('user_id', $this->ana->id)->sole();
        expect($open->state)->toBe(BotState::MENU)
            ->and($this->recipient->fresh()->confirmed_at)->toBeNull()
            ->and(BotConversation::where('state', BotState::ANNOUNCEMENT->value)->count())->toBe(0);

        // "sair" away from the announcement is the menu command, not the opt-out.
        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'sair', $this->condo, $this->whatsapp);
        expect(Membership::where('user_id', $this->ana->id)->value('announcements_opted_out_at'))->toBeNull();
    });

    test('"PARAR" stops the announcements at any time, even after the wait is gone', function () {
        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
        expect(BotConversation::where('state', BotState::ANNOUNCEMENT->value)->count())->toBe(0);

        $this->travel(2)->days();
        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'Parar', $this->condo, $this->whatsapp);

        expect($this->whatsapp->lastText())->toBe(AnnouncementConfirmation::OPTED_OUT)
            ->and(Membership::where('user_id', $this->ana->id)->value('announcements_opted_out_at'))->not->toBeNull();
    });

    test('"PARAR" in the middle of a task stops the announcements and keeps the task', function () {
        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'oi', $this->condo, $this->whatsapp);
        sendFromWhatsApp('5541977770001@s.whatsapp.net', '1', $this->condo, $this->whatsapp);
        sendFromWhatsApp('5541977770001@s.whatsapp.net', 'parar', $this->condo, $this->whatsapp);

        expect(Membership::where('user_id', $this->ana->id)->value('announcements_opted_out_at'))->not->toBeNull()
            ->and(BotConversation::open()->where('user_id', $this->ana->id)->sole()->flow)->toBe(BotFlow::OCCURRENCE);
    });

    test('an announcement that failed to send is not confirmed by a later "1"', function () {
        $this->recipient->messageLog()->update(['status' => MessageStatus::FAILED]);

        sendFromWhatsApp('5541977770001@s.whatsapp.net', '1', $this->condo, $this->whatsapp);

        expect($this->recipient->fresh()->confirmed_at)->toBeNull()
            ->and($this->whatsapp->lastText())->not->toBe(AnnouncementConfirmation::CONFIRMED);
    });

    test('the rating question of an occurrence takes the place of the wait', function () {
        $occurrence = Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->ana->id,
            'unit_id' => Membership::where('user_id', $this->ana->id)->value('unit_id'),
            'status' => 'resolved',
        ]);
        $rating = app(OccurrenceRating::class);

        expect($rating->canAsk($occurrence))->toBeTrue()
            ->and($rating->open($occurrence, '5541977770001@s.whatsapp.net'))->toBeTrue()
            ->and(BotConversation::open()->where('user_id', $this->ana->id)->sole()->state)->toBe(BotState::RATING_RESOLVED);

        // "1" is now "Sim" to the rating, not the reading.
        sendFromWhatsApp('5541977770001@s.whatsapp.net', '1', $this->condo, $this->whatsapp);
        expect($this->recipient->fresh()->confirmed_at)->toBeNull()
            ->and($occurrence->fresh()->resolution_confirmed)->toBeTrue();
    });

    test('the wait ends after 24 hours', function () {
        $this->travel(24)->hours();
        sendFromWhatsApp('5541977770001@s.whatsapp.net', '1', $this->condo, $this->whatsapp);

        expect($this->recipient->fresh()->confirmed_at)->toBeNull()
            ->and($this->whatsapp->lastText())->not->toBe(AnnouncementConfirmation::CONFIRMED);
    });
});
