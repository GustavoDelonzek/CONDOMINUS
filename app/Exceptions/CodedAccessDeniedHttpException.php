<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** AccessDeniedHttpException with a stable code (#72): existing catches still match. */
final class CodedAccessDeniedHttpException extends AccessDeniedHttpException implements HasErrorCode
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
