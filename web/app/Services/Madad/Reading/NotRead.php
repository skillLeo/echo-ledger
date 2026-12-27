<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use RuntimeException;

/** A source was not read. Why is a fixed word: never one of the source, of the answer or of an engine's error. */
final class NotRead extends RuntimeException
{
    /**
     * @param  string  $why  refused | cut | shape | busy | time | money | key | words | limit (at most 24 letters)
     * @param  bool  $later  worth another try by itself
     * @param  bool  $asked  false: nobody has looked at the question, so this was no try of it
     */
    public function __construct(public readonly string $why, public readonly bool $later = false, public readonly bool $asked = true)
    {
        parent::__construct("A source was not read: {$why}.");
    }
}
