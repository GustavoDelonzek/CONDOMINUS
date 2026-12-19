<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Removes the metadata blocks of a JPEG, PNG or WebP image (#11): EXIF
 * (GPS position, camera, date), XMP, comments and text chunks. The pixels
 * are copied as they are, without decoding the image.
 *
 * Done at byte level because the GD in the container is built without
 * JPEG and WebP support, so it cannot re-encode those. The colour profile
 * (ICC) and the JFIF/Adobe headers stay: they decide how colours are drawn
 * and say nothing about the sender. The EXIF orientation goes with the
 * rest; WhatsApp already applies it before sending.
 *
 * Throws InvalidArgumentException when the bytes are not a well-formed
 * image of the given type.
 */
final class ImageMetadata
{
    public static function strip(string $bytes, string $mimeType): string
    {
        return match ($mimeType) {
            'image/jpeg' => self::jpeg($bytes),
            'image/png' => self::png($bytes),
            'image/webp' => self::webp($bytes),
            default => throw new InvalidArgumentException("Unsupported image type {$mimeType}."),
        };
    }

    /**
     * Drops APP1..APP15 segments (EXIF, XMP, IPTC...) and comments,
     * keeping JFIF (APP0), the ICC profile (APP2) and Adobe (APP14).
     * Everything from the start of the scan (SOS) on is image data.
     *
     * Known limit: the bytes after the first SOS are copied unread, so an
     * APPn/COM segment between the scans of a progressive JPEG, or data
     * after EOI (the video of a "motion photo"), would pass. WhatsApp
     * re-encodes the photos it sends and EXIF comes before SOS, so the
     * risk is low; re-encoding would need JPEG in the container's GD.
     */
    private static function jpeg(string $bytes): string
    {
        $length = strlen($bytes);
        if ($length < 4 || substr($bytes, 0, 2) !== "\xFF\xD8") {
            throw new InvalidArgumentException('Not a JPEG.');
        }

        $out = "\xFF\xD8";
        $pos = 2;

        while ($pos < $length) {
            if ($bytes[$pos] !== "\xFF") {
                throw new InvalidArgumentException('Malformed JPEG marker.');
            }
            // Fill bytes before a marker.
            while ($pos < $length && $bytes[$pos] === "\xFF") {
                $pos++;
            }
            if ($pos >= $length) {
                throw new InvalidArgumentException('Truncated JPEG.');
            }

            $marker = ord($bytes[$pos]);
            $start = $pos - 1;
            $pos++;

            // Start of scan or end of image: the rest is image data.
            if ($marker === 0xDA || $marker === 0xD9) {
                return $out.substr($bytes, $start);
            }

            // Markers without a length.
            if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $out .= substr($bytes, $start, 2);

                continue;
            }

            if ($pos + 2 > $length) {
                throw new InvalidArgumentException('Truncated JPEG segment.');
            }
            $segmentLength = unpack('n', substr($bytes, $pos, 2))[1];
            if ($segmentLength < 2 || $pos + $segmentLength > $length) {
                throw new InvalidArgumentException('Malformed JPEG segment.');
            }

            $payload = substr($bytes, $pos + 2, $segmentLength - 2);
            $pos += $segmentLength;

            if (self::keepJpegSegment($marker, $payload)) {
                $out .= substr($bytes, $start, $segmentLength + 2);
            }
        }

        throw new InvalidArgumentException('JPEG without image data.');
    }

    private static function keepJpegSegment(int $marker, string $payload): bool
    {
        return match (true) {
            $marker === 0xFE => false,
            $marker === 0xE0 => true,
            $marker === 0xE2 => str_starts_with($payload, "ICC_PROFILE\0"),
            $marker === 0xEE => str_starts_with($payload, 'Adobe'),
            $marker >= 0xE1 && $marker <= 0xEF => false,
            default => true,
        };
    }

    /** Chunks that carry metadata in a PNG. */
    private const PNG_METADATA = ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'];

    private static function png(string $bytes): string
    {
        $signature = "\x89PNG\r\n\x1A\n";
        if (! str_starts_with($bytes, $signature)) {
            throw new InvalidArgumentException('Not a PNG.');
        }

        $length = strlen($bytes);
        $out = $signature;
        $pos = 8;

        while ($pos + 12 <= $length) {
            $dataLength = unpack('N', substr($bytes, $pos, 4))[1];
            $type = substr($bytes, $pos + 4, 4);
            $chunkLength = $dataLength + 12;

            if ($pos + $chunkLength > $length) {
                throw new InvalidArgumentException('Truncated PNG chunk.');
            }

            if (! in_array($type, self::PNG_METADATA, true)) {
                $out .= substr($bytes, $pos, $chunkLength);
            }
            $pos += $chunkLength;

            if ($type === 'IEND') {
                return $out;
            }
        }

        throw new InvalidArgumentException('PNG without IEND.');
    }

    /** VP8X flags of the chunks removed: EXIF and XMP. */
    private const WEBP_METADATA_FLAGS = 0x08 | 0x04;

    private static function webp(string $bytes): string
    {
        if (strlen($bytes) < 12 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            throw new InvalidArgumentException('Not a WebP.');
        }

        $end = min(strlen($bytes), 8 + unpack('V', substr($bytes, 4, 4))[1]);
        $chunks = '';
        $pos = 12;

        while ($pos + 8 <= $end) {
            $fourcc = substr($bytes, $pos, 4);
            $size = unpack('V', substr($bytes, $pos + 4, 4))[1];
            // Chunks are padded to an even size.
            $chunkLength = 8 + $size + ($size % 2);

            if ($pos + 8 + $size > $end) {
                throw new InvalidArgumentException('Truncated WebP chunk.');
            }

            $chunk = substr($bytes, $pos, $chunkLength);
            $pos += $chunkLength;

            if ($fourcc === 'EXIF' || $fourcc === 'XMP ') {
                continue;
            }
            if ($fourcc === 'VP8X' && $size >= 1) {
                $chunk[8] = chr(ord($chunk[8]) & ~self::WEBP_METADATA_FLAGS);
            }
            $chunks .= $chunk;
        }

        if ($chunks === '') {
            throw new InvalidArgumentException('WebP without image data.');
        }

        return 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
    }
}
