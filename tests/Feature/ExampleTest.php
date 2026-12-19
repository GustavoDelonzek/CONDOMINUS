<?php

test('the api health endpoint returns a successful response', function () {
    $this->getJson('/api/v1')
        ->assertOk()
        ->assertJson(['message' => 'ok']);
});
