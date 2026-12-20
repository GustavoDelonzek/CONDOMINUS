<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** NotFoundHttpException with a stable code (#72): existing catches still match. */
final class CodedNotFoundHttpException extends NotFoundHttpException implements HasErrorCode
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
