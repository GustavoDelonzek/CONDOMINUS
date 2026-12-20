<?php

use App\Models\User;

/*
| #46: API rate limiting. Login is limited per email + IP (5/min) and per IP
| (20/min); the WhatsApp webhook has its own limiter (120/min per instance)
| instead of the generic
| `api` one; every other API route gets `throttle:api`: 300/min per user when
| authenticated (#83), 60/min per IP otherwise.
*/

test('login returns 429 after 5 failed attempts for the same email and ip', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertUnprocessable();
    }

    $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();
});

test('login throttle is per email: another email from the same ip still works', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/v1/login', ['email' => 'someone@example.com', 'password' => 'wrong-password']);
    }

    $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])
        ->assertOk();
});

test('login returns 429 after 20 attempts from the same ip with different emails', function () {
    foreach (range(1, 20) as $attempt) {
        $this->postJson('/api/v1/login', ['email' => "user{$attempt}@example.com", 'password' => 'wrong-password'])
            ->assertUnprocessable();
    }

    $this->postJson('/api/v1/login', ['email' => 'another@example.com', 'password' => 'wrong-password'])
        ->assertTooManyRequests();
});

test('authenticated api routes are throttled at 300 requests per minute per user', function () {
    $client = actingAsJwt(User::factory()->create());

    foreach (range(1, 300) as $attempt) {
        $client->getJson('/api/v1/me')->assertOk();
    }

    $client->getJson('/api/v1/me')->assertTooManyRequests();
});

test('login with a non-string email returns 422, not 500', function () {
    $this->postJson('/api/v1/login', ['email' => ['a', 'b'], 'password' => 'password'])
        ->assertUnprocessable();
});

test('api throttle is per user: another user on the same ip still works', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    foreach (range(1, 300) as $attempt) {
        actingAsJwt($userA)->getJson('/api/v1/me')->assertOk();
    }

    actingAsJwt($userA)->getJson('/api/v1/me')->assertTooManyRequests();

    // The test app reuses the JWT parser and guard (with user A's token)
    // across requests; reset them as a fresh request would.
    app()->forgetInstance('tymon.jwt');
    app('auth')->forgetGuards();

    actingAsJwt($userB)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $userB->id);
});

// Protected routes reject a missing token (401) before the throttle runs, so
// the public health route is used here.
test('unauthenticated api routes are throttled at 60 requests per minute per ip', function () {
    foreach (range(1, 60) as $attempt) {
        $this->getJson('/api/v1')->assertOk();
    }

    $this->getJson('/api/v1')->assertTooManyRequests();
});

test('login keeps its own limits and is not widened by the authenticated api limit', function () {
    $user = User::factory()->create();
    $client = actingAsJwt($user);

    foreach (range(1, 5) as $attempt) {
        $client->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertUnprocessable();
    }

    $client->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();
});

// Unsigned webhook calls get 401 (#8), but the throttle runs before the
// secret check, so they still count: guessing secrets is rate limited too.
test('whatsapp webhook uses its own limiter and is not capped by the api limiter', function () {
    foreach (range(1, 61) as $attempt) {
        $this->postJson('/api/v1/whatsapp/webhook/unknown-instance', [])->assertUnauthorized();
    }

    $response = $this->postJson('/api/v1/whatsapp/webhook/unknown-instance', []);

    $response->assertUnauthorized();
});

test('whatsapp webhook is capped at 120 requests per minute per instance', function () {
    foreach (range(1, 120) as $attempt) {
        $this->postJson('/api/v1/whatsapp/webhook/condo-a', [])->assertUnauthorized();
    }

    $this->postJson('/api/v1/whatsapp/webhook/condo-a', [])->assertTooManyRequests();
});

test('a busy instance does not exhaust the webhook limit of other instances', function () {
    foreach (range(1, 120) as $attempt) {
        $this->postJson('/api/v1/whatsapp/webhook/condo-a', []);
    }

    $this->postJson('/api/v1/whatsapp/webhook/condo-b', [])->assertUnauthorized();
});
