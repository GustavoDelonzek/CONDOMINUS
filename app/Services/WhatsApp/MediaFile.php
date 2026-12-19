<?php

namespace App\Services\WhatsApp;

/**
 * The file of a media message, downloaded from the provider (#11).
 * $mimetype is what the provider claims; callers check the bytes.
 */
final class MediaFile
{
    public function __construct(
        public readonly string $contents,
        public readonly ?string $mimetype = null,
        public readonly ?string $fileName = null,
    ) {}

    public function size(): int
    {
        return strlen($this->contents);
    }
}
