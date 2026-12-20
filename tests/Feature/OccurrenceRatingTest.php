<?php

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Messages;
use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceEventType;
use App\Jobs\SendOccurrenceNotification;
use App\Models\Block;
use App\Models\BotConversation;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\OutgoingMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/*
|--------------------------------------------------------------------------
| Rating of the service when an occurrence is resolved (#29)
|--------------------------------------------------------------------------
| "Seu problema foi resolvido? 1-Sim 2-Não" follows the notice of the
| resolution; "sim" asks for a score from 1 to 5 (comment after a low
| one), "não" reopens. Anything else goes on as if nothing was asked.
*/

const RATING_JID = '5541966665555@s.whatsapp.net';
const RATING_TO = '5541966665555';
const RATING_SYNDIC_TO = '5541922221111';

const RATING_SCORE_QUESTION = 'Que bom! De *1* a *5*, como você avalia o atendimento? (1 = muito ruim, 5 = muito bom)';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00', 'America/Sao_Paulo'));
    $this->whatsapp = fakeWhatsApp();
    $this->condo = Condominium::factory()->create();
    $block = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $block->id, 'number' => '101']);
    // The JID is known once the resident has written to the bot (#38).
    $this->resident = User::factory()->create(['phone_number' => '+5541966665555', 'wa_jid' => RATING_JID]);
    Membership::factory()->resident()->create([
        'user_id' => $this->resident->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->syndic = User::factory()->create(['phone_number' => '+5541922221111']);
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
    $this->occurrence = Occurrence::factory()->create([
        'condominium_id' => $this->condo->id,
        'user_id' => $this->resident->id,
        'unit_id' => $this->unit->id,
        'title' => 'Vazamento: água no teto',
        'status' => 'in_progress',
    ]);
});

/** The syndic resolves the occurrence in the panel. */
function ratingResolve(array $payload = []): Illuminate\Testing\TestResponse
{
    return actingAsJwt(test()->syndic, ['X-Condo-Id' => test()->condo->id])
        ->patchJson('/api/v1/occurrences/'.test()->occurrence->id, ['status' => 'resolved', ...$payload]);
}

/** Send the texts in order and return the bot's replies to the resident only. */
function ratingSays(string ...$texts): array
{
    $before = count(ratingSentTo(RATING_TO));
    foreach ($texts as $text) {
        sendFromWhatsApp(RATING_JID, $text, test()->condo, test()->whatsapp);
    }

    return array_slice(array_column(ratingSentTo(RATING_TO), 'text'), $before);
}

/** @return list<array{instance: string, to: string, text: string, id: string}> */
function ratingSentTo(string $to): array
{
    return array_values(array_filter(test()->whatsapp->sent, fn (array $sent) => $sent['to'] === $to));
}

describe('the question', function () {
    it('follows the notice of the resolution in its own message and waits 24 hours for the answer', function () {
        ratingResolve(['admin_response' => 'Cano trocado.'])->assertOk();

        $protocol = $this->occurrence->fresh()->protocol;
        expect(array_column(ratingSentTo(RATING_JID), 'text'))->toBe([
            implode("\n", [
                "*Ocorrência {$protocol}* — Vazamento: água no teto",
                'Status: *Resolvida*',
                'Síndico: "Cano trocado."',
            ]),
            implode("\n", [
                'Seu problema foi resolvido?',
                '1 - Sim',
                '2 - Não',
            ]),
        ]);

        $conversation = BotConversation::open()->sole();
        expect($conversation->state)->toBe(BotState::RATING_RESOLVED)
            ->and($conversation->flow)->toBeNull()
            ->and($conversation->unit_id)->toBe($this->unit->id)
            ->and($conversation->phone)->toBe(RATING_TO)
            ->and($conversation->data)->toBe(['occurrence_id' => $this->occurrence->id])
            ->and($conversation->expires_at->equalTo(now()->addHours(24)))->toBeTrue()
            ->and($this->occurrence->fresh()->rating_requested_at->equalTo(now()))->toBeTrue();
    });

    it('is not asked on other status changes', function (string $from, array $payload) {
        $this->occurrence->forceFill(['status' => $from])->save();

        ratingResolve($payload)->assertOk();

        expect($this->whatsapp->lastText())->not->toContain('Seu problema foi resolvido?')
            ->and(BotConversation::count())->toBe(0)
            ->and($this->occurrence->fresh()->rating_requested_at)->toBeNull();
    })->with([
        'in progress' => ['open', ['status' => 'in_progress']],
        'closed' => ['resolved', ['status' => 'closed']],
        'answer only' => ['resolved', ['status' => 'resolved', 'admin_response' => 'Mais um recado.']],
    ]);

    it('is not asked when the panel does not notify', function () {
        ratingResolve(['notify_resident' => false])->assertOk();

        expect($this->whatsapp->sent)->toBeEmpty()
            ->and(BotConversation::count())->toBe(0);
    });

    it('is not asked of a resident in the middle of a task, whose task goes on', function () {
        ratingSays('oi', '1');
        expect(BotConversation::open()->sole()->state)->toBe(BotState::OCCURRENCE_CATEGORY);

        ratingResolve()->assertOk();

        expect($this->whatsapp->lastText())->toContain('Status: *Resolvida*')->not->toContain('Seu problema foi resolvido?')
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::OCCURRENCE_CATEGORY)
            ->and($this->occurrence->fresh()->rating_requested_at)->toBeNull();

        // "1" is still the first category, not "sim".
        expect(BotConversation::open()->sole()->flow)->toBe(BotFlow::OCCURRENCE);
        ratingSays('1');
        expect(BotConversation::open()->sole()->state)->toBe(BotState::OCCURRENCE_DESCRIPTION);
    });

    it('takes over a conversation left at the menu', function () {
        ratingSays('oi');
        $menu = BotConversation::open()->sole();

        ratingResolve()->assertOk();

        expect($menu->fresh()->outcome)->toBe(ConversationOutcome::CANCELLED)
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::RATING_RESOLVED);
    });

    it('is not asked of someone who has not gone through the onboarding', function () {
        Membership::where('user_id', $this->resident->id)->update(['privacy_notice_ack_at' => null]);

        ratingResolve()->assertOk();

        expect($this->whatsapp->lastText())->not->toContain('Seu problema foi resolvido?')
            ->and(BotConversation::count())->toBe(0);
    });

    it('is not asked when the number the resident writes from is not known', function () {
        // The syndic changed the phone in the panel: the JID was cleared.
        $this->resident->forceFill(['wa_jid' => null])->save();

        ratingResolve()->assertOk();

        expect($this->whatsapp->lastText())->toContain('Status: *Resolvida*')->not->toContain('Seu problema foi resolvido?')
            ->and(BotConversation::count())->toBe(0)
            ->and($this->occurrence->fresh()->rating_requested_at)->toBeNull();
    });

    it('is not asked again once rated', function () {
        $this->occurrence->forceFill(['rating' => 4, 'rated_at' => now()])->save();

        ratingResolve()->assertOk();

        expect($this->whatsapp->lastText())->not->toContain('Seu problema foi resolvido?');
    });

    it('does not wait for an answer when the message was not sent', function () {
        $this->occurrence->forceFill(['status' => 'resolved'])->save();
        $message = OutgoingMessage::logged($this->condo->id, $this->resident->id, RATING_JID, 'oi');
        $job = new SendOccurrenceNotification('condo-inst', $message, $this->occurrence->id, [], asksRating: true);
        $this->whatsapp->failNext();

        expect(fn () => $job->handle($this->whatsapp))->toThrow(RuntimeException::class);

        expect(BotConversation::count())->toBe(0)
            ->and($this->occurrence->fresh()->rating_requested_at)->toBeNull();
    });
});

describe('"sim" and the score', function () {
    beforeEach(fn () => ratingResolve()->assertOk());

    it('asks for the score and saves a high one without asking for a comment', function () {
        expect(ratingSays('1'))->toBe([RATING_SCORE_QUESTION]);

        $conversation = BotConversation::open()->sole();
        expect($conversation->state)->toBe(BotState::RATING_SCORE)
            ->and($conversation->flow)->toBe(BotFlow::RATING)
            ->and($this->occurrence->fresh()->resolution_confirmed)->toBeTrue();

        expect(ratingSays('5'))->toBe(['Obrigado pela avaliação!']);

        $occurrence = $this->occurrence->fresh();
        expect($occurrence->rating)->toBe(5)
            ->and($occurrence->rated_at->equalTo(now()))->toBeTrue()
            ->and($occurrence->rating_comment)->toBeNull()
            ->and($occurrence->status)->toBe('resolved')
            ->and(BotConversation::open()->count())->toBe(0)
            ->and($conversation->fresh()->outcome)->toBe(ConversationOutcome::COMPLETED);
    });

    it('takes "sim" in words', function () {
        expect(ratingSays('Sim'))->toBe([RATING_SCORE_QUESTION]);
    });

    it('asks for an optional comment after a low score', function () {
        expect(ratingSays('1', '2'))->toBe([
            RATING_SCORE_QUESTION,
            "Obrigado pela avaliação!\nQuer contar o que poderia ter sido melhor? Escreva aqui ou responda *pular*.",
        ]);
        expect($this->occurrence->fresh()->rating)->toBe(2)
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::RATING_COMMENT);

        expect(ratingSays('Demorou uma semana.'))->toBe(['Obrigado! Seu comentário foi registrado.']);
        expect($this->occurrence->fresh()->rating_comment)->toBe('Demorou uma semana.')
            ->and(BotConversation::open()->count())->toBe(0);
    });

    it('skips the comment', function () {
        expect(ratingSays('1', '3', 'pular'))->toBe([
            RATING_SCORE_QUESTION,
            "Obrigado pela avaliação!\nQuer contar o que poderia ter sido melhor? Escreva aqui ou responda *pular*.",
            'Tudo bem. Obrigado!',
        ]);
        expect($this->occurrence->fresh())->rating->toBe(3)->rating_comment->toBeNull();
    });

    it('leaves the comment step with "menu", keeping the score', function () {
        expect(ratingSays('1', '1', 'menu'))->toBe([
            RATING_SCORE_QUESTION,
            "Obrigado pela avaliação!\nQuer contar o que poderia ter sido melhor? Escreva aqui ou responda *pular*.",
            Messages::MENU,
        ]);
        expect($this->occurrence->fresh())->rating->toBe(1)->rating_comment->toBeNull()
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::MENU);
    });

    it('lets go of a score out of 1 to 5, and the message goes on as usual', function (string $text) {
        ratingSays('1');
        $rating = BotConversation::open()->sole();

        expect(ratingSays($text))->toBe([Messages::MENU]);

        expect($rating->fresh()->outcome)->toBe(ConversationOutcome::CANCELLED)
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::MENU)
            ->and($this->occurrence->fresh()->rating)->toBeNull()
            ->and($this->occurrence->fresh()->resolution_confirmed)->toBeTrue();
    })->with(['7', '0', 'oi', 'menu']);

    it('lets go of a greeting or a menu option at the comment step, keeping the score', function (string $text) {
        ratingSays('1', '2');

        expect(ratingSays($text))->toBe([Messages::MENU]);

        expect(BotConversation::open()->sole()->state)->toBe(BotState::MENU)
            ->and($this->occurrence->fresh())->rating->toBe(2)->rating_comment->toBeNull();
    })->with(['oi', 'Bom dia!', '1', 'ok']);
});

describe('anything else lets go', function () {
    beforeEach(fn () => ratingResolve()->assertOk());

    it('goes on as if nothing had been asked', function (string $text) {
        expect(ratingSays($text))->toBe([Messages::MENU]);

        // The question's conversation is gone: it had no answer.
        expect(BotConversation::count())->toBe(1)
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::MENU)
            ->and($this->occurrence->fresh())
            ->resolution_confirmed->toBeNull()
            ->rating->toBeNull()
            ->status->toBe('resolved');

        // And the menu reads the next message as usual.
        ratingSays('1');
        expect(BotConversation::open()->sole()->state)->toBe(BotState::OCCURRENCE_CATEGORY);
    })->with(['oi', '3', 'menu', 'reserva', 'síndico', 'voltar']);

    it('answers a photo as at the start of a conversation', function () {
        sendFromWhatsApp(RATING_JID, '', $this->condo, $this->whatsapp, 'image');

        expect(array_slice(array_column(ratingSentTo(RATING_TO), 'text'), -2))
            ->toBe([Messages::MEDIA_NOT_UNDERSTOOD, Messages::MENU])
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::MENU);
    });

    it('expires after 24 hours: "1" is the menu option again', function () {
        $this->travel(24)->hours();
        $this->travel(1)->minutes();

        expect(ratingSays('1'))->toBe([Messages::MENU])
            ->and($this->occurrence->fresh()->resolution_confirmed)->toBeNull();
    });

    it('still takes the answer within 24 hours', function () {
        $this->travel(23)->hours();

        expect(ratingSays('1'))->toBe([RATING_SCORE_QUESTION]);
    });

    it('lets go once the syndic reopened the occurrence', function () {
        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->patchJson('/api/v1/occurrences/'.$this->occurrence->id, ['status' => 'in_progress', 'notify_resident' => false])
            ->assertOk();

        expect(ratingSays('1'))->toBe([Messages::MENU])
            ->and($this->occurrence->fresh())
            ->resolution_confirmed->toBeNull()
            ->rated_at->toBeNull()
            ->status->toBe('in_progress');
    });

    it('does not count an unanswered question as a task', function () {
        $this->travel(25)->hours();
        $this->artisan('bot:expire-conversations')->assertSuccessful();

        expect(BotConversation::count())->toBe(0)
            ->and($this->occurrence->fresh()->rating_requested_at)->not->toBeNull();
    });
});

describe('"não"', function () {
    beforeEach(fn () => ratingResolve()->assertOk());

    it('reopens the occurrence, tells the syndic and asks what is missing', function () {
        $protocol = $this->occurrence->fresh()->protocol;

        expect(ratingSays('2'))->toBe([
            "Entendi. A ocorrência *{$protocol}* voltou para *Em andamento*. O síndico será avisado.\n"
            .'Se quiser, conte o que ainda falta resolver. Escreva aqui ou responda *pular*.',
        ]);

        $occurrence = $this->occurrence->fresh();
        expect($occurrence->status)->toBe('in_progress')
            ->and($occurrence->resolved_at)->toBeNull()
            ->and($occurrence->resolution_confirmed)->toBeFalse()
            ->and($occurrence->rating)->toBeNull();

        $event = $occurrence->events()->where('type', OccurrenceEventType::STATUS_CHANGED)->get()->last();
        expect($event->actor_type)->toBe(OccurrenceActor::RESIDENT)
            ->and($event->actor_user_id)->toBe($this->resident->id)
            ->and($event->payload)->toMatchArray(['from' => 'resolved', 'to' => 'in_progress', 'reopened' => true]);

        expect(array_column(ratingSentTo(RATING_SYNDIC_TO), 'text'))->toBe([implode("\n", [
            "*Ocorrência reaberta pelo morador {$protocol}*",
            "Assunto: {$occurrence->category->label()}",
            'Unidade: Bloco A - 101',
            'O morador respondeu que o problema não foi resolvido.',
            '',
            'Responda pelo painel.',
        ])]);

        $finished = BotConversation::whereNotNull('ended_at')->sole();
        expect($finished->flow)->toBe(BotFlow::RATING)
            ->and($finished->outcome)->toBe(ConversationOutcome::COMPLETED)
            ->and(BotConversation::open()->sole()->state)->toBe(BotState::RATING_REOPEN_REASON);

        expect(ratingSays('Continua pingando na vaga 12.'))->toBe([
            "Obrigado! Acrescentei à ocorrência *{$protocol}*. O síndico será avisado.",
        ]);
        expect($occurrence->events()->where('type', OccurrenceEventType::RESIDENT_INFO)->sole()->body)
            ->toBe('Continua pingando na vaga 12.')
            ->and(ratingSentTo(RATING_SYNDIC_TO))->toHaveCount(2)
            ->and(BotConversation::open()->count())->toBe(0);
    });

    it('takes "pular" for the reason', function () {
        expect(ratingSays('não', 'pular')[1])->toBe('Tudo bem. O síndico vai retomar o atendimento.')
            ->and($this->occurrence->fresh()->events()->where('type', OccurrenceEventType::RESIDENT_INFO)->count())->toBe(0)
            ->and(BotConversation::open()->count())->toBe(0);
    });

    it('lets go of a greeting or a menu option at the reason step', function (string $text) {
        ratingSays('2');

        expect(ratingSays($text))->toBe([Messages::MENU]);

        expect(BotConversation::open()->sole()->state)->toBe(BotState::MENU)
            ->and($this->occurrence->fresh()->events()->where('type', OccurrenceEventType::RESIDENT_INFO)->count())->toBe(0)
            ->and(ratingSentTo(RATING_SYNDIC_TO))->toHaveCount(1);
    })->with(['oi', '1']);

    it('does not reopen one closed in the meantime', function () {
        $this->occurrence->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
        $protocol = $this->occurrence->fresh()->protocol;

        expect(ratingSays('2'))->toBe([
            "A ocorrência *{$protocol}* já foi encerrada pelo síndico. Se o problema continua, registre uma nova ocorrência pelo menu (digite *menu*).",
        ]);
        expect($this->occurrence->fresh())->status->toBe('closed')->resolution_confirmed->toBeFalse()
            ->and(ratingSentTo(RATING_SYNDIC_TO))->toBeEmpty()
            ->and(BotConversation::open()->count())->toBe(0);
    });
});

describe('the panel', function () {
    it('shows the rating on the occurrence', function () {
        $this->occurrence->forceFill([
            'status' => 'resolved',
            'rating_requested_at' => now(),
            'resolution_confirmed' => true,
            'rating' => 2,
            'rating_comment' => 'Demorou.',
            'rated_at' => now(),
        ])->save();

        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/occurrences')
            ->assertOk()
            ->assertJsonPath('data.0.rating', 2)
            ->assertJsonPath('data.0.rating_comment', 'Demorou.')
            ->assertJsonPath('data.0.resolution_confirmed', true)
            ->assertJsonPath('data.0.rated_at', fn ($value) => $value !== null)
            ->assertJsonPath('data.0.rating_requested_at', fn ($value) => $value !== null);
    });

    it('sums the ratings of the period in the dashboard', function () {
        $make = fn (array $attributes) => Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->resident->id,
            'unit_id' => $this->unit->id,
            'status' => 'resolved',
            ...$attributes,
        ]);
        $make(['rating_requested_at' => now()->subDay(), 'rating' => 5, 'rated_at' => now()->subDay()]);
        $make(['rating_requested_at' => now()->subDay(), 'rating' => 4, 'rated_at' => now()->subDay()]);
        $make(['rating_requested_at' => now()->subDay(), 'rating' => 2, 'rated_at' => now()->subDay()]);
        $make(['rating_requested_at' => now()->subDay()]);
        // Before the period: left out.
        $make(['rating_requested_at' => now()->subDays(60), 'rating' => 1, 'rated_at' => now()->subDays(60)]);
        Cache::flush();

        actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
            ->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.kpis.occurrences.rating', [
                'requested' => 4,
                'count' => 3,
                'satisfied' => 2,
                'average' => 3.67,
            ]);
    });
});
