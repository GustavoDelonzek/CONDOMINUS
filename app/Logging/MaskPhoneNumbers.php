<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Handler\FormattableHandlerInterface;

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
            }
        }
    }
}
