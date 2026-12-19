<?php

namespace App\Logging;

use App\Support\Phone;
use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * Wraps the formatter of a log handler and masks the phone numbers in what
 * it produces (#6). Working on the formatted output also covers exception
 * messages and stack traces, which the record itself only holds as objects.
 */
final class PhoneMaskingFormatter implements FormatterInterface
{
    public function __construct(private readonly FormatterInterface $inner) {}

    public function format(LogRecord $record): mixed
    {
        return $this->mask($this->inner->format($record));
    }

    public function formatBatch(array $records): mixed
    {
        return $this->mask($this->inner->formatBatch($records));
    }

    private function mask(mixed $output): mixed
    {
        if (is_string($output)) {
            return Phone::maskInText($output);
        }

        if (is_array($output)) {
            return array_map(fn ($value) => $this->mask($value), $output);
        }

        return $output;
    }
}
