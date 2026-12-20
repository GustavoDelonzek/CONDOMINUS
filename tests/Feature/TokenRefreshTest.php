<?php

use App\Models\User;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
| #21: POST /v1/refresh trades a token (still valid, or expired but inside
| the refresh window counted from the login) for a new one, in the same
| shape as the login. The old token goes to the blacklist.
*/

/**
 * The `api` guard caches the user and the JWT singleton caches the parsed
 * token; in a test every request shares the same app, so reset both.
 */
function resetJwtState(): void
{
    auth()->forgetGuards();
    JWTAuth::unsetToken();
    app('tymon.jwt')->unsetToken();
}

function refreshWith(string $token)
{
    resetJwtState();

    return test()->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->postJson('/api/v1/refresh');
}

function meWith(string $token)
{
    resetJwtState();

    return test()->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->getJson('/api/v1/me');
}

test('a valid token is refreshed in the same shape as the login', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);

    $response = refreshWith($token)
        ->assertOk()
        ->assertJsonStructure(['status_code', 'user' => ['id', 'email'], 'token'])
        ->assertJsonPath('user.id', $user->id);

    $newToken = $response->json('token');
    expect($newToken)->toBeString()->not->toBe($token);

    meWith($newToken)->assertOk()->assertJsonPath('data.id', $user->id);
});

test('the refreshed token keeps the subject lock of the user model', function () {
    $user = User::factory()->create();
    $newToken = refreshWith(JWTAuth::fromUser($user))->assertOk()->json('token');

    $payload = JWTAuth::setToken($newToken)->getPayload();

    expect($payload->get('prv'))->not->toBeNull()
        ->and($payload->get('sub'))->toBe($user->id);
});

test('an expired token inside the refresh window is refreshed', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);

    $this->travel(config('jwt.ttl') + 5)->minutes();

    meWith($token)->assertUnauthorized();

    $newToken = refreshWith($token)->assertOk()->json('token');

    meWith($newToken)->assertOk();
});

test('a token past the refresh window is rejected', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);

    $this->travel(config('jwt.refresh_ttl') + 1)->minutes();

    refreshWith($token)->assertUnauthorized();
});

test('the refresh window counts from the login, not from the last refresh', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);

    $this->travel(config('jwt.refresh_ttl') - 10)->minutes();
    $newToken = refreshWith($token)->assertOk()->json('token');

    $this->travel(20)->minutes();
    refreshWith($newToken)->assertUnauthorized();
});

test('an invalid token is rejected', function () {
    refreshWith('not.a.token')->assertUnauthorized();
});

test('a request without a token is rejected', function () {
    resetJwtState();

    $this->postJson('/api/v1/refresh')->assertUnauthorized();
});

test('an already used token cannot be refreshed or used again', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);

    $newToken = refreshWith($token)->assertOk()->json('token');

    refreshWith($token)->assertUnauthorized();
    meWith($token)->assertUnauthorized();
    meWith($newToken)->assertOk();
});

test('a token revoked by logout cannot be refreshed', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);

    resetJwtState();
    $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
        ->postJson('/api/v1/logout')
        ->assertOk();

    refreshWith($token)->assertUnauthorized();
});

test('a token of a deleted user cannot be refreshed', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);
    $user->delete();

    refreshWith($token)->assertUnauthorized();
});

test('refresh is throttled per ip', function () {
    foreach (range(1, 20) as $attempt) {
        refreshWith('not.a.token')->assertUnauthorized();
    }

    refreshWith('not.a.token')->assertTooManyRequests();
});
