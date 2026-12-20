<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** UnprocessableEntityHttpException with a stable code (#72): existing catches still match. */
final class CodedUnprocessableEntityHttpException extends UnprocessableEntityHttpException implements HasErrorCode
{
    public function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
