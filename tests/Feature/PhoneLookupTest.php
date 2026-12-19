<?php

use App\Contracts\WhatsAppProviderInterface;
use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Redis;

/*
| Phone numbers in E.164 and resident lookup by WhatsApp (#38).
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

function sendFromWhatsApp(string $jid, string $text, Condominium $condo, WhatsAppProviderInterface $whatsapp): void
{
    $phone = explode('@', $jid)[0];
    (new ProcessWhatsAppMessage(['phone' => $phone, 'jid' => $jid, 'text' => $text], $condo->id, 'test'))
        ->handle($whatsapp);
}

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->resident = User::factory()->create(['phone_number' => '+5541999998888', 'full_name' => 'Ana']);
    Membership::factory()->resident()->create([
        'user_id' => $this->resident->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => Unit::factory()->create(['condominium_id' => $this->condo->id])->id,
    ]);
    Redis::del('session:554199998888', 'session:5541999998888', 'session:5541000000000');
});

it('finds the resident when the JID lacks the ninth digit', function () {
    $whatsapp = fakeWhatsApp();

    sendFromWhatsApp('554199998888@s.whatsapp.net', 'oi', $this->condo, $whatsapp);

    expect($whatsapp->sent)->not->toBeEmpty()
        ->and($whatsapp->sent[0]['to'])->toBe('554199998888')
        ->and($whatsapp->sent[0]['text'])->not->toContain('Não encontramos');
});

it('stores the JID on first contact', function () {
    sendFromWhatsApp('554199998888@s.whatsapp.net', 'oi', $this->condo, fakeWhatsApp());

    expect($this->resident->fresh()->wa_jid)->toBe('554199998888@s.whatsapp.net');
});

it('finds the resident by the stored JID even if it no longer matches the phone', function () {
    $this->resident->forceFill(['wa_jid' => '5541000000000@s.whatsapp.net'])->save();
    $whatsapp = fakeWhatsApp();

    sendFromWhatsApp('5541000000000@s.whatsapp.net', 'oi', $this->condo, $whatsapp);

    expect($whatsapp->sent[0]['text'])->not->toContain('Não encontramos');
});

it('still answers unknown numbers with the not-found message', function () {
    $whatsapp = fakeWhatsApp();

    sendFromWhatsApp('5521900001111@s.whatsapp.net', 'oi', $this->condo, $whatsapp);

    expect($whatsapp->sent[0]['text'])->toContain('Não encontramos');
});

it('stores phones typed with a mask in E.164', function () {
    $admin = User::factory()->create(['is_super_admin' => true]);

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', [
            'full_name' => 'Bruno',
            'email' => 'bruno@example.com',
            'phone_number' => '(11) 98765-4321',
            'password' => 'Secret#123',
            'password_confirmation' => 'Secret#123',
            'role' => 'syndic',
            'condominium_id' => $this->condo->id,
        ])
        ->assertSuccessful();

    expect(User::where('email', 'bruno@example.com')->value('phone_number'))->toBe('+5511987654321');
});

it('treats the same number typed differently as a duplicate', function () {
    $admin = User::factory()->create(['is_super_admin' => true]);

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', [
            'full_name' => 'Ana de novo',
            'email' => 'ana2@example.com',
            'phone_number' => '(41) 99999-8888',
            'password' => 'Secret#123',
            'password_confirmation' => 'Secret#123',
            'role' => 'syndic',
            'condominium_id' => $this->condo->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone_number');
});

it('rejects an invalid phone with 422', function () {
    $admin = User::factory()->create(['is_super_admin' => true]);

    actingAsJwt($admin)
        ->postJson('/api/v1/user/create', [
            'full_name' => 'Carla',
            'email' => 'carla@example.com',
            'phone_number' => '9999-8888',
            'password' => 'Secret#123',
            'password_confirmation' => 'Secret#123',
            'role' => 'syndic',
            'condominium_id' => $this->condo->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['phone_number' => 'The phone number is not valid.']);
});

it('refuses a phone that is not E.164 at the database level', function () {
    User::factory()->create(['phone_number' => '41999998888']);
})->throws(QueryException::class, 'users_phone_number_e164');
