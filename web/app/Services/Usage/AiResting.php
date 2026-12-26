<?php

declare(strict_types=1);

namespace App\Services\Usage;

use RuntimeException;

/**
 * A question to the AI that was not sent, or was refused for our account (AiRest). It costs nothing, and it carries
 * neither the company's words nor its error: whoever shows the message shows the calm sentence.
 */
final class AiResting extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(AiRest::AI);
    }
}
