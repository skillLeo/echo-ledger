<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use RuntimeException;

/** The rules of a page say no, and nothing was changed. */
final class Refused extends RuntimeException
{
    public function __construct(public readonly Reason $reason)
    {
        parent::__construct($reason->value);
    }
}
