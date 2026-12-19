<?php

namespace App\Support;

use libphonenumber\PhoneNumberType;
use Propaganistas\LaravelPhone\PhoneNumber;
use Throwable;

/**
 * Phone numbers in E.164 (#38).
 *
 * Users are stored with the canonical E.164 number, which for Brazilian
 * mobiles always carries the ninth digit (+55 41 9 9999-8888). WhatsApp may
 * still identify older accounts by the eight-digit form (554199998888), so
 * numbers coming from a JID go through fromWhatsApp(), which puts the ninth
 * digit back. Both sides end up in the same form and the lookup is a plain
 * equality.
 */
final class Phone
{
    /**
     * Normalize a number typed by a person ("(41) 99999-8888", "+55 41 ...")
     * to E.164. Numbers without a country code are read as Brazilian.
     * Returns null when the number is not valid.
     */
    public static function normalize(string $raw, string $region = 'BR'): ?string
    {
        try {
            $phone = new PhoneNumber($raw, $region);

            return $phone->isValid() ? $phone->formatE164() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether a valid number may be a mobile (#15). A landline is accepted
     * (WhatsApp Business works on one), but the syndic gets a warning.
     */
    public static function isMobile(string $e164): bool
    {
        try {
            return in_array((new PhoneNumber($e164))->getType(), [
                PhoneNumberType::MOBILE,
                PhoneNumberType::FIXED_LINE_OR_MOBILE,
            ], true);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * An E.164 number for listings, with only the area code and the last
     * four digits visible (#15): "+5511987651234" → "+55 11 9****-1234".
     * The full number is shown only in the detail of the resident.
     */
    public static function mask(?string $e164): ?string
    {
        if ($e164 === null || $e164 === '') {
            return null;
        }

        $digits = preg_replace('/\D/', '', $e164);

        // Brazil: area code, then a mobile (9 + 8 digits) or a landline (8 digits).
        if (preg_match('/^55(\d{2})(9?)\d{4}(\d{4})$/', $digits, $m)) {
            return "+55 {$m[1]} {$m[2]}****-{$m[3]}";
        }

        $visible = substr($digits, -4);

        return '+'.str_repeat('*', max(strlen($digits) - 4, 0)).$visible;
    }

    /**
     * Mask every phone number found in a free text (#6), for the application
     * logs: Brazilian numbers with or without "+" (as in a WhatsApp JID,
     * "5541999998888@s.whatsapp.net"), any other E.164 number with "+" and
     * any number in a WhatsApp JID ("351912345678@s.whatsapp.net").
     * Digits glued to letters or to a "-" (an id, a UUID) are left alone;
     * after a "_" ("user_5541999998888") they are masked.
     */
    public static function maskInText(string $text): string
    {
        return preg_replace_callback(
            '/(?<![A-Za-z0-9+-])(?:\+?55\d{10,11}|\+\d{10,15}|\d{10,15}(?=(?::\d+)?@s\.whatsapp\.net))(?!\d)/',
            fn (array $m) => self::mask($m[0]),
            $text,
        ) ?? $text;
    }

    /**
     * Canonical E.164 number from a WhatsApp JID ("554199998888@s.whatsapp.net")
     * or its bare digits. Brazilian mobiles without the ninth digit get it back;
     * landlines (subscriber starting with 2-5) are left alone.
     */
    public static function fromWhatsApp(string $jid): string
    {
        $user = explode('@', $jid, 2)[0];
        $digits = preg_replace('/\D/', '', explode(':', $user, 2)[0]);

        // 55 + area code (2) + 8-digit subscriber starting with 6-9: an old
        // mobile number, from before the ninth digit became mandatory.
        if (preg_match('/^55([1-9]{2})([6-9]\d{7})$/', $digits, $m)) {
            $digits = "55{$m[1]}9{$m[2]}";
        }

        return '+'.$digits;
    }
}
