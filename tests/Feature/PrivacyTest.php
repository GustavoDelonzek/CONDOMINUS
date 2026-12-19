<?php

use App\Bot\Handlers\OnboardingHandler;
use App\Logging\MaskPhoneNumbers;
use App\Models\Condominium;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/*
| LGPD (#6): public privacy policy with the version the resident
| acknowledges, retention of the bot messages, and phone numbers masked in
| the panel listings and in the application logs. All numbers are fictitious.
*/

function messageLogFor(User $user, Condominium $condo, array $attributes = []): MessageLog
{
    return MessageLog::create(array_merge([
        'condominium_id' => $condo->id,
        'user_id' => $user->id,
        'phone_number' => $user->phone_number,
        'direction' => 'inbound',
        'status' => 'received',
        'content' => 'Oi',
    ], $attributes));
}

/*
|--------------------------------------------------------------------------
| Policy page
|--------------------------------------------------------------------------
*/

it('serves the privacy policy without login, with the version of the notice', function () {
    config(['privacy.notice_version' => '2027-01-v2', 'privacy.policy_updated_at' => '2027-01-05']);

    $this->get('/privacidade')
        ->assertOk()
        ->assertSee('Política de privacidade')
        ->assertSee('Versão 2027-01-v2')
        ->assertSee('05/01/2027')
        ->assertSee('Controlador')
        ->assertSee('Operador')
        ->assertSee('legítimo interesse')
        ->assertSee('12 meses');
});

it('links the bot notice to the policy page', function () {
    expect(config('privacy.policy_url'))->toEndWith('/privacidade')
        ->and(OnboardingHandler::notice())->toContain(config('privacy.policy_url'));
});

/*
|--------------------------------------------------------------------------
| Retention
|--------------------------------------------------------------------------
*/

it('prunes bot messages older than the retention, soft-deleted ones included', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00'));
    $condo = Condominium::factory()->create();
    $user = User::factory()->create(['phone_number' => '+5541900001111']);

    $this->travelTo(CarbonImmutable::parse('2025-12-18 10:00'));
    $old = messageLogFor($user, $condo);
    $oldTrashed = messageLogFor($user, $condo);
    $oldTrashed->delete();

    $this->travelTo(CarbonImmutable::parse('2025-12-20 10:00'));
    $recent = messageLogFor($user, $condo);

    $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00'));
    $this->artisan('model:prune', ['--model' => [MessageLog::class]])->assertSuccessful();

    expect(MessageLog::withTrashed()->pluck('id')->all())->toBe([$recent->id])
        ->and(MessageLog::withTrashed()->find($old->id))->toBeNull();
});

it('follows the configured retention', function () {
    config(['privacy.message_log_retention_months' => 3]);
    $condo = Condominium::factory()->create();
    $user = User::factory()->create(['phone_number' => '+5541900001111']);

    $this->travelTo(now()->subMonths(4));
    messageLogFor($user, $condo);
    $this->travelBack();
    $kept = messageLogFor($user, $condo);

    $this->artisan('model:prune', ['--model' => [MessageLog::class]])->assertSuccessful();

    expect(MessageLog::pluck('id')->all())->toBe([$kept->id]);
});

it('prunes every day', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command, 'model:prune'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * *');
});

/*
|--------------------------------------------------------------------------
| Panel listings
|--------------------------------------------------------------------------
*/

it('masks the resident phone in the occurrence, reservation and message listings', function () {
    $condo = Condominium::factory()->create();
    $resident = User::factory()->create(['phone_number' => '+5541900002222']);
    Occurrence::factory()->create(['condominium_id' => $condo->id, 'user_id' => $resident->id]);
    Reservation::factory()->create(['condominium_id' => $condo->id, 'user_id' => $resident->id]);
    messageLogFor($resident, $condo);
    $client = actingAsSyndic($condo);

    $occurrences = $client->getJson('/api/v1/occurrences')->assertOk();
    $reservations = $client->getJson('/api/v1/reservations')->assertOk();
    $messages = $client->getJson('/api/v1/whatsapp/messages')->assertOk();

    $occurrences->assertJsonPath('data.0.user.phone_masked', '+55 41 9****-2222')
        ->assertJsonMissingPath('data.0.user.phone_number');
    $reservations->assertJsonPath('data.0.user.phone_masked', '+55 41 9****-2222')
        ->assertJsonMissingPath('data.0.user.phone_number');
    $messages->assertJsonPath('data.0.phone_masked', '+55 41 9****-2222')
        ->assertJsonMissingPath('data.0.phone_number');

    foreach ([$occurrences, $reservations, $messages] as $response) {
        expect($response->getContent())->not->toContain('900002222');
    }
});

/*
|--------------------------------------------------------------------------
| Application logs
|--------------------------------------------------------------------------
*/

it('masks phone numbers in the application logs, exceptions included', function () {
    $path = storage_path('logs/privacy-test-'.uniqid().'.log');
    config(['logging.channels.single.path' => $path]);
    Log::forgetChannel('single');

    try {
        Log::channel('single')->warning('Mensagem para +5541900003333 não enviada', [
            'to' => '5541900003333@s.whatsapp.net',
            'old_jid' => '554100003333',
            'list' => ['+5511900004444'],
            'exception' => new RuntimeException('Evolution recusou 5521900005555'),
            'occurrence_id' => '019b1234-5541-7000-8000-554100006666',
        ]);

        $written = File::get($path);
    } finally {
        File::delete($path);
        Log::forgetChannel('single');
    }

    expect($written)
        ->not->toContain('900003333')
        ->not->toContain('00003333@')
        ->not->toContain('554100003333')
        ->not->toContain('900004444')
        ->not->toContain('900005555')
        ->toContain('+55 41 9****-3333')
        ->toContain('+55 11 9****-4444')
        ->toContain('+55 21 9****-5555')
        // Ids are left alone.
        ->toContain('019b1234-5541-7000-8000-554100006666');
});

it('taps every log channel that writes somewhere', function () {
    $channels = collect(config('logging.channels'))
        ->except(['stack', 'null', 'emergency']);

    expect($channels)->not->toBeEmpty();

    foreach ($channels as $name => $channel) {
        expect($channel['tap'] ?? [])->toContain(MaskPhoneNumbers::class);
    }
});
