<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Services\Assist\AssistRoutes;

/**
 * Costs for HTTP mode in micro-dollars, as the relay computes them (services/assist-relay/src/budget.rs and text.rs),
 * from the catalog in config/assist.php (US$ per million tokens):
 *
 * - cost(): what a call cost, from the provider's counts;
 * - bound(): a call's worst case for the budget gate: upper-bound tokens, the cacheable part at the dearer of plain
 *   input and a cache write, the longest answer;
 * - modeEstimate() / modeWorst(): one suggestion in a mode, for the mode choice, from the routes (AssistRoutes) as the
 *   relay prices them.
 */
class Pricing
{
    /** Tokens of a session's context when nothing better is known yet (the rules, a brief, a few lines). */
    public const TYPICAL_CONTEXT_TOKENS = 4000;

    /** Output tokens assumed for one suggestion when estimating (the relay's `expected_output_tokens`). */
    public const EXPECTED_OUTPUT_TOKENS = 160;

    /** About how many tokens [$text] costs: four ASCII characters a token, two for other scripts. */
    public static function estimateTokens(string $text): int
    {
        [$ascii, $other] = self::split($text);

        return intdiv($ascii + 3, 4) + intdiv($other + 1, 2);
    }

    /**
     * An upper bound for [$text]: one token per three ASCII characters, and for every other character its UTF-8 bytes
     * (an Urdu or Arabic letter is two bytes, which no tokenizer splits further), 10 % on top.
     */
    public static function upperTokens(string $text): int
    {
        $ascii = strlen((string) preg_replace('/[^\x00-\x7F]/u', '', $text));
        $otherBytes = strlen($text) - $ascii;
        $tokens = intdiv($ascii + 2, 3) + max(0, $otherBytes);

        return max(1, $tokens + intdiv($tokens + 9, 10));
    }

    /**
     * The price card for a request of [$promptTokens] (the long-context card above its threshold).
     *
     * @return array{input: float, cache_write: float, cache_read: float, output: float}
     */
    public static function price(string $model, int $promptTokens): array
    {
        $spec = (array) config("assist.models.{$model}", []);
        $long = $spec['long_context'] ?? null;
        $card = is_array($long) && $promptTokens > (int) ($long['above_tokens'] ?? PHP_INT_MAX) ? $long : (array) ($spec['price'] ?? []);

        return [
            'input' => (float) ($card['input'] ?? 0), 'cache_write' => (float) ($card['cache_write'] ?? 0),
            'cache_read' => (float) ($card['cache_read'] ?? 0), 'output' => (float) ($card['output'] ?? 0),
        ];
    }

    /**
     * What [$tokens] cost at the dearest model the catalog knows (an attempt on a model it doesn't know).
     *
     * @param  array{input: int, cached: int, written: int, output: int}  $tokens
     */
    public static function dearest(array $tokens): int
    {
        $most = 0;
        foreach (array_keys((array) config('assist.models', [])) as $model) {
            $most = max($most, self::cost((string) $model, $tokens));
        }

        return $most;
    }

    /**
     * The worst case of a request on a route with the provider's server-side fallback: [$model]'s own, or the dearest
     * model's the catalog knows when that is more (a declined answer goes on on another model).
     */
    public static function boundWithFallback(string $model, int $contextTokens, int $cacheable, int $output): int
    {
        $most = self::bound($model, $contextTokens, $cacheable, $output);
        foreach (array_keys((array) config('assist.models', [])) as $other) {
            if ((string) config("assist.models.{$other}.provider", '') === 'anthropic') {
                $most = max($most, self::bound((string) $other, $contextTokens, $cacheable, $output));
            }
        }

        return $most;
    }

    /**
     * What a call cost, from the provider's counts.
     *
     * @param  array{input: int, cached: int, written: int, output: int}  $tokens
     */
    public static function cost(string $model, array $tokens): int
    {
        $price = self::price($model, $tokens['input'] + $tokens['cached'] + $tokens['written']);

        return self::micros($tokens['input'] * $price['input'] + $tokens['cached'] * $price['cache_read']
            + $tokens['written'] * $price['cache_write'] + $tokens['output'] * $price['output']);
    }

    /** A call's worst case: [$contextTokens] upper-bound input, [$cacheable] of it possibly a cache write, [$output] out. */
    public static function bound(string $model, int $contextTokens, int $cacheable, int $output): int
    {
        if (! is_array(config("assist.models.{$model}"))) {
            return PHP_INT_MAX >> 4;
        }
        $price = self::price($model, $contextTokens);
        $cacheable = min($cacheable, $contextTokens);

        return self::micros($cacheable * max($price['input'], $price['cache_write']) + ($contextTokens - $cacheable) * $price['input']
            + $output * $price['output']);
    }

    /**
     * A suggestion's likely cost in [$mode], routes not modes (the relay's `estimate`): the answer route's model on a
     * cold cache with the usual answer, plus a share (`assist.http.upgrade_share`) of one asked again on the mode's Go
     * deeper model (Standard in Balanced, Best in Deep and Max, none in Fast); and while the automatic upgrade is on,
     * that share of the mode's upgrade model too.
     */
    public function modeEstimate(string $mode, ?int $contextTokens = null): int
    {
        $tokens = $contextTokens ?? self::TYPICAL_CONTEXT_TOKENS;
        $share = (float) config('assist.http.upgrade_share', 0.3);
        $one = function (string $model) use ($tokens): int {
            if (! is_array(config("assist.models.{$model}"))) {
                return PHP_INT_MAX >> 4;
            }
            $price = self::price($model, $tokens);

            return self::micros($tokens * $price['input'] + self::EXPECTED_OUTPUT_TOKENS * $price['output']);
        };
        $micros = $one(AssistRoutes::model('answer', AssistRoutes::modeTier($mode)));
        $deeper = self::modeDeeper($mode);
        if ($deeper !== null) {
            $micros += (int) ceil($one($deeper['model']) * $share);
        }
        $upgrade = config("assist.modes.{$mode}.upgrade");
        if ((bool) config('assist.upgrade.automatic', false) && is_string($upgrade)) {
            // Only hard questions go to the upgrade model.
            $micros += (int) ceil($one($upgrade) * $share);
        }

        return $micros;
    }

    /**
     * A suggestion's worst case in [$mode], routes not modes (the relay's `mode_worst`): one answer on the answer route
     * (its model and its fallback can both bill) at its longest, and the mode's Go deeper with its thinking room (on a
     * route with the provider's server-side fallback, at the dearest model the catalog knows when that is more). The
     * longest answer is help now's with the call's [$settings] (SuggestionEngine::answerTokens); without them, with the
     * language line and the widest language's room.
     *
     * @param  array<string, mixed>|null  $settings
     */
    public function modeWorst(string $mode, ?int $contextTokens = null, ?array $settings = null): int
    {
        $tokens = $contextTokens ?? self::TYPICAL_CONTEXT_TOKENS;
        $output = SuggestionEngine::answerTokens(Origin::helpNow(null, ''), $settings ?? ['language_help' => 'on', 'answer_language' => 'urdu']);
        $total = 0;
        foreach (array_filter([AssistRoutes::model('answer', AssistRoutes::modeTier($mode)), AssistRoutes::fallback('answer')], 'is_string') as $model) {
            $total += self::bound($model, $tokens, $tokens, $output);
        }
        $deeper = self::modeDeeper($mode);
        if ($deeper !== null) {
            $total += $deeper['server_fallback']
                ? self::boundWithFallback($deeper['model'], $tokens, $tokens, $deeper['output'])
                : self::bound($deeper['model'], $tokens, $tokens, $deeper['output']);
        }

        return $total;
    }

    /**
     * The Go deeper a mode stands for (the budget ladder steps the deep jobs down first: Best, Standard, then none): its
     * model, what it may write (the visible cap and the thinking room on top, both billed) and whether its route has the
     * provider's server-side fallback.
     *
     * @return array{model: string, output: int, server_fallback: bool}|null
     */
    private static function modeDeeper(string $mode): ?array
    {
        $tier = AssistRoutes::modeTier($mode);
        if ($tier === 'light') {
            return null;
        }
        $model = AssistRoutes::model('deeper', $tier);
        if (! is_array(config("assist.models.{$model}"))) {
            return null;
        }
        $lane = AssistRoutes::lane('deeper', $model);

        return [
            'model' => $model,
            'output' => min((int) config('assist.answers.deeper', 900), $lane['max_output_tokens']) + $lane['thinking_tokens'],
            'server_fallback' => $lane['beta'] !== null,
        ];
    }

    /** @return array{0: int, 1: int} ASCII and other characters */
    private static function split(string $text): array
    {
        $chars = mb_strlen($text, 'UTF-8');
        $other = $chars - strlen((string) preg_replace('/[^\x00-\x7F]/u', '', $text));
        if ($other < 0) {
            $other = 0;
        }

        return [$chars - $other, $other];
    }

    private static function micros(float $value): int
    {
        return is_finite($value) && $value > 0 ? (int) ceil($value) : 0;
    }
}
