<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use RuntimeException;

/** What somebody typed for a line is not clear yet. [$note] is the sentence for it in views/agreement/words.php; nothing is guessed. */
final class NotClear extends RuntimeException
{
    public function __construct(public readonly string $note)
    {
        parent::__construct($note);
    }
}
