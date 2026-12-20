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
     *
     * The entropy-coded data after each start of scan (SOS) is copied as
     * is, and parsing goes on after it (#76): a progressive JPEG has many
     * scans, with tables (and possibly APPn/COM segments) between them.
     * The output ends at the first end of image (EOI): what follows it,
     * like the video of a "motion photo" or the extra images of an MPF
     * file (each with its own EXIF), is dropped.
     */
    private static function jpeg(string $bytes): string
    {
        $length = strlen($bytes);
        if ($length < 4 || substr($bytes, 0, 2) !== "\xFF\xD8") {
            throw new InvalidArgumentException('Not a JPEG.');
        }

        $out = "\xFF\xD8";
        $pos = 2;
        $scans = false;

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

            // End of image: anything after it is not part of this image.
            if ($marker === 0xD9) {
                return $out."\xFF\xD9";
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

            if ($marker === 0xDA) {
                $scanEnd = self::jpegScanEnd($bytes, $pos);
                $out .= substr($bytes, $pos, $scanEnd - $pos);
                $pos = $scanEnd;
                $scans = true;
            }
        }

        // Image data that runs to the end without an EOI: close it.
        if ($scans) {
            return $out."\xFF\xD9";
        }

        throw new InvalidArgumentException('JPEG without image data.');
    }

    /**
     * Where the entropy-coded data that starts at $pos ends: at the next
     * marker that is not a stuffed 0xFF00 or a restart (RST0..RST7), or
     * at the end of the bytes.
     */
    private static function jpegScanEnd(string $bytes, int $pos): int
    {
        $length = strlen($bytes);

        while (($pos = strpos($bytes, "\xFF", $pos)) !== false && $pos + 1 < $length) {
            $next = ord($bytes[$pos + 1]);
            if ($next !== 0x00 && ($next < 0xD0 || $next > 0xD7)) {
                return $pos;
            }
            $pos += 2;
        }

        return $length;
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
