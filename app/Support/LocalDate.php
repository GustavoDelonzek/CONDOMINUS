<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Dates and times typed by residents, read in the condominium's time zone (#37).
 *
 * The bot used Carbon::createFromFormat('d/m/Y'), which overflows "31/02"
 * into 03/03, and read "14:00" as 14:00 UTC. Here the parsing is strict and
 * every instant is built in the condominium's zone; the database keeps the
 * offset (App\Database\PostgresGrammar).
 */
final class LocalDate
{
    /**
     * "25/12/2026", "25/12/26", "25/12" (next occurrence of that day),
     * "hoje" or "amanhã". Returns the start of that day in $timezone, or
     * null when the text is not a real date. Past dates are returned too:
     * the caller decides how to answer them (see isBeforeToday()).
     */
    public static function parseDate(string $text, string $timezone, ?DateTimeInterface $now = null): ?CarbonImmutable
    {
        $today = self::now($timezone, $now)->startOfDay();
        $text = mb_strtolower(trim($text));

        if ($text === 'hoje') {
            return $today;
        }
        if (in_array($text, ['amanhã', 'amanha'], true)) {
            return $today->addDay();
        }

        if (! preg_match('#^(\d{1,2})[/.-](\d{1,2})(?:[/.-](\d{2}|\d{4}))?$#', $text, $m)) {
            return null;
        }

        $day = (int) $m[1];
        $month = (int) $m[2];
        $year = isset($m[3]) ? (int) $m[3] : $today->year;
        if (isset($m[3]) && strlen($m[3]) === 2) {
            $year += 2000;
        }

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        $date = CarbonImmutable::create($year, $month, $day, 0, 0, 0, $timezone);

        // Without a year, a day already gone means next year: "05/01" typed
        // in December is next January.
        if (! isset($m[3]) && $date->lt($today)) {
            $next = $year + 1;

            return checkdate($month, $day, $next)
                ? CarbonImmutable::create($next, $month, $day, 0, 0, 0, $timezone)
                : null;
        }

        return $date;
    }

    /**
     * "14:00", "14h", "14h30", "9:05" or "14". Returns "HH:MM", or null.
     */
    public static function parseTime(string $text): ?string
    {
        $text = mb_strtolower(trim($text));

        if (! preg_match('/^(\d{1,2})(?:[:h](\d{2}))?h?$/', $text, $m)) {
            return null;
        }

        $hour = (int) $m[1];
        $minute = isset($m[2]) ? (int) $m[2] : 0;

        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * The instant of "$time" (HH:MM) on $date, in $date's time zone.
     */
    public static function at(CarbonImmutable $date, string $time): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return $date->setTime($hour, $minute);
    }

    /**
     * Whether $date (a day in some zone) is before today in that zone.
     */
    public static function isBeforeToday(CarbonImmutable $date, ?DateTimeInterface $now = null): bool
    {
        return $date->lt(self::now($date->getTimezone()->getName(), $now)->startOfDay());
    }

    /**
     * Format an instant for a resident, in the condominium's time zone.
     */
    public static function format(?DateTimeInterface $instant, string $timezone, string $format = 'd/m/Y H:i'): string
    {
        return $instant
            ? CarbonImmutable::instance($instant)->setTimezone($timezone)->format($format)
            : '';
    }

    private static function now(string $timezone, ?DateTimeInterface $now): CarbonImmutable
    {
        return CarbonImmutable::instance($now ?? now())->setTimezone($timezone);
    }
}
