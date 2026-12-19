<?php

namespace App\Logging;

use App\Support\Phone;
use Illuminate\Log\Logger;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\LogRecord;

/**
 * Log channel tap (config/logging.php): no phone number reaches the
 * application logs in full (#6). "+5541999998888" becomes "+55 41 9****-8888".
 */
final class MaskPhoneNumbers
{
    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface
                && ! $handler->getFormatter() instanceof PhoneMaskingFormatter) {
                $handler->setFormatter(new PhoneMaskingFormatter($handler->getFormatter()));

                // Some handlers send the record without the formatter (Slack
                // with attachments uses the raw message and context): mask
                // the record itself too.
                if ($handler instanceof ProcessableHandlerInterface) {
                    $handler->pushProcessor(fn (LogRecord $record) => $record->with(
                        message: Phone::maskInText($record->message),
                        context: self::maskValues($record->context),
                        extra: self::maskValues($record->extra),
                    ));
                }
            }
        }
    }

    /**
     * The strings of a context array, masked; other values (exceptions,
     * objects) are left to the formatter.
     */
    private static function maskValues(array $values): array
    {
        return array_map(fn ($value) => match (true) {
            is_string($value) => Phone::maskInText($value),
            is_array($value) => self::maskValues($value),
            default => $value,
        }, $values);
    }
}
