<?php

use App\Support\Phone;

/*
| Phone normalization (#38). Typed numbers become E.164; WhatsApp JIDs become
| the same canonical form, with the ninth digit of Brazilian mobiles.
*/

it('normalizes numbers typed in different ways', function (string $typed, string $e164) {
    expect(Phone::normalize($typed))->toBe($e164);
})->with([
    'mask with area code' => ['(41) 99999-8888', '+5541999998888'],
    'digits only' => ['11987654321', '+5511987654321'],
    'with country code' => ['+55 21 98765-4321', '+5521987654321'],
    'country code without plus' => ['5571987654321', '+5571987654321'],
    'trunk prefix 0' => ['0 51 98765-4321', '+5551987654321'],
    'landline' => ['(41) 3333-4444', '+554133334444'],
    'foreign number' => ['+351 912 345 678', '+351912345678'],
]);

it('rejects numbers that are not valid', function (string $typed) {
    expect(Phone::normalize($typed))->toBeNull();
})->with([
    'too short' => ['9999-8888'],
    'letters' => ['not a phone'],
    'empty' => [''],
    'mobile missing the ninth digit' => ['(41) 8888-7777'],
]);

it('restores the ninth digit of mobiles coming from WhatsApp', function (string $jid, string $e164) {
    expect(Phone::fromWhatsApp($jid))->toBe($e164);
})->with([
    'Curitiba without 9' => ['554199998888@s.whatsapp.net', '+5541999998888'],
    'Salvador without 9' => ['557187654321@s.whatsapp.net', '+5571987654321'],
    'Manaus without 9' => ['559281234567@s.whatsapp.net', '+5592981234567'],
    'old mobile starting with 6' => ['556261234567', '+5562961234567'],
    'already with 9' => ['5511987654321@s.whatsapp.net', '+5511987654321'],
    'device suffix' => ['5541999998888:12@s.whatsapp.net', '+5541999998888'],
]);

it('leaves landlines and foreign numbers alone', function (string $jid, string $e164) {
    expect(Phone::fromWhatsApp($jid))->toBe($e164);
})->with([
    'landline' => ['554133334444@s.whatsapp.net', '+554133334444'],
    'Portugal' => ['351912345678@s.whatsapp.net', '+351912345678'],
]);

it('gives the same number for the typed and the WhatsApp forms', function () {
    expect(Phone::fromWhatsApp('554199998888@s.whatsapp.net'))
        ->toBe(Phone::normalize('(41) 99999-8888'));
});

it('masks numbers for listings', function (?string $e164, ?string $masked) {
    expect(Phone::mask($e164))->toBe($masked);
})->with([
    'mobile' => ['+5511987651234', '+55 11 9****-1234'],
    'landline' => ['+554133334444', '+55 41 ****-4444'],
    'foreign' => ['+351912345678', '+********5678'],
    'none' => [null, null],
]);
