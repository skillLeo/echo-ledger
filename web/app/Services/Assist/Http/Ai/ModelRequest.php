<?php

declare(strict_types=1);

namespace App\Services\Assist\Http\Ai;

use App\Services\Assist\Http\Prompt\Prompt;

/**
 * One streaming completion asked of a model: the prompt's segments, the model's catalog entry (provider, options and
 * its first-token timeout) and the answer's limit.
 */
final readonly class ModelRequest
{
    /**
     * @param  array<string, mixed>  $options  the model's `options` from the catalog, passed on as they are
     */
    public function __construct(
        public string $model,
        public string $provider,
        public Prompt $prompt,
        public int $maxOutputTokens,
        public array $options,
        public float $firstTokenSeconds,
        public float $stallSeconds,
    ) {}

    /**
     * The request for [$model] from the catalog (config/assist.php), at the card's thinking level: the model's options,
     * with that level's own entries on top (`thinking`; Less is the plain options), as the relay's `options_for`; and
     * the level's room (more output tokens, longer to the first token), as the relay's.
     */
    public static function for(string $model, Prompt $prompt, int $maxOutputTokens, string $thinking = 'less'): self
    {
        $spec = (array) config("assist.models.{$model}", []);
        $options = [...(array) ($spec['options'] ?? []), ...(array) ($spec['thinking'][$thinking] ?? [])];
        $room = self::room($thinking);

        return new self(
            $model,
            (string) ($spec['provider'] ?? 'anthropic'),
            $prompt,
            $maxOutputTokens + $room['output_tokens'],
            $options,
            self::firstTokenMs($model, $thinking) / 1000,
            ((int) config('assist.http.stall_timeout_ms', 10000)) / 1000,
        );
    }

    /**
     * A thinking level's extra room (config assist.thinking.room); none at Less.
     *
     * @return array{first_token_ms: int, output_tokens: int}
     */
    public static function room(string $thinking): array
    {
        $room = (array) config("assist.thinking.room.{$thinking}", []);

        return ['first_token_ms' => (int) ($room['first_token_ms'] ?? 0), 'output_tokens' => (int) ($room['output_tokens'] ?? 0)];
    }

    /** How long [$model] may take to its first token at [$thinking], in milliseconds. */
    public static function firstTokenMs(string $model, string $thinking): int
    {
        return (int) config("assist.models.{$model}.first_token_timeout_ms", 5000) + self::room($thinking)['first_token_ms'];
    }
}
