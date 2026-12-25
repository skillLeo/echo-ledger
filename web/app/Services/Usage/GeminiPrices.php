<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;

/**
 * What Google charges for the Gemini models that write transcripts: US$ per million tokens, each model its own price,
 * and a price can have the day it starts (ai.google.dev/gemini-api/docs/pricing, read 2026-12-25). A finished run is
 * counted by the tokens Google reports (UsageLedger::recordFinal); a check before a run, or a clip, by hour().
 *
 * The price table in Settings holds one Gemini price an hour. While it is the default, these prices count; a price the
 * super admin typed there wins, for every model and with everything in it (follows()).
 */
final class GeminiPrices
{
    /** Audio counts 32 tokens a second. */
    private const AUDIO_TOKENS_PER_HOUR = 115_200;

    /**
     * An hour of speech as the answer: about 9,000 words with the times of each line. An estimate for the checks before a
     * run; the run's own tokens are counted after it.
     */
    private const ANSWER_TOKENS_PER_HOUR = 20_000;

    /**
     * The first day of a price (UTC) => [input, output with thinking], oldest first.
     *
     * Carbon from 12 January 2027: Google then charges 1.25 times the input price for what it writes to its cache, which
     * it does by itself for prompts of 4,096 tokens and more (about two minutes of audio), so the whole input counts so.
     */
    private const PRICES = [
        'gemini-3.1-pro-preview' => ['2026-01-01' => [2.00, 12.00]],
        'gemini-4-carbon' => ['2026-01-01' => [4.00, 20.00], '2027-01-12' => [5.00, 20.00]],
        'gemini-3.6-flash' => ['2026-01-01' => [0.75, 3.75], '2027-01-01' => [1.50, 7.50]],
    ];

    /**
     * US$ per million tokens of [$model] at [$at] (now): [input, output]. A model that is not listed counts as the dearest
     * one, so the monthly limit never counts it too low.
     *
     * @return array{0: float, 1: float}
     */
    public static function perMillion(string $model, ?Carbon $at = null): array
    {
        $day = ($at ?? Carbon::now())->copy()->utc()->toDateString();
        $prices = isset(self::PRICES[$model]) ? [self::PRICES[$model]] : array_values(self::PRICES);
        $now = array_map(function (array $dated) use ($day): array {
            $price = reset($dated);
            foreach ($dated as $from => $next) {
                $price = $from <= $day ? $next : $price;
            }

            return $price;
        }, $prices);

        return [max(array_column($now, 0)), max(array_column($now, 1))];
    }

    /**
     * US$ for a run's tokens as the driver adds them up; null without any (an answer that named none).
     *
     * @param  array{prompt?: int, output?: int, thoughts?: int}  $tokens
     */
    public static function ofTokens(string $model, array $tokens, ?Carbon $at = null): ?float
    {
        $input = max(0, (int) ($tokens['prompt'] ?? 0));
        $output = max(0, (int) ($tokens['output'] ?? 0)) + max(0, (int) ($tokens['thoughts'] ?? 0));
        if ($input === 0) {
            return null;
        }
        [$in, $out] = self::perMillion($model, $at);

        return ($input * $in + $output * $out) / 1_000_000;
    }

    /** US$ an hour of audio is expected to cost on [$model], its answer included. */
    public static function hour(string $model, ?Carbon $at = null): float
    {
        [$in, $out] = self::perMillion($model, $at);

        return round((self::AUDIO_TOKENS_PER_HOUR * $in + self::ANSWER_TOKENS_PER_HOUR * $out) / 1_000_000, 4);
    }

    /** Whether [$entered], the price table's Gemini price, is the default, so that Google's own prices count. */
    public static function follows(float $entered): bool
    {
        return abs($entered - SettingsRepository::DEFAULTS['budget.prices'][SttProviderKey::Gemini->value][SttUseCase::FinalTranscript->value]) < 0.00005;
    }
}
