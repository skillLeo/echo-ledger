<?php

declare(strict_types=1);

namespace App\Services\Madad;

/**
 * Who translates each finished line of a call: the engine that hears it, or a model that is named here, for every line and not
 * only for a doubtful one. One setting says it (MADAD_TRANSLATES, config madad.MX-59), and nothing of it is there without it:
 * no row on Engines for calls, no right in a ticket, no question the relay may ask.
 *
 * A named model is asked only while its row in Engines is open like any other: our page names the company, its key is there, an
 * admin switched it on. When it is late or down, the translation of the engine that hears stays.
 */
final class EveryLine
{
    /** The right in a ticket, and the row in what the relay may ask. */
    public const ID = 'every_line';

    /** Nobody is asked: the engine that hears translates while it writes. */
    public const EAR = 'soniox';

    /** The model that the setting names, or null. */
    public static function model(): ?string
    {
        $named = config('madad.MX-59.translates');
        $named = is_string($named) ? trim($named) : '';

        return in_array($named, ['', self::EAR], true) ? null : $named;
    }

    /**
     * What Engines has to know about the named model when it asks nothing else in a call.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function facts(): array
    {
        $model = self::model();
        $facts = $model === null ? null : ((array) config('madad.MX-59.models'))[$model] ?? null;

        return is_array($facts) ? [$model => $facts] : [];
    }

    /** Its text, with these three places in it, and `<line>`, where the line stands. */
    private const PLACES = ['{from}', '{to}', '{into}', '<line>'];

    /** The most letters of a question, all its parts together. */
    private const MOST_LETTERS = 6_000;

    /**
     * What the model is told, when a file is named for it (MADAD_TRANSLATES_QUESTION): the same shape as the question that the relay has
     * itself (services/madad-translate/data/every_line_question.json). null: no file is named, so the relay's own one is asked. false:
     * the file is none, and then no model is asked: nobody shall believe that he tries another question than he does.
     *
     * @return array{text: string, into: array<string, string>}|false|null
     */
    public static function question(): array|false|null
    {
        $file = config('madad.MX-59.question');
        if ($file === null || $file === '') {
            return null;
        }
        $read = is_string($file) && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $text = $read['text'] ?? null;
        $into = $read['into'] ?? null;
        if (! is_string($text) || ! is_array($into) || $into === [] || array_filter($into, static fn (mixed $one): bool => ! is_string($one) || trim($one) === '') !== []) {
            return false;
        }
        $missing = array_filter(self::PLACES, static fn (string $place): bool => ! str_contains($text, $place));

        return $missing === [] && mb_strlen($text.implode('', $into)) <= self::MOST_LETTERS ? ['text' => $text, 'into' => $into] : false;
    }

    /** @return array{timeout_ms: mixed, most_asks: mixed, most_cents: mixed} the wait for a line, and the most of one call */
    public static function limits(): array
    {
        $all = (array) config('madad.MX-59');

        return ['timeout_ms' => $all['timeout_ms'] ?? null, 'most_asks' => $all['most_asks'] ?? null, 'most_cents' => $all['most_cents'] ?? null];
    }
}
