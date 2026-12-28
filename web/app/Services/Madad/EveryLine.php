<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SourceDevice;
use App\Models\Device;

/**
 * Who translates each finished line of a call: the engine that hears it, or a model that is named here, for every line and not
 * only for a doubtful one. One setting says it (MADAD_TRANSLATES, config madad.MX-59), and nothing of it is there without it:
 * no row on Engines for calls, no right in a ticket, no question the relay may ask.
 *
 * A person has it only with a switch of its own (`md_every_line`). And a named model is asked only while its row in Engines is open
 * like any other: our page names the company, its key is there, an admin switched it on. When it is late or down, the translation of the engine that hears stays. The setting may name a second model
 * behind a comma: both get each line at the same moment, and the second one stands in where the first is late, down or not right.
 *
 * A direction may have its own, behind a semicolon: `gpt-6-luna; ar-en ar-ur ur-ar=claude-sonnet-5-6`. Every other one has the models
 * without a direction, and where none is named, or only `soniox`, the engine that hears translates.
 */
final class EveryLine
{
    /** The right in a ticket, and the row in what the relay may ask. */
    public const ID = 'every_line';

    /** Nobody is asked: the engine that hears translates while it writes. */
    public const EAR = 'soniox';

    /** One for every line, and one that stands in for it. */
    private const MOST_MODELS = 2;

    /** The languages of a call. */
    private const LANGUAGES = ['en', 'ar', 'ur'];

    /**
     * Whether the app on [$device] shows what comes with it: that a translation has changed since somebody read it, and that a simpler
     * translator goes on. The phone drops both messages until it has the mark, and a changed number that nobody is told of is worse than
     * the translation of the engine that hears.
     */
    public static function isShownOn(Device $device): bool
    {
        return $device->platform->sourceDevice() === SourceDevice::Desktop;
    }

    /** @return list<string> all the models that the setting names, those for every line first */
    public static function models(): array
    {
        $named = self::named();

        return array_values(array_unique(array_merge($named['models'], ...array_values($named['by_direction']))));
    }

    /**
     * Who gets a line, the first one first: `models` for every direction that `by_direction` does not have. A setting with a direction that
     * is none, or that stands there twice, names nobody: nobody shall believe that another one translates than does.
     *
     * @return array{models: list<string>, by_direction: array<string, list<string>>}
     */
    public static function named(): array
    {
        $nobody = ['models' => [], 'by_direction' => []];
        $setting = config('madad.MX-59.translates');
        $named = $nobody;
        $is_said = false;
        foreach (is_string($setting) ? explode(';', $setting) : [] as $part) {
            if (trim($part) === '') {
                continue;
            }
            $sides = explode('=', $part);
            $models = self::list(end($sides));
            if (count($sides) === 1 && ! $is_said) {
                [$named['models'], $is_said] = [$models, true];

                continue;
            }
            $directions = preg_split('/\s+/', $sides[0], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($sides) !== 2 || $directions === []) {
                return $nobody;
            }
            foreach ($directions as $direction) {
                [$from, $to] = [...explode('-', $direction, 2), ''];
                if ($from === $to || array_diff([$from, $to], self::LANGUAGES) !== [] || isset($named['by_direction'][$direction])) {
                    return $nobody;
                }
                $named['by_direction'][$direction] = $models;
            }
        }

        return $named;
    }

    /** @return list<string> */
    private static function list(string $names): array
    {
        return array_slice(array_values(array_unique(array_diff(array_map(trim(...), explode(',', $names)), ['', self::EAR]))), 0, self::MOST_MODELS);
    }

    /**
     * What Engines has to know about a named model that is asked nothing else in a call.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function facts(): array
    {
        return array_filter(array_intersect_key((array) config('madad.MX-59.models'), array_flip(self::models())), is_array(...));
    }

    /** Its text, with these three places in it, and `<line>`, where the line stands. */
    private const PLACES = ['{from}', '{to}', '{into}', '<line>'];

    /** What an example has: the sentence in each language, and in Arabic as it is said and as it is written. */
    private const EXAMPLE = ['en', 'ar_said', 'ar', 'ur'];

    /** The most letters of a question, all its parts together. */
    private const MOST_LETTERS = 6_000;

    /**
     * What the model is told, when a file is named for it (MADAD_TRANSLATES_QUESTION): the same shape as the question that the relay has
     * itself (services/madad-translate/data/every_line_question.json and every_line_question_long.json). It is for the first model of
     * those for every line, in each direction where that one is asked.
     * null: no file is named, so the relay's own one is asked. false: the file is none, and then no model is asked: nobody shall believe
     * that he tries another question than he does.
     *
     * @return array{text: string, into: array<string, string>, rules?: array<string, string>, text_into_english?: string, to_whom?: bool, when_known?: string, when_not_known?: string, last?: string, examples?: array{about: string, rows: list<array<string, string|list<string>>>}}|false|null
     */
    public static function question(): array|false|null
    {
        $file = config('madad.MX-59.question');
        if ($file === null || $file === '') {
            return null;
        }
        $read = is_string($file) && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $is_text = static fn (mixed $one): bool => is_string($one) && trim($one) !== '';
        $is_whole = static fn (mixed $text): bool => $is_text($text) && array_filter(self::PLACES, static fn (string $place): bool => ! str_contains($text, $place)) === [];
        $by_language = static fn (mixed $rows): bool => is_array($rows) && $rows !== [] && array_filter($rows, $is_text) === $rows;
        $is_example = static fn (mixed $row): bool => is_array($row) && array_filter(self::EXAMPLE, static fn (string $key): bool => ! $is_text($row[$key] ?? null)) === []
            && (! array_key_exists('who', $row) || $is_text($row['who']))
            && (! array_key_exists('into', $row) || ($by_language($row['into']) && array_is_list($row['into'])));
        $has = [
            'text' => $is_whole,
            'into' => $by_language,
            'rules' => static fn (mixed $rules): bool => $by_language($rules) && is_string($read['text']) && str_contains($read['text'], '{rules}'),
            'text_into_english' => $is_whole,
            'to_whom' => is_bool(...),
            'when_known' => $is_text,
            'when_not_known' => $is_text,
            'last' => $is_text,
            'examples' => static fn (mixed $all): bool => is_array($all) && $is_text($all['about'] ?? null) && is_array($all['rows'] ?? null) && array_is_list($all['rows'])
                && array_filter($all['rows'], $is_example) === $all['rows'],
        ];
        if (! is_array($read) || ! isset($read['text'], $read['into'])) {
            return false;
        }
        $question = array_filter(array_intersect_key($read, $has), static fn (mixed $part): bool => $part !== null);
        $wrong = array_filter($question, static fn (mixed $part, string $name): bool => ! $has[$name]($part), ARRAY_FILTER_USE_BOTH);
        $letters = 0;
        array_walk_recursive($question, static function (mixed $part) use (&$letters): void {
            $letters += is_string($part) ? mb_strlen($part) : 0;
        });

        return $wrong === [] && $letters <= self::MOST_LETTERS ? $question : false;
    }

    /**
     * The wait for a line, and the most of one call. A line goes to [$models] models at the most, each is a question, and one purse pays all:
     * the larger of the two, for the ticket says which one a call has (Spending::ofTranslator).
     *
     * @return array{timeout_ms: mixed, most_asks: mixed, most_cents: mixed}
     */
    public static function limits(int $models = 1): array
    {
        $all = (array) config('madad.MX-59');
        $asks = $all['most_asks'] ?? null;

        // No kind may ask more than MAX_ASKS, and three hours of talk are 2,250 lines: two models have enough with that.
        $asks = is_int($asks) && $models > 1 ? max($asks, min($asks * $models, AiSteps::MAX_ASKS)) : $asks;

        return ['timeout_ms' => $all['timeout_ms'] ?? null, 'most_asks' => $asks, 'most_cents' => Spending::translatorMost()['ar_ur']];
    }
}
