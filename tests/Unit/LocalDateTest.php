<?php

use App\Support\LocalDate;
use Carbon\CarbonImmutable;

/*
| Dates and times typed by residents, in the condominium's zone (#37).
*/

const SP = 'America/Sao_Paulo';

function spNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-12-19 10:00', SP);
}

it('reads real dates in several formats', function (string $typed, string $expected) {
    expect(LocalDate::parseDate($typed, SP, spNow())?->format('Y-m-d'))->toBe($expected);
})->with([
    'full year' => ['25/12/2026', '2026-12-25'],
    'two-digit year' => ['25/12/26', '2026-12-25'],
    'single digits' => ['5/1/2027', '2027-01-05'],
    'dashes' => ['25-12-2026', '2026-12-25'],
    'without year, still ahead' => ['25/12', '2026-12-25'],
    'without year, already gone' => ['05/01', '2027-01-05'],
    'leap day' => ['29/02/2028', '2028-02-29'],
    'today' => ['hoje', '2026-12-19'],
    'tomorrow' => ['amanhã', '2026-12-20'],
    'tomorrow without accent' => ['Amanha', '2026-12-20'],
]);

it('rejects dates that do not exist', function (string $typed) {
    expect(LocalDate::parseDate($typed, SP, spNow()))->toBeNull();
})->with([
    '31 February' => ['31/02/2027'],
    '29 February of a common year' => ['29/02/2027'],
    'month 13' => ['10/13/2026'],
    'day zero' => ['00/12/2026'],
    'text' => ['sábado'],
    'time instead of date' => ['14:00'],
]);

it('returns the start of the day in the condominium zone', function () {
    $date = LocalDate::parseDate('25/12/2026', SP, spNow());

    expect($date->getTimezone()->getName())->toBe(SP)
        ->and($date->format('H:i'))->toBe('00:00');
});

it('uses the condominium zone to decide what today is', function () {
    // 01:00 UTC on the 20th is still 22:00 on the 19th in Sao Paulo.
    $now = CarbonImmutable::parse('2026-12-20 01:00', 'UTC');

    expect(LocalDate::parseDate('hoje', SP, $now)->format('Y-m-d'))->toBe('2026-12-19');
});

it('tells past days apart from today', function () {
    expect(LocalDate::isBeforeToday(CarbonImmutable::parse('2026-12-18', SP), spNow()))->toBeTrue()
        ->and(LocalDate::isBeforeToday(CarbonImmutable::parse('2026-12-19', SP), spNow()))->toBeFalse();
});

it('reads times in several formats', function (string $typed, string $expected) {
    expect(LocalDate::parseTime($typed))->toBe($expected);
})->with([
    ['14:00', '14:00'],
    ['9:05', '09:05'],
    ['14h', '14:00'],
    ['14h30', '14:30'],
    ['14', '14:00'],
    ['00:00', '00:00'],
]);

it('rejects times that do not exist', function (string $typed) {
    expect(LocalDate::parseTime($typed))->toBeNull();
})->with(['24:00', '14:60', '2pm', '14:0', '', 'meio-dia']);

it('builds the instant in the condominium zone', function () {
    $start = LocalDate::at(CarbonImmutable::parse('2026-12-19', SP), '14:00');

    expect($start->utc()->format('Y-m-d H:i'))->toBe('2026-12-19 17:00');
});

it('crosses the day boundary when converting late hours to UTC', function () {
    $start = LocalDate::at(CarbonImmutable::parse('2026-12-19', SP), '22:30');

    expect($start->utc()->format('Y-m-d H:i'))->toBe('2026-12-20 01:30');
});

it('formats a stored instant in the condominium zone', function () {
    $stored = CarbonImmutable::parse('2026-12-19 17:00', 'UTC');

    expect(LocalDate::format($stored, SP))->toBe('19/12/2026 14:00')
        ->and(LocalDate::format(null, SP))->toBe('');
});
