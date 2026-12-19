<?php

use App\Support\ProtocolNumber;

/*
| Short protocols typed by residents (#35).
*/

it('reads protocols typed in different ways', function (string $typed, ?string $kind, int $number) {
    expect(ProtocolNumber::parse($typed))->toBe([$kind, $number]);
})->with([
    'canonical' => ['OC-42', 'OC', 42],
    'lowercase' => ['oc-42', 'OC', 42],
    'no dash' => ['rs17', 'RS', 17],
    'with hash' => ['#RS-17', 'RS', 17],
    'with space' => ['oc 42', 'OC', 42],
    'leading zeros' => ['OC-0042', 'OC', 42],
    'bare number' => ['42', null, 42],
    'bare with hash' => ['#7', null, 7],
]);

it('rejects text that is not a protocol', function (string $typed) {
    expect(ProtocolNumber::parse($typed))->toBeNull();
})->with([
    'uuid' => ['0b6f4c1e-8d6b-4c55-9a43-2f0e1a7c9b10'],
    'other prefix' => ['XX-42'],
    'zero' => ['OC-0'],
    'words' => ['meu pedido'],
    'empty' => [''],
]);

it('formats a protocol', function () {
    expect(ProtocolNumber::format(ProtocolNumber::RESERVATION, 17))->toBe('RS-17');
});
