<?php

use App\Bot\BotFlow;
use App\Bot\Messages;
use App\Models\BotConversation;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Services\Telemetry\TelemetryExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/*
| What the export says of tasks done through the bot itself, not of rows
| made by a factory: the time and messages of a task start when it is
| chosen (#98), and reading a request's status is the task done (#99).
*/

const TASK_JID = '5541966665555@s.whatsapp.net';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'America/Sao_Paulo'));
    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->resident = User::factory()->create(['phone_number' => '+5541966665555']);
    $this->membership = Membership::factory()->resident()->create([
        'user_id' => $this->resident->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    $this->whatsapp = fakeWhatsApp();
});

/** Send the texts, each one $seconds after the last; returns the replies. */
function taskSays(int $seconds, string ...$texts): array
{
    $before = count(test()->whatsapp->sent);
    foreach ($texts as $text) {
        test()->travel($seconds)->seconds();
        sendFromWhatsApp(TASK_JID, $text, test()->condo, test()->whatsapp);
    }

    return array_slice(array_column(test()->whatsapp->sent, 'text'), $before);
}

function taskOccurrence(array $attributes = []): Occurrence
{
    return Occurrence::factory()->create([
        'condominium_id' => test()->condo->id,
        'user_id' => test()->resident->id,
        'unit_id' => test()->unit->id,
        'status' => 'open',
        ...$attributes,
    ]);
}

/** Nobody writes for longer than the timeout, and the sweep runs. */
function taskLeftIdle(): void
{
    test()->travel(BotConversation::TIMEOUT_MINUTES + 1)->minutes();
    test()->artisan('bot:expire-conversations')->assertSuccessful();
}

/** @return Collection<int, array<string, int|string>> */
function exportedTasks(): Collection
{
    return (new TelemetryExport('salt'))->conversationRows(test()->condo->id, null, null)
        ->where('task', '!=', 'menu')->values();
}

describe('the time and messages of a task (#98)', function () {
    it('does not include the pause since the previous task', function () {
        taskOccurrence(['status' => 'closed']);
        taskSays(10, 'oi', '3', '1');

        // The researcher explains the next task for 4 minutes.
        $this->travel(4)->minutes();
        taskSays(10, 'sim', '3', '1');

        [$first, $second] = exportedTasks()->all();
        expect($first)->duration_seconds->toBe(10)->active_seconds->toBe(10)->resident_messages->toBe(2)
            ->and($second)
            ->started_at->toBe('2027-01-10T10:04:50-03:00')
            ->duration_seconds->toBe(10)
            ->active_seconds->toBe(10)
            ->resident_messages->toBe(2)
            // From the end of the first task: the pause, "sim" and the choice.
            ->seconds_before_task->toBe(260);
    });

    it('does not include the onboarding nor its mistakes', function () {
        $this->membership->forceFill(['unit_confirmed_at' => null, 'privacy_notice_ack_at' => null])->save();
        taskOccurrence(['status' => 'closed']);
        // "talvez" fits no step of the onboarding, "9" no menu option.
        taskSays(10, 'oi', 'talvez', '1', '1', '9', '3', '77', '1');

        expect(exportedTasks()->sole())
            ->resident_messages->toBe(3)
            ->invalid_inputs->toBe(1)
            ->duration_seconds->toBe(20)
            ->and(BotConversation::whereNotNull('flow')->sole())
            ->message_count->toBe(8)
            ->invalid_input_count->toBe(3);
    });

    it('starts at once a task opened by "síndico" in the middle of another', function () {
        taskSays(10, 'oi', '1', 'síndico', 'menu');

        $handoff = exportedTasks()->firstWhere('task', BotFlow::HANDOFF->value);
        expect($handoff)->duration_seconds->toBe(10)->resident_messages->toBe(1)->seconds_before_task->toBe(0);
    });

    it('leaves blank what was not measured in a task older than the fix', function () {
        taskOccurrence(['status' => 'closed']);
        taskSays(10, 'oi', '3', '1');
        BotConversation::whereNotNull('flow')->update(['flow_started_at' => null]);
        $export = new TelemetryExport('salt');

        $rows = $export->conversationRows($this->condo->id, null, null);
        expect($rows->firstWhere('task', 'my_requests'))
            ->duration_seconds->toBe('')->active_seconds->toBe('')->seconds_before_task->toBe('')
            ->resident_messages->toBe('')->invalid_inputs->toBe('')
            ->and($export->taskRows($rows)->sole())
            ->completed->toBe(1)
            ->duration_seconds_mean->toBe('')->completed_duration_seconds_mean->toBe('')
            ->resident_messages->toBe('')->invalid_inputs->toBe('');

        // A measured attempt is not mixed with it.
        taskSays(10, 'sim', '3', '1');
        expect($export->taskRows($export->conversationRows($this->condo->id, null, null))->sole())
            ->attempts->toBe(2)->duration_seconds_mean->toBe(10)->resident_messages->toBe(2);
    });
});

describe('reading the status of a request (#99)', function () {
    beforeEach(fn () => taskOccurrence());

    it('is the task done when the resident just stops', function () {
        taskSays(10, 'oi', '3', '1');
        taskLeftIdle();

        // Until the status was shown, not until the timeout.
        expect(exportedTasks()->sole())
            ->outcome->toBe('completed')->duration_seconds->toBe(10)->active_seconds->toBe(10);
    });

    it('is the task done when leaving with a command', function (string $command) {
        $replies = taskSays(10, 'oi', '3', '1', $command);

        expect(end($replies))->toBe(Messages::MENU)
            ->and($replies)->not->toContain(Messages::CANCELLED)
            ->and(exportedTasks()->sole())->outcome->toBe('completed')->duration_seconds->toBe(10);
    })->with(['menu', 'sair', '0', 'cancelar']);

    it('is the task done when choosing "Encerrar consulta"', function (string $answer) {
        $replies = taskSays(10, 'oi', '3', '1', $answer);

        expect($replies[2])->toContain('3 - Encerrar consulta')
            ->and(end($replies))->toBe(Messages::ANYTHING_ELSE)
            ->and($replies)->not->toContain(Messages::CANCELLED)
            ->and(exportedTasks()->sole()['outcome'])->toBe('completed')
            // The occurrence itself is not touched.
            ->and(Occurrence::sole()->status)->toBe('open');
    })->with(['3', 'encerrar']);

    it('is the task done when going back to the list and out', function () {
        $replies = taskSays(10, 'oi', '3', '1', 'voltar', 'voltar');

        expect(end($replies))->toBe(Messages::MENU)
            ->and(exportedTasks()->sole()['outcome'])->toBe('completed');
    });

    it('is the task done when going on to write to the syndic', function () {
        $replies = taskSays(10, 'oi', '3', '1', 'síndico');

        expect($replies)->not->toContain(Messages::CANCELLED)
            ->and(exportedTasks()->sole()['outcome'])->toBe('completed')
            ->and(BotConversation::open()->sole()->flow)->toBe(BotFlow::HANDOFF);
    });

    it('counts no message nor mistake from after the status', function (string ...$after) {
        taskSays(10, 'oi', '3', '77', '1', ...$after);
        taskLeftIdle();

        expect(exportedTasks()->sole())
            ->outcome->toBe('completed')->duration_seconds->toBe(20)
            ->resident_messages->toBe(3)->invalid_inputs->toBe(1);
    })->with([
        'just stops' => [],
        'menu' => ['menu'],
        'a mistake, then "Encerrar consulta"' => ['9', '3'],
        'gives up adding information' => ['1', 'menu'],
    ]);

    it('goes on until the information is added, when the resident adds some', function () {
        taskSays(10, 'oi', '3', '1', '1', 'Está pingando mais');

        expect(exportedTasks()->sole())->outcome->toBe('completed')->duration_seconds->toBe(30)->resident_messages->toBe(4);
    });

    it('is not the task done before any request is shown', function () {
        $replies = taskSays(10, 'oi', '3', 'OC-99', 'menu');
        expect($replies)->toContain(Messages::CANCELLED);

        taskSays(10, '3');
        taskLeftIdle();

        expect(exportedTasks()->pluck('outcome')->all())->toBe(['cancelled', 'abandoned']);
    });

    it('keeps the refusal of an action tried after it', function () {
        taskSays(10, 'oi', '3', '1', '1');
        Occurrence::query()->update(['status' => 'closed']);
        taskSays(10, 'Mais uma coisa');

        expect(exportedTasks()->sole()['outcome'])->toBe('refused');
    });

    it('says nothing was cancelled when leaving the question about a reservation', function () {
        $reservation = Reservation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->resident->id,
            'unit_id' => $this->unit->id,
            'common_area_id' => CommonArea::factory()->create(['condominium_id' => $this->condo->id])->id,
            'start_time' => now()->addDays(10),
            'end_time' => now()->addDays(10)->addHours(3),
            'status' => 'confirmed',
        ]);
        $replies = taskSays(10, 'oi', '3', 'RS-1', '1', 'menu');

        expect($replies[2])->toContain('1 - Cancelar reserva')->toContain('3 - Encerrar consulta')
            ->and($replies)->not->toContain(Messages::CANCELLED)
            ->and($reservation->fresh()->status)->toBe('confirmed')
            ->and(exportedTasks()->sole()['outcome'])->toBe('completed');
    });
});
