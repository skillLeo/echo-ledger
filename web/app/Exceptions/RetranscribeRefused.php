<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A transcribe-again request that cannot be done as asked (Re-transcribe, Improve, its stop, a switch of versions), with
 * the API's error code. A RuntimeException, so the console's handlers keep catching it; the API catches only this, so a
 * database error is never answered as a refusal with its SQL.
 */
final class RetranscribeRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
