<?php

use App\Enums\MessageStatus;
use App\Jobs\SendWhatsAppMessages;
use App\Models\Block;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| The syndic is told of new occurrences (#51)
|--------------------------------------------------------------------------
*/

const ELISA_JID = '5541955554444@s.whatsapp.net';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    $this->condo = Condominium::factory()->create();
    $block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $block->id, 'number' => '101']);
    $this->elisa = User::factory()->create(['phone_number' => '+5541955554444']);
    Membership::factory()->resident()->create([
        'user_id' => $this->elisa->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->syndic = User::factory()->create(['phone_number' => '+5541933332222']);
    Membership::factory()->syndic()->create([
        'user_id' => $this->syndic->id,
        'condominium_id' => $this->condo->id,
    ]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);
    $this->whatsapp = fakeWhatsApp();
});

function elisaSays(string ...$texts): void
{
    foreach ($texts as $text) {
        sendFromWhatsApp(ELISA_JID, $text, test()->condo, test()->whatsapp);
    }
}

/** @return list<array{instance: string, to: string, text: string, id: string}> */
function syndicTestSentTo(string $to): array
{
    return array_values(array_filter(test()->whatsapp->sent, fn (array $sent) => $sent['to'] === $to));
}

describe('new occurrence (#51)', function () {
    it('tells the syndic with protocol, category, unit and the description', function () {
        elisaSays('oi', '1', 'Vazamento', 'Água pingando no teto da garagem', '1');

        $toSyndic = syndicTestSentTo('5541933332222');

        expect($toSyndic)->toHaveCount(1)
            ->and($toSyndic[0]['instance'])->toBe('condo-inst')
            ->and($toSyndic[0]['text'])->toBe(
                "*Nova ocorrência OC-1*\nAssunto: Vazamento\nUnidade: Bloco A - 101\n"
                ."\"Água pingando no teto da garagem\"\n\nResponda pelo painel."
            )
            ->and(MessageLog::where('user_id', $this->syndic->id)->sole())
            ->direction->toBe('outbound')
            ->status->toBe(MessageStatus::SENT);

        // The resident's own replies are not affected.
        expect(collect(syndicTestSentTo('5541955554444'))->pluck('text')->implode("\n"))
            ->toContain('*Protocolo:* OC-1');
    });

    it('cuts a long description', function () {
        elisaSays('oi', '1', 'Barulho', str_repeat('a', 300), '1');

        expect(syndicTestSentTo('5541933332222')[0]['text'])
            ->toContain('"'.str_repeat('a', 200).'…"');
    });

    it('tells every active syndic who wants it, and no one else', function () {
        $second = User::factory()->create(['phone_number' => '+5541911110000', 'wa_jid' => '5541911110000@s.whatsapp.net']);
        Membership::factory()->syndic()->create(['user_id' => $second->id, 'condominium_id' => $this->condo->id]);

        $optedOut = User::factory()->create();
        Membership::factory()->syndic()->create([
            'user_id' => $optedOut->id,
            'condominium_id' => $this->condo->id,
            'notify_new_occurrences' => false,
        ]);

        $inactive = User::factory()->create();
        Membership::factory()->syndic()->inactive()->create(['user_id' => $inactive->id, 'condominium_id' => $this->condo->id]);

        $removed = User::factory()->create();
        Membership::factory()->syndic()->create(['user_id' => $removed->id, 'condominium_id' => $this->condo->id])->delete();

        $elsewhere = User::factory()->create();
        Membership::factory()->syndic()->create(['user_id' => $elsewhere->id]);

        elisaSays('oi', '1', 'Limpeza', 'Lixo no hall', '1');

        $told = MessageLog::where('direction', 'outbound')
            ->where('user_id', '!=', $this->elisa->id)
            ->pluck('user_id')
            ->sort()
            ->values()
            ->all();

        expect($told)->toBe(collect([$this->syndic->id, $second->id])->sort()->values()->all())
            // The JID seen on WhatsApp is used when known.
            ->and(syndicTestSentTo('5541911110000@s.whatsapp.net'))->toHaveCount(1);
    });

    it('registers the occurrence and logs it when there is no syndic to tell', function () {
        Membership::where('role', 'syndic')->update(['notify_new_occurrences' => false]);
        Log::spy();

        elisaSays('oi', '1', 'Vazamento', 'Água no teto', '1');

        expect(Occurrence::count())->toBe(1)
            ->and(syndicTestSentTo('5541933332222'))->toBe([]);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'No syndic'))->once();
    });

    it('registers the occurrence when the condominium has no WhatsApp instance', function () {
        WhatsappInstance::query()->delete();

        elisaSays('oi', '1', 'Vazamento', 'Água no teto', '1');

        expect(Occurrence::count())->toBe(1)
            ->and(syndicTestSentTo('5541933332222'))->toBe([])
            ->and(MessageLog::where('user_id', $this->syndic->id)->exists())->toBeFalse();
    });

    it('queues the message on the notifications queue, after the commit', function () {
        Queue::fake();

        elisaSays('oi', '1', 'Vazamento', 'Água no teto', '1');

        Queue::assertPushedOn('notifications', SendWhatsAppMessages::class, fn (SendWhatsAppMessages $job) => $job->messages[0]->to === '5541933332222'
            && str_contains($job->messages[0]->text, 'OC-1')
            && $job->afterCommit === true);
    });

    it('does not tell anyone of a cancelled occurrence', function () {
        elisaSays('oi', '1', 'Vazamento', 'Água no teto', '2');

        expect(syndicTestSentTo('5541933332222'))->toBe([]);
    });
});

it('stores the syndic\'s choice when the syndic is registered', function () {
    $admin = User::factory()->superAdmin()->create();

    actingAsJwt($admin)->postJson('/api/v1/user/create', [
        'full_name' => 'Síndica Nova',
        'email' => 'sindica@example.com',
        'phone_number' => '+5541900001111',
        'password' => 'Senha@Forte1',
        'password_confirmation' => 'Senha@Forte1',
        'role' => 'syndic',
        'condominium_id' => $this->condo->id,
        'notify_new_occurrences' => false,
    ])->assertSuccessful();

    expect(Membership::whereHas('user', fn ($q) => $q->where('email', 'sindica@example.com'))->sole())
        ->notify_new_occurrences->toBeFalse();
});
