<?php

use App\Support\ImageMetadata;
use Tests\Support\ImageFixtures;

/*
| Metadata removed from the photos residents send (#11): EXIF carries the
| GPS position of where the photo was taken.
*/

it('removes EXIF, XMP and comments from a JPEG and keeps the image', function () {
    $original = ImageFixtures::jpeg();
    $clean = ImageMetadata::strip($original, 'image/jpeg');

    expect($original)->toContain(ImageFixtures::GPS)
        ->and($clean)->not->toContain(ImageFixtures::GPS)
        ->not->toContain('Exif')
        ->not->toContain('xmpmeta')
        ->toContain('JFIF')
        ->toContain('ICC_PROFILE')
        ->toEndWith("\x12\x34\x56\xFF\xD9")
        ->and(array_slice(getimagesizefromstring($clean), 0, 2))->toBe([2, 1]);
});

it('removes EXIF and comments between the scans of a progressive JPEG', function () {
    $original = ImageFixtures::progressiveJpeg();
    $clean = ImageMetadata::strip($original, 'image/jpeg');

    expect($original)->toContain(ImageFixtures::GPS)
        ->and($clean)->not->toContain(ImageFixtures::GPS)
        ->not->toContain('Exif')
        ->toContain("\x11\xFF\x00\x22\xFF\xD0\x33")
        ->toContain("\xFF\xC4")
        ->toEndWith("\xFF\xDA\x00\x08\x01\x01\x00\x01\x3F\x00\x44\x55\xFF\xD9")
        ->and(array_slice(getimagesizefromstring($clean), 0, 2))->toBe([2, 1]);
});

it('drops everything after the end of a motion photo JPEG', function () {
    $clean = ImageMetadata::strip(ImageFixtures::motionPhoto(), 'image/jpeg');

    expect($clean)->toBe(ImageMetadata::strip(ImageFixtures::jpeg(), 'image/jpeg'))
        ->not->toContain(ImageFixtures::GPS)
        ->not->toContain('ftyp');
});

it('closes a JPEG whose image data runs to the end without EOI', function () {
    $clean = ImageMetadata::strip(substr(ImageFixtures::jpeg(), 0, -2), 'image/jpeg');

    expect($clean)->toEndWith("\x12\x34\x56\xFF\xD9")
        ->and(array_slice(getimagesizefromstring($clean), 0, 2))->toBe([2, 1]);
});

it('closes a JPEG whose image data ends in a lone FF', function () {
    $clean = ImageMetadata::strip(substr(ImageFixtures::jpeg(), 0, -1), 'image/jpeg');

    expect($clean)->toEndWith("\x12\x34\x56\xFF\xFF\xD9")
        ->not->toContain(ImageFixtures::GPS)
        ->and(array_slice(getimagesizefromstring($clean), 0, 2))->toBe([2, 1]);
});

it('removes eXIf, tEXt and tIME from a PNG and keeps the image', function () {
    $clean = ImageMetadata::strip(ImageFixtures::png(), 'image/png');

    expect($clean)->not->toContain(ImageFixtures::GPS)
        ->not->toContain('tIME')
        ->toContain('IHDR')->toContain('IDAT')->toEndWith("IEND\xAE\x42\x60\x82")
        ->and(imagecreatefromstring($clean))->not->toBeFalse()
        ->and(array_slice(getimagesizefromstring($clean), 0, 2))->toBe([2, 1]);
});

it('removes EXIF and XMP from a WebP and clears their flags', function () {
    $clean = ImageMetadata::strip(ImageFixtures::webp(), 'image/webp');

    expect($clean)->not->toContain(ImageFixtures::GPS)
        ->toContain('VP8L')
        ->and(unpack('V', substr($clean, 4, 4))[1])->toBe(strlen($clean) - 8)
        ->and(ord($clean[20]) & 0x0C)->toBe(0)
        ->and(array_slice(getimagesizefromstring($clean), 0, 2))->toBe([2, 1]);
});

it('refuses bytes that are not a well-formed image of the type', function (string $bytes, string $type) {
    expect(fn () => ImageMetadata::strip($bytes, $type))->toThrow(InvalidArgumentException::class);
})->with([
    'pdf as jpeg' => ['%PDF-1.4 ...', 'image/jpeg'],
    'truncated jpeg' => [substr(ImageFixtures::jpeg(), 0, 30), 'image/jpeg'],
    'png without IEND' => [substr(ImageFixtures::png(), 0, 60), 'image/png'],
    'riff that is not webp' => ['RIFF'.pack('V', 4).'WAVE', 'image/webp'],
    'gif' => ['GIF89a', 'image/gif'],
]);
