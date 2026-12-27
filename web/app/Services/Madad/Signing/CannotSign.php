<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

use RuntimeException;

/** Nothing was signed, made or sent. [$word] is the sentence for whoever pressed, by its key in SignWords. It never holds an address or a code. */
final class CannotSign extends RuntimeException
{
    /** @param  string|null  $field  the field it is about */
    public function __construct(public readonly string $word, public readonly ?string $field = null)
    {
        parent::__construct($word);
    }
}
