<?php

declare(strict_types=1);

namespace App\Services\Madad\Costs;

use UnexpectedValueException;

/**
 * The tokens a model's answer says it took, in the ledger's form: `input` is only what was neither read from the cache
 * nor written into it. It reads the whole answer as the company sent it, in one piece or as a stream, and looks at the
 * counts only, never at the words:
 *
 * - Claude: `usage`, where `input_tokens` leaves the cache out. With more than one attempt, each is in `iterations`;
 * - the relay's own report: `cached_input_tokens` and `cache_write_tokens`;
 * - OpenAI and Groq: `prompt_tokens` or `input_tokens` with the cached ones inside;
 * - Gemini: `usageMetadata`, with the cached ones inside and the thinking beside the answer.
 */
final class AnswerTokens
{
    /**
     * @param  list<array{model: string|null, tokens: array{input: int, cached: int, written: int, output: int}}>  $attempts  each is billed; no model: the one that was asked
     * @param  bool  $fast  fast mode was used
     * @param  int  $keptAnHour  how many of the written tokens went into a cache that lasts an hour
     * @param  int  $searches  how often the company searched the web for it
     */
    private function __construct(
        public readonly array $attempts,
        public readonly bool $fast = false,
        public readonly int $keptAnHour = 0,
        public readonly int $searches = 0,
    ) {}

    /** Null when the answer has no counts, or counts that are no whole numbers. */
    public static function of(mixed $answer): ?self
    {
        $body = is_string($answer) ? self::joined($answer) : $answer;
        if (! is_array($body)) {
            return null;
        }
        $model = $body['model'] ?? $body['modelVersion'] ?? null;
        $model = is_string($model) ? $model : null;
        try {
            if (is_array($body['usageMetadata'] ?? null)) {
                return new self([['model' => $model, 'tokens' => self::gemini($body['usageMetadata'])]]);
            }

            return is_array($body['usage'] ?? null) ? self::usage($body['usage'], $model) : null;
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /**
     * The one line every part of Madad writes for a request: `input`, `cached`, `written` and `output` beside its other
     * fields, and where it fits `speed`, `cache` ("1h") and `searches`.
     *
     * @param  array<string, mixed>  $line
     */
    public static function ofLine(array $line): ?self
    {
        if (! isset($line['input']) && ! isset($line['output'])) {
            return null;
        }
        try {
            $tokens = ['input' => self::count($line, 'input'), 'cached' => self::count($line, 'cached'),
                'written' => self::count($line, 'written'), 'output' => self::count($line, 'output')];

            return new self([['model' => null, 'tokens' => $tokens]], ($line['speed'] ?? null) === 'fast',
                ($line['cache'] ?? null) === '1h' ? $tokens['written'] : 0, self::count($line, 'searches'));
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /** @param  array<string, mixed>  $usage */
    private static function usage(array $usage, ?string $model): ?self
    {
        if (isset($usage['prompt_tokens'])) {
            return new self([['model' => $model, 'tokens' => self::withCacheInside($usage, 'prompt_tokens', 'completion_tokens')]]);
        }
        if (isset($usage['input_tokens_details'])) {
            return new self([['model' => $model, 'tokens' => self::withCacheInside($usage, 'input_tokens', 'output_tokens')]]);
        }
        if (! isset($usage['input_tokens']) && ! isset($usage['output_tokens'])) {
            return null;
        }
        $attempts = [['model' => $model, 'tokens' => self::claude($usage)]];
        $iterations = $usage['iterations'] ?? null;
        if (is_array($iterations) && count($iterations) > 1) {
            $attempts = array_map(static fn (mixed $one): array => is_array($one)
                ? ['model' => is_string($one['model'] ?? null) ? $one['model'] : null, 'tokens' => self::claude($one)]
                : throw new UnexpectedValueException, array_values($iterations));
        }

        return new self($attempts, ($usage['speed'] ?? null) === 'fast', self::count($usage, 'cache_creation', 'ephemeral_1h_input_tokens'),
            self::count($usage, 'server_tool_use', 'web_search_requests'));
    }

    /**
     * Claude's names, and the relay's for the same.
     *
     * @param  array<string, mixed>  $usage
     * @return array{input: int, cached: int, written: int, output: int}
     */
    private static function claude(array $usage): array
    {
        return [
            'input' => self::count($usage, 'input_tokens'),
            'cached' => self::count($usage, 'cache_read_input_tokens') + self::count($usage, 'cached_input_tokens'),
            'written' => self::count($usage, 'cache_creation_input_tokens') + self::count($usage, 'cache_write_tokens'),
            'output' => self::count($usage, 'output_tokens'),
        ];
    }

    /**
     * @param  array<string, mixed>  $usage
     * @return array{input: int, cached: int, written: int, output: int}
     */
    private static function withCacheInside(array $usage, string $in, string $out): array
    {
        $all = self::count($usage, $in);
        $cached = min($all, self::count($usage, $in.'_details', 'cached_tokens'));

        return ['input' => $all - $cached, 'cached' => $cached, 'written' => 0, 'output' => self::count($usage, $out)];
    }

    /**
     * @param  array<string, mixed>  $usage
     * @return array{input: int, cached: int, written: int, output: int}
     */
    private static function gemini(array $usage): array
    {
        $all = self::count($usage, 'promptTokenCount');
        $cached = min($all, self::count($usage, 'cachedContentTokenCount'));

        return ['input' => $all - $cached, 'cached' => $cached, 'written' => 0,
            'output' => self::count($usage, 'candidatesTokenCount') + self::count($usage, 'thoughtsTokenCount')];
    }

    /**
     * A count that is left out is none.
     *
     * @param  array<string, mixed>  $usage
     */
    private static function count(array $usage, string $name, ?string $inside = null): int
    {
        $value = $usage[$name] ?? null;
        if ($inside !== null) {
            $value = is_array($value) ? $value[$inside] ?? null : null;
        }

        return match (true) {
            $value === null => 0,
            is_int($value) && $value >= 0 && $value <= CallCosts::MOST => $value,
            default => throw new UnexpectedValueException,
        };
    }

    /**
     * A stream (`data: {...}` lines) as one answer: a count that comes later takes the place of the earlier one.
     *
     * @return array<string, mixed>
     */
    private static function joined(string $stream): array
    {
        $body = [];
        // Not \R: without the u flag it also cuts through letters, such as the Arabic meem.
        foreach (preg_split('/\r\n|\n|\r/', $stream) ?: [] as $line) {
            $event = str_starts_with($line, 'data:') ? json_decode(trim(substr($line, 5)), true) : null;
            if (! is_array($event)) {
                continue;
            }
            $part = $event['message'] ?? $event['response'] ?? $event;
            foreach (is_array($part) ? $part : [] as $name => $value) {
                if (in_array($name, ['usage', 'usageMetadata'], true) && is_array($value)) {
                    $body[$name] = [...$body[$name] ?? [], ...array_filter($value, static fn (mixed $v): bool => $v !== null)];
                } elseif (in_array($name, ['model', 'modelVersion'], true)) {
                    $body[$name] = $value;
                }
            }
        }

        return $body;
    }
}
