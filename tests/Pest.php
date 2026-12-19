<?php

use App\Contracts\WhatsAppProviderInterface;
use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests run against PostgreSQL (database `condominus_test`) and Redis
| (separate logical databases), configured in phpunit.xml. RefreshDatabase
| migrates once and wraps every test in a transaction.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Authenticate the request as a user via a real JWT (guard `api`).
 */
function actingAsJwt(User $user, array $headers = []): TestCase
{
    $token = JWTAuth::fromUser($user);

    return test()->withHeaders(array_merge([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ], $headers));
}

/**
 * Authenticate as an active syndic of the given condominium and send the
 * `X-Condo-Id` header. Creates the user (if not given) and the membership.
 */
function actingAsSyndic(Condominium $condo, ?User $user = null): TestCase
{
    $user ??= User::factory()->create();

    Membership::factory()->syndic()->create([
        'user_id' => $user->id,
        'condominium_id' => $condo->id,
    ]);

    return actingAsJwt($user, ['X-Condo-Id' => $condo->id]);
}

/**
 * WhatsApp provider that records what the bot sends instead of calling the API.
 */
function fakeWhatsApp(): WhatsAppProviderInterface
{
    return new class implements WhatsAppProviderInterface
    {
        public array $sent = [];

        public function extractPayloadData(array $payload): ?array
        {
            return null;
        }

        public function sendMessage(string $instance, string $to, string $text): void
        {
            $this->sent[] = ['to' => $to, 'text' => $text];
        }

        public function createInstance(string $instance): array
        {
            return [];
        }

        public function getConnectionState(string $instance): string
        {
            return 'open';
        }

        public function getQrCode(string $instance): ?string
        {
            return null;
        }

        public function setWebhook(string $instance, string $url): void {}
    };
}

/**
 * Run the bot job synchronously for a message coming from $jid.
 */
function sendFromWhatsApp(string $jid, string $text, Condominium $condo, WhatsAppProviderInterface $whatsapp): void
{
    $phone = explode('@', $jid)[0];
    (new ProcessWhatsAppMessage(['phone' => $phone, 'jid' => $jid, 'text' => $text], $condo->id, 'test'))
        ->handle($whatsapp);
}
