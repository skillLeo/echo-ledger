<?php

declare(strict_types=1);

namespace App\Services\Usage;

use Anthropic\Core\Exceptions\AnthropicException;

/**
 * A question to the AI that was not sent, or was refused for our account (AiRest). It costs nothing, and it carries
 * neither the company's words nor its error: whoever shows the message shows the calm sentence.
 *
 * It is one of the company's errors, so whoever handles those handles this one too: nobody worked on the question
 * (PaidCall::unworked), and it is asked again later. Who wraps them in an error of their own catches this one first.
 */
final class AiResting extends AnthropicException
{
    public function __construct()
    {
        parent::__construct('');
        // The company's error puts its name before the words.
        $this->message = AiRest::AI;
    }
}
