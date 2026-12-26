<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

use RuntimeException;

/** Nothing was sent. [$word] is the sentence for the owner, by its key in resources/views/madad/send/words.php. */
final class CannotSend extends RuntimeException
{
    /** @param  string|null  $field  the field it is about */
    public function __construct(public readonly string $word, public readonly ?string $field = null)
    {
        parent::__construct($word);
    }
}
