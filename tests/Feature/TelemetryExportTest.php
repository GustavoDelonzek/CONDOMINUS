<?php

use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Models\BotConversation;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\TelemetrySessionLabel;
use App\Models\User;
use App\Services\Telemetry\TelemetryExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/*
| Telemetry export of the evaluation (#48): per conversation and per
| participant and task, with pseudonyms and no phone, name or text.
*/

beforeEach(function () {
    Storage::fake('local');
    config(['telemetry.export_salt' => 'test-salt']);
    $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'America/Sao_Paulo'));

    $this->condo = Condominium::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->ana = User::factory()->create(['full_name' => 'Ana Teste Silva', 'phone_number' => '+5541990000001']);
    $this->bruno = User::factory()->create(['full_name' => 'Bruno Ficticio', 'phone_number' => '+5541990000002']);
    foreach ([$this->ana, $this->bruno] as $user) {
        Membership::factory()->create(['user_id' => $user->id, 'condominium_id' => $this->condo->id]);
    }
});

/**
 * A conversation of $user that gets $messages messages ($invalid of them
 * invalid), one per minute, and ends with $outcome.
 */
function telemetryConversation(User $user, Condominium $condo, ?BotFlow $flow, ConversationOutcome $outcome, int $messages, int $invalid = 0): BotConversation
{
    $conversation = BotConversation::factory()->create([
        'condominium_id' => $condo->id,
        'user_id' => $user->id,
        'phone' => ltrim($user->phone_number, '+'),
        'flow' => $flow,
        'state' => BotState::MENU,
        'data' => ['description' => 'Texto livre do morador'],
    ]);

    for ($i = 0; $i < $messages; $i++) {
        test()->travel(1)->minutes();
        $conversation->touchActivity(invalid: $i < $invalid);
        $conversation->save();
    }

    if ($outcome === ConversationOutcome::ABANDONED) {
        test()->travel(BotConversation::TIMEOUT_MINUTES + 1)->minutes();
        $conversation->expire();
    } else {
        $conversation->close($outcome);
    }
    test()->travel(5)->minutes();

    return $conversation->fresh();
}

/** @return list<array<string, string>> */
function readCsv(string $path): array
{
    $lines = array_map(fn ($line) => str_getcsv($line, escape: ''), file($path, FILE_IGNORE_NEW_LINES));
    $header = array_shift($lines);

    return array_map(fn ($line) => array_combine($header, $line), $lines);
}

it('exports one row per ended conversation with the counts and durations', function () {
    telemetryConversation($this->ana, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 4, invalid: 1);
    telemetryConversation($this->ana, $this->condo, BotFlow::RESERVATION, ConversationOutcome::ABANDONED, messages: 2);
    telemetryConversation($this->bruno, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::CANCELLED, messages: 3, invalid: 2);
    telemetryConversation($this->bruno, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 5);
    telemetryConversation($this->bruno, $this->condo, null, ConversationOutcome::CANCELLED, messages: 1);
    // Still open: no outcome yet, left out.
    BotConversation::factory()->create(['condominium_id' => $this->condo->id, 'user_id' => $this->ana->id]);

    $this->artisan('telemetry:export', ['--condominium' => $this->condo->id])
        ->expectsOutputToContain('5 conversa(s) de 2 participante(s).')
        ->expectsOutputToContain('1 conversa(s) ainda aberta(s)')
        ->assertSuccessful();

    $files = Storage::disk('local')->files('exports');
    expect($files)->toHaveCount(2);
    $rows = readCsv(Storage::disk('local')->path(collect($files)->first(fn ($f) => str_ends_with($f, '-conversations.csv'))));

    expect($rows)->toHaveCount(5)
        ->and(array_keys($rows[0]))->toBe(TelemetryExport::CONVERSATION_COLUMNS)
        ->and(array_column($rows, 'conversation'))->toBe(['1', '2', '3', '4', '5'])
        ->and(array_column($rows, 'task'))->toBe(['occurrence', 'reservation', 'occurrence', 'occurrence', 'menu'])
        ->and(array_column($rows, 'outcome'))->toBe(['completed', 'abandoned', 'cancelled', 'completed', 'cancelled'])
        ->and(array_column($rows, 'resident_messages'))->toBe(['4', '2', '3', '5', '1'])
        ->and(array_column($rows, 'invalid_inputs'))->toBe(['1', '0', '2', '0', '0'])
        ->and(array_column($rows, 'attempt'))->toBe(['1', '1', '1', '2', '1'])
        // 4 messages, one a minute, then closed on the last one.
        ->and($rows[0]['duration_seconds'])->toBe('240')
        ->and($rows[0]['active_seconds'])->toBe('240')
        // Abandoned: ends at its deadline, 30 minutes after the last message.
        ->and($rows[1]['duration_seconds'])->toBe((string) ((2 + 30) * 60))
        ->and($rows[1]['active_seconds'])->toBe('120')
        ->and($rows[0]['started_at'])->toBe('2027-01-10T10:00:00-03:00')
        ->and($rows[0]['participant'])->toBe($rows[1]['participant'])
        ->and($rows[2]['participant'])->not->toBe($rows[0]['participant'])
        ->and($rows[0]['participant'])->toMatch('/^u_[0-9a-f]{12}$/');
});

it('aggregates per participant and task, leaving the menu out', function () {
    telemetryConversation($this->bruno, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::CANCELLED, messages: 3, invalid: 2);
    telemetryConversation($this->bruno, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 5, invalid: 1);
    telemetryConversation($this->bruno, $this->condo, null, ConversationOutcome::CANCELLED, messages: 1);
    telemetryConversation($this->ana, $this->condo, BotFlow::RESERVATION, ConversationOutcome::REFUSED, messages: 4);

    $this->artisan('telemetry:export')->assertSuccessful();

    $file = collect(Storage::disk('local')->files('exports'))->first(fn ($f) => str_ends_with($f, '-tasks.csv'));
    $rows = collect(readCsv(Storage::disk('local')->path($file)));

    expect($rows)->toHaveCount(2)
        ->and(array_keys($rows[0]))->toBe(TelemetryExport::TASK_COLUMNS);

    $occurrence = $rows->firstWhere('task', 'occurrence');
    expect($occurrence)
        ->attempts->toBe('2')
        ->completed->toBe('1')
        ->cancelled->toBe('1')
        ->abandoned->toBe('0')
        ->success_rate->toBe('0.50')
        ->resident_messages->toBe('8')
        ->invalid_inputs->toBe('3')
        ->duration_seconds_mean->toBe('240')
        ->completed_duration_seconds_mean->toBe('300');

    expect($rows->firstWhere('task', 'reservation'))
        ->refused->toBe('1')
        ->success_rate->toBe('0.00')
        ->completed_duration_seconds_mean->toBe('');
});

it('carries no phone, name, message text or internal id', function () {
    $conversation = telemetryConversation($this->ana, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 2);
    TelemetrySessionLabel::create(['condominium_id' => $this->condo->id, 'user_id' => $this->ana->id, 'label' => 'P01']);

    $this->artisan('telemetry:export')->assertSuccessful();

    $content = collect(Storage::disk('local')->files('exports'))
        ->map(fn ($f) => Storage::disk('local')->get($f))
        ->implode("\n");

    foreach (['41990000001', '4190000001', 'Ana', 'Silva', 'Texto livre', $this->ana->id, $this->condo->id, $conversation->id, $this->ana->email] as $secret) {
        expect($content)->not->toContain($secret);
    }
    expect($content)->toContain('P01');
});

it('keeps pseudonyms stable with the configured salt and changes them with another', function () {
    telemetryConversation($this->ana, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 1);

    $first = (new TelemetryExport)->conversationRows(null, null, null)->first()['participant'];
    $again = (new TelemetryExport)->conversationRows(null, null, null)->first()['participant'];
    $other = (new TelemetryExport('other-salt'))->conversationRows(null, null, null)->first()['participant'];

    expect($again)->toBe($first)->and($other)->not->toBe($first);
});

it('draws a random salt when none is configured, and says so', function () {
    config(['telemetry.export_salt' => null]);
    telemetryConversation($this->ana, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 1);

    expect((new TelemetryExport)->randomSalt)->toBeTrue();
    $this->artisan('telemetry:export')->expectsOutputToContain('TELEMETRY_EXPORT_SALT vazio')->assertSuccessful();
});

it('filters by condominium, period and labelled participants', function () {
    $other = Condominium::factory()->create();
    telemetryConversation($this->ana, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 1);
    telemetryConversation($this->ana, $other, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 1);
    telemetryConversation($this->bruno, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 1);
    $this->travel(1)->days();
    telemetryConversation($this->ana, $this->condo, BotFlow::RESERVATION, ConversationOutcome::COMPLETED, messages: 1);
    TelemetrySessionLabel::create(['condominium_id' => $this->condo->id, 'user_id' => $this->ana->id, 'label' => 'P01']);

    $export = new TelemetryExport;
    $tz = 'America/Sao_Paulo';
    $day = [CarbonImmutable::parse('2027-01-10', $tz), CarbonImmutable::parse('2027-01-10', $tz)->endOfDay()];

    expect($export->conversationRows($this->condo->id, null, null))->toHaveCount(3)
        ->and($export->conversationRows(null, null, null))->toHaveCount(4)
        ->and($export->conversationRows($this->condo->id, ...$day))->toHaveCount(2)
        ->and($export->conversationRows($this->condo->id, null, null, labelledOnly: true)->pluck('session_label')->all())->toBe(['P01', 'P01']);

    $this->artisan('telemetry:export', ['--condominium' => $this->condo->id, '--from' => '2027-01-11', '--to' => '2027-01-11'])
        ->expectsOutputToContain('1 conversa(s) de 1 participante(s).')
        ->assertSuccessful();
});

it('refuses an unknown condominium and bad dates', function () {
    $this->artisan('telemetry:export', ['--condominium' => 'nope'])->assertFailed();
    $this->artisan('telemetry:export', ['--from' => '2027-02-31'])->assertFailed();
    $this->artisan('telemetry:export', ['--from' => '2027-01-12', '--to' => '2027-01-11'])->assertFailed();
});

it('labels a participant by phone, with a short unique code', function () {
    $this->artisan('telemetry:label', ['phone' => '(41) 99000-0001', 'label' => 'p01', '--condominium' => $this->condo->id])
        ->expectsOutputToContain('+55 41 9****-0001 agora é P01.')
        ->assertSuccessful();

    expect(TelemetrySessionLabel::sole())
        ->user_id->toBe($this->ana->id)
        ->label->toBe('P01');

    // Taken by someone else.
    $this->artisan('telemetry:label', ['phone' => '41990000002', 'label' => 'P01', '--condominium' => $this->condo->id])->assertFailed();
    // Not a short code.
    $this->artisan('telemetry:label', ['phone' => '41990000002', 'label' => 'Bruno Ficticio', '--condominium' => $this->condo->id])->assertFailed();
    // Not a member here.
    $this->artisan('telemetry:label', ['phone' => '41990000002', 'label' => 'P02', '--condominium' => Condominium::factory()->create()->id])->assertFailed();

    // Relabel, then remove.
    $this->artisan('telemetry:label', ['phone' => '41990000001', 'label' => 'P03', '--condominium' => $this->condo->id])->assertSuccessful();
    expect(TelemetrySessionLabel::sole()->label)->toBe('P03');

    $this->artisan('telemetry:label', ['phone' => '41990000001', '--condominium' => $this->condo->id, '--remove' => true])->assertSuccessful();
    expect(TelemetrySessionLabel::count())->toBe(0);
});

it('counts open conversations within the same filters, labelled only too', function () {
    telemetryConversation($this->ana, $this->condo, BotFlow::OCCURRENCE, ConversationOutcome::COMPLETED, messages: 1);
    foreach ([$this->ana, $this->bruno] as $user) {
        BotConversation::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $user->id,
            'phone' => ltrim($user->phone_number, '+'),
            'state' => BotState::MENU,
        ]);
    }
    TelemetrySessionLabel::create(['condominium_id' => $this->condo->id, 'user_id' => $this->ana->id, 'label' => 'P01']);

    $export = new TelemetryExport;

    expect($export->export($this->condo->id, null, null)['open_skipped'])->toBe(2)
        ->and($export->export($this->condo->id, null, null, labelledOnly: true)['open_skipped'])->toBe(1);
});

it('removes a label after the participant left the condominium', function () {
    TelemetrySessionLabel::create(['condominium_id' => $this->condo->id, 'user_id' => $this->ana->id, 'label' => 'P01']);
    Membership::where('user_id', $this->ana->id)->update(['is_active' => false]);
    $this->ana->delete();

    $this->artisan('telemetry:label', ['phone' => '41990000001', '--condominium' => $this->condo->id, '--remove' => true])->assertSuccessful();
    expect(TelemetrySessionLabel::count())->toBe(0);

    $this->artisan('telemetry:label', ['phone' => '41990000009', '--condominium' => $this->condo->id, '--remove' => true])->assertFailed();
});
