<?php

declare(strict_types=1);

namespace App\Stt;

use App\Services\Madad\KeyFacts\AsHeard;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * Numbers in words among the word hints ("five thousand", "خمستعش ألف", "پانچ ہزار", "paanch hazaar"): an engine that is
 * given one hears it where another was said. The shared reader of Madad says what is a number; no list of words stands
 * here. A single small number is mostly a name ("Khalid Three", "سبعة") and stays. The terms and what is left of them are in
 * resources/madad/data/hint_terms.json, which the relay's own guard (services/madad-engines) reads too.
 */
final class HintNumbers
{
    /** A hint has no language, so it is read in all of them. */
    private const LANGS = ['ar', 'ur', 'ur-Latn', 'en'];

    /** The facts that never stand in a hint. A weekday, a day ("today") and a prayer time may. */
    private const FACTS = ['amount', 'percent', 'number', 'duration', 'time', 'date', 'code'];

    /** Up to here a number of one word stays. */
    private const SMALL = 10;

    /**
     * Every word that can begin or make a number, of all four languages in one list, made once: the reader costs half a
     * millisecond for a term, a look in here almost nothing. Folded the Arabic way (the Urdu way only keeps آ apart).
     *
     * @var array{latin: array<string, true>, arabic: array<string, true>}|null
     */
    private static ?array $words = null;

    /**
     * Every word with which the reader can find something, also the days, hours and shares that are no number words ("noon",
     * "thirteenth", "a third"). Only for the look before the reader: one too many costs half a millisecond.
     *
     * @var array<string, true>|null
     */
    private static ?array $clues = null;

    /** @var list<string>|null */
    private static ?array $ends = null;

    /** [$term] without its amounts, shares, lengths of time, times, dates, codes and numbers over ten. */
    public static function without(string $term): string
    {
        // What is left can read as another number: once more, until nothing is found.
        for ($round = 0; $round < 5; $round++) {
            $places = self::places($term);
            if ($places === []) {
                break;
            }
            $letters = mb_str_split($term);
            foreach ($places as [$start, $end]) {
                for ($i = $start; $i < $end; $i++) {
                    $letters[$i] = ' ';
                }
            }
            $term = trim((string) preg_replace('/\s+/u', ' ', implode('', $letters)));
        }

        return $term;
    }

    /** Whether without() takes something out of [$term]. */
    public static function holds(string $term): bool
    {
        return self::places($term) !== [];
    }

    /** Whether [$word] is, or makes, a number in any of the languages, also a small one: "four", "والخمسين", "teen", "شهرين". */
    public static function isWord(string $word): bool
    {
        if (preg_match('/[\x80-\xff]/', $word) === 0) {
            return isset(self::words()['latin'][strtolower($word)]);
        }
        $words = self::words()['arabic'];
        $word = Text::fold($word);

        // Arabic writes "and", "the" and "for" onto the word.
        return isset($words[$word]) || array_any(Text::arabicPrefixes($word), fn (array $cut): bool => isset($words[$cut[1]]));
    }

    /**
     * The list, and every way an engine writes one of its words by ear: انتیز is انتیس.
     *
     * @param  array<string, true>  $words
     * @return array<string, true>
     */
    private static function withHeard(array $words): array
    {
        foreach (['ar', 'ur'] as $lang) {
            foreach (AsHeard::all($lang) as $heard => $usual) {
                if (isset($words[Text::fold($usual)])) {
                    $words[Text::fold($heard)] = true;
                }
            }
        }

        return $words;
    }

    /** @return list<array{0: int, 1: int}> where the numbers stand, in characters */
    private static function places(string $term): array
    {
        if (! self::mayHoldOne($term)) {
            return [];
        }
        $places = [];
        foreach (self::LANGS as $lang) {
            foreach (KeyFacts::read($term, $lang) as $fact) {
                if ($fact->start >= 0 && self::goes($fact, $term, $lang)) {
                    $places[] = [$fact->start, $fact->end];
                }
            }
        }

        return $places;
    }

    private static function goes(Fact $fact, string $term, string $lang): bool
    {
        // "A week" is no length anybody could mishear.
        if ($fact->soft || ! in_array($fact->kind, self::FACTS, true)) {
            return false;
        }
        if (count(Text::tokens($fact->text, $lang)) > 1) {
            return true;
        }

        return match ($fact->kind) {
            'number' => ! is_numeric($fact->value) || $fact->value > self::SMALL || ! Text::isWhole($fact->value + 0),
            'time' => ! self::isWrittenAsAName($fact, $term),
            default => true,
        };
    }

    /** Noon, Noon Academy, Cafe Noon: a time of one word with a capital. Not "noon", and not behind a small word: "Lunch at Noon". */
    private static function isWrittenAsAName(Fact $fact, string $term): bool
    {
        return preg_match('/^\P{L}*\p{Lu}/u', $fact->text) === 1
            && preg_match('/(?<!\S)[^\s\p{L}]*\p{Ll}\S*\s*$/u', mb_substr($term, 0, $fact->start)) === 0;
    }

    private static function mayHoldOne(string $term): bool
    {
        preg_match_all('/[\p{L}\p{M}]+/u', $term, $found);

        // An engine cuts a number word in two ("for ty", "پچ پن"): the reader joins them, so a pair counts as one word here.
        return array_any($found[0], fn (string $word, int $i): bool => self::isWord($word) || self::isClue($word)
            || (isset($found[0][$i + 1]) && self::isWord($word.$found[0][$i + 1])));
    }

    private static function isClue(string $word): bool
    {
        $clues = self::clues();
        $word = Text::fold($word);
        if (isset($clues[$word]) || array_any(Text::arabicPrefixes($word), fn (array $cut): bool => isset($clues[$cut[1]]))) {
            return true;
        }
        // اکیسویں, "ikkiswen": the twenty-first.
        self::$ends ??= array_map(Text::fold(...), [...Book::data()['numbers']['ur']['ordinal_end'], ...Book::data()['numbers']['ur-Latn']['ordinal_end']]);

        return array_any(self::$ends, fn (string $end): bool => str_ends_with($word, $end) && isset($clues[substr($word, 0, -strlen($end))]));
    }

    /** @return array<string, true> */
    private static function clues(): array
    {
        if (self::$clues !== null) {
            return self::$clues;
        }
        $data = Book::data();
        // سنة كاملة is one year, and none of its two words is a number.
        $found = [...array_keys($data['units']['clock_named']), ...array_keys($data['units']['clock_hours']), ...array_keys($data['units']['duration_dual']),
            ...array_keys($data['meaning']['part_of_payment']['parts']), ...$data['when']['first_day']['always'], ...$data['when']['first_day']['before_month']];
        foreach (self::LANGS as $lang) {
            foreach (['value', 'joined_scale', 'before_scale', 'prefix_alone', 'part_after', 'ordinal', 'loan_ordinal', 'times', 'scale_after'] as $name) {
                array_push($found, ...array_keys($data['numbers'][$lang][$name] ?? []));
            }
        }
        $clues = [];
        foreach ($found as $words) {
            // منتصف الليل is one entry of two words.
            foreach (preg_split('/\s+/u', (string) $words) ?: [] as $word) {
                $clues[Text::fold($word)] = true;
            }
        }
        // "A third", but every "a" would go to the reader.
        unset($clues['a']);

        return self::$clues = self::withHeard($clues);
    }

    /** @return array{latin: array<string, true>, arabic: array<string, true>} */
    private static function words(): array
    {
        if (self::$words !== null) {
            return self::$words;
        }
        $data = Book::data();
        // "Two weeks" and "two riyals" are one word in Arabic.
        $tables = [$data['units']['duration_dual'], $data['units']['currency_dual']];
        foreach (self::LANGS as $lang) {
            foreach (['value', 'hundreds', 'scale', 'scale_after', 'dual_scale', 'prefix_part'] as $name) {
                $tables[] = $data['numbers'][$lang][$name] ?? [];
            }
            foreach (['hundred', 'half', 'quarter'] as $name) {
                $tables[] = array_flip($data['numbers'][$lang][$name]);
            }
        }
        $words = ['latin' => [], 'arabic' => []];
        foreach ($tables as $table) {
            foreach (array_keys($table) as $word) {
                $word = (string) $word;
                if (preg_match('/[\x80-\xff]/', $word) === 0) {
                    $words['latin'][strtolower($word)] = true;
                } else {
                    $words['arabic'][Text::fold($word)] = true;
                }
            }
        }

        $words['arabic'] = self::withHeard($words['arabic']);

        return self::$words = $words;
    }
}
