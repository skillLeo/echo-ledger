<?php

declare(strict_types=1);

namespace App\Services\Screens;

use RuntimeException;

/**
 * Claude answered, and the answer was paid for, but it cannot be used (declined, cut off, or not in the asked form).
 * It carries the answer's tokens so the screen is still billed and counts towards the month's limit.
 */
final class UnusableAnswer extends RuntimeException
{
    /** @param  array{input_tokens: int, output_tokens: int, model: string}  $usage */
    public function __construct(string $message, public readonly array $usage)
    {
        parent::__construct($message);
    }
}
