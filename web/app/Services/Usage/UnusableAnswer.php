<?php

declare(strict_types=1);

namespace App\Services\Usage;

use RuntimeException;

/**
 * A model answered, and the answer was paid for, but it cannot be used: declined, cut off at its output limit, or not
 * in the asked form. It carries the answer's tokens, so whoever catches it still writes them to the usage ledger and
 * the limits count them (screen descriptions, project AI, views).
 */
class UnusableAnswer extends RuntimeException
{
    /** @param  array{input_tokens: int, output_tokens: int, model: string}  $usage  none when the answer's tokens are unknown */
    public function __construct(string $message, public readonly array $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'model' => ''])
    {
        parent::__construct($message);
    }

    /**
     * The tokens of [$message] (an Anthropic answer), as the ledger counts them: cached input included.
     *
     * @return array{input_tokens: int, output_tokens: int, model: string}
     */
    public static function usageOf(object $message): array
    {
        return [
            'input_tokens' => $message->usage->inputTokens + (int) $message->usage->cacheReadInputTokens + (int) $message->usage->cacheCreationInputTokens,
            'output_tokens' => $message->usage->outputTokens,
            'model' => (string) $message->model,
        ];
    }
}
