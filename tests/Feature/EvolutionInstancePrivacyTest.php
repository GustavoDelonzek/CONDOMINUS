<?php

use App\Services\WhatsApp\EvolutionApiProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Only new messages to the bot matter: nothing else of the connected phone
// is brought into the Evolution database (#97).

it('creates the instance without groups and without the phone history', function () {
    Http::preventStrayRequests();
    Http::fake(['*/instance/create' => Http::response(['instance' => ['status' => 'connecting']])]);

    (new EvolutionApiProvider)->createInstance('condo-inst');

    Http::assertSent(fn (Request $request) => $request['instanceName'] === 'condo-inst'
        && $request['groupsIgnore'] === true
        && $request['syncFullHistory'] === false);
});

it('keeps the history, contacts and chats of the phone out of the Evolution database', function () {
    $compose = file_get_contents(base_path('docker-compose.yml'));

    // The image turns these on by default; `environment` wins over .env.evolution.
    expect($compose)
        ->toContain('DATABASE_SAVE_DATA_HISTORIC: "false"')
        ->toContain('DATABASE_SAVE_DATA_CONTACTS: "false"')
        ->toContain('DATABASE_SAVE_DATA_CHATS: "false"')
        // The photo of an occurrence is downloaded by the id of the stored message (#11).
        ->toContain('DATABASE_SAVE_DATA_NEW_MESSAGE: "true"');
});
