<?php

namespace App\Exceptions;

/** An exception that names its own ApiErrorCode (#72). */
interface HasErrorCode
{
    public function errorCode(): string;
}
