<?php

namespace Tests\Support;

/**
 * Small images carrying metadata, built byte by byte (#11): the GD in the
 * container cannot write JPEG or WebP. Each one has a fake GPS position in
 * its metadata, the string tests look for after stripping.
 */
final class ImageFixtures
{
    public const GPS = 'GPS -25.4284,-49.2733';

    /** 2x1 JPEG with JFIF, EXIF (with GPS), XMP, a comment and an ICC profile. */
    public static function jpeg(): string
    {
        return "\xFF\xD8"
            .self::jpegSegment(0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0")
            .self::jpegSegment(0xE1, "Exif\0\0MM\0*".self::GPS)
            .self::jpegSegment(0xE1, 'http://ns.adobe.com/xap/1.0/'."\0<x:xmpmeta>".self::GPS.'</x:xmpmeta>')
            .self::jpegSegment(0xE2, "ICC_PROFILE\0\x01\x01profile")
            .self::jpegSegment(0xFE, 'Comentario '.self::GPS)
            // SOF0: 8 bits, height 1, width 2, one component.
            .self::jpegSegment(0xC0, "\x08".pack('n', 1).pack('n', 2)."\x01\x01\x11\x00")
            .self::jpegSegment(0xDA, "\x01\x01\x00\x00\x3F\x00")
            ."\x12\x34\x56"
            ."\xFF\xD9";
    }

    /**
     * 2x1 progressive JPEG (#76) whose scans carry stuffed bytes (FF 00)
     * and a restart marker, with a Huffman table, an EXIF segment and a
     * comment between the scans.
     */
    public static function progressiveJpeg(): string
    {
        return "\xFF\xD8"
            .self::jpegSegment(0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0")
            // SOF2: progressive, 8 bits, height 1, width 2, one component.
            .self::jpegSegment(0xC2, "\x08".pack('n', 1).pack('n', 2)."\x01\x01\x11\x00")
            .self::jpegSegment(0xDA, "\x01\x01\x00\x00\x00\x00")
            ."\x11\xFF\x00\x22\xFF\xD0\x33"
            .self::jpegSegment(0xC4, "\x10".str_repeat("\x00", 16))
            .self::jpegSegment(0xE1, "Exif\0\0MM\0*".self::GPS)
            .self::jpegSegment(0xFE, 'Comentario '.self::GPS)
            .self::jpegSegment(0xDA, "\x01\x01\x00\x01\x3F\x00")
            ."\x44\x55"
            ."\xFF\xD9";
    }

    /**
     * A "motion photo" (#76): the JPEG followed by a second image with its
     * own EXIF (as in MPF) and by the video, all after the first EOI.
     */
    public static function motionPhoto(): string
    {
        return self::jpeg()
            ."\xFF\xD8".self::jpegSegment(0xE1, "Exif\0\0MM\0*".self::GPS)."\xFF\xD9"
            ."\0\0\0\x18ftypmp42".'video '.self::GPS;
    }

    /** 2x1 PNG (drawn by GD) with eXIf, tEXt and tIME chunks before the pixels. */
    public static function png(): string
    {
        $image = imagecreatetruecolor(2, 1);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();

        // Right after the 8-byte signature and the 25-byte IHDR chunk.
        $metadata = self::pngChunk('eXIf', 'MM'.self::GPS)
            .self::pngChunk('tEXt', "Comment\0".self::GPS)
            .self::pngChunk('tIME', "\x07\xEA\x0C\x13\x0A\x00\x00");

        return substr($png, 0, 33).$metadata.substr($png, 33);
    }

    /** 2x1 WebP (extended format) with EXIF and XMP chunks flagged in VP8X. */
    public static function webp(): string
    {
        // Flags: EXIF (0x08) and XMP (0x04); canvas 2x1 (stored minus one).
        $vp8x = self::riffChunk('VP8X', "\x0C\0\0\0"."\x01\0\0"."\0\0\0");
        $chunks = $vp8x
            .self::riffChunk('VP8L', "\x2F\x01\x00\x00\x00")
            .self::riffChunk('EXIF', 'MM'.self::GPS)
            .self::riffChunk('XMP ', '<x:xmpmeta>'.self::GPS.'</x:xmpmeta>');

        return 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
    }

    private static function jpegSegment(int $marker, string $payload): string
    {
        return "\xFF".chr($marker).pack('n', strlen($payload) + 2).$payload;
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    private static function riffChunk(string $fourcc, string $data): string
    {
        return $fourcc.pack('V', strlen($data)).$data.(strlen($data) % 2 ? "\0" : '');
    }
}
