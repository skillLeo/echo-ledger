<?php

declare(strict_types=1);

namespace App\Services\Assist\Http\Ai;

use App\Services\Assist\AssistModels;
use App\Services\Assist\Http\Prompt\Prompt;

/**
 * One streaming completion asked of a model: the prompt's segments, the model's catalog entry (provider, options and
 * its first-token timeout) and the answer's limit; on a route (`AssistRoutes::lane`), the route's options, timeout and
 * beta headers instead.
 */
final readonly class ModelRequest
{
    /**
     * @param  array<string, mixed>  $options  the model's `options` from the catalog (or its route's), passed on as they are
     * @param  list<string>  $betas  the provider's beta headers the options need (server-side fallback)
     */
    public function __construct(
        public string $model,
        public string $provider,
        public Prompt $prompt,
        public int $maxOutputTokens,
        public array $options,
        public float $firstTokenSeconds,
        public float $stallSeconds,
        public array $betas = [],
    ) {}

    /**
     * The request for [$model] from the catalog (config/assist.php): the model's plain options and its own first-token
     * timeout, whatever thinking level the card shows. Live answers never think (contract 1.9.0-t, the relay's
     * spawn_attempt); the catalog's per-level `thinking` options are for admin tests only.
     */
    public static function for(string $model, Prompt $prompt, int $maxOutputTokens): self
    {
        $spec = AssistModels::spec($model) ?? [];

        return new self(
            $model,
            (string) ($spec['provider'] ?? 'anthropic'),
            $prompt,
            $maxOutputTokens,
            (array) ($spec['options'] ?? []),
            self::firstTokenMs($model) / 1000,
            ((int) config('assist.http.stall_timeout_ms', 10000)) / 1000,
        );
    }

    /**
     * The request for [$model] on a route's [$lane] (AssistRoutes::lane): the route's options on top of the model's,
     * the route's first-token timeout when it sets one, and the beta header its server-side fallback needs.
     *
     * @param  array{options: array<string, mixed>, first_token_ms: int|null, beta: string|null}  $lane
     */
    public static function onLane(string $model, Prompt $prompt, int $maxOutputTokens, array $lane): self
    {
        $plain = self::for($model, $prompt, $maxOutputTokens);

        return new self(
            $model,
            $plain->provider,
            $prompt,
            $maxOutputTokens,
            $lane['options'],
            $lane['first_token_ms'] !== null ? $lane['first_token_ms'] / 1000 : $plain->firstTokenSeconds,
            $plain->stallSeconds,
            $lane['beta'] !== null ? [$lane['beta']] : [],
        );
    }

    /** How long [$model] may take to its first token, in milliseconds. */
    public static function firstTokenMs(string $model): int
    {
        return (int) (AssistModels::spec($model)['first_token_timeout_ms'] ?? 5000);
    }
}
