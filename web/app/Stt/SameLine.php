<?php

declare(strict_types=1);

namespace App\Stt;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Views\SoundCheck;

/**
 * Whether what a second engine heard can be the same line at all. Only then may it take away the doubt that the first engine left on it:
 * "Thank you for watching." says nothing about the roof. One line too many in doubt is better than one that is falsely sure.
 *
 * At least 60 % of the letters of each of the two have to stand in words that the other one has too, in the same order. A number is one word,
 * however it is written; small differences in spelling count as the same, and so does the same word in other letters (Urdu and Roman Urdu), by
 * its sound. A word of the answer in other letters than the line's own has to be there. And no "not" may be in only one of the two that nobody
 * sees who reads the line in its own language: "nahi".
 *
 * @phpstan-type Word array{word: string, text: string, size: int, script: string, sound: string, answer: string|null, fact: Fact|null}
 */
final class SameLine
{
    private const SHARE = 0.6;

    /** What a number counts, in letters: "9,000" and "nine thousand" are as long as each other. */
    private const NUMBER = 4;

    /** From this length on, one letter may be other, missing or more. */
    private const LONG_WORD = 4;

    /** Nobody says more words in the 30 seconds of a clip: an engine that says the same again and again. */
    private const MOST_WORDS = 300;

    /** So many words of the one and of the other that stand beside each other: a word that only one of them has, the same word, two words written as one. */
    private const STEPS = [[1, 0], [0, 1], [1, 1], [1, 2], [2, 1]];

    /** @param  string|null  $language  what the engine said about the line */
    public static function canBe(string $line, string $heard, ?string $language = null): bool
    {
        $lang = (new Line(ref: '', text: $line, language: $language))->lang();
        $other = (new Line(ref: '', text: $heard, language: $language))->lang();
        $langs = array_intersect(['ur', 'ur-Latn'], [$lang, $other]) === [] ? ['Latin' => 'en', 'Arabic' => 'ar'] : ['Latin' => 'ur-Latn', 'Arabic' => 'ur'];
        $own = in_array($lang, ['en', 'ur-Latn'], true) ? 'Latin' : 'Arabic';
        [$share, $more] = self::compared(self::words($line, $lang, $langs), self::words($heard, $other, $langs), $langs);

        return $share >= self::SHARE
            && ! array_any($more, static fn (array $w): bool => ! in_array($w['script'], [$own, ''], true))
            && ! self::hidesANot($line, $heard, $lang);
    }

    /** A "not" in only one of the two that is none for the line's own language: "theek nahi hai" in a line that is read as English. */
    private static function hidesANot(string $line, string $heard, string $lang): bool
    {
        $isSeen = static fn (string $reader): bool => array_any(KeyFacts::compare($line, $heard, $reader), static fn (Doubt $d): bool => $d->kind === 'not');

        return ! $isSeen($lang) && array_any(['en', 'ur-Latn', 'ar', 'ur'], $isSeen);
    }

    /**
     * Lines up the words of the two so that as many letters as possible stand in the same words.
     *
     * @param  list<Word>  $a
     * @param  list<Word>  $b
     * @param  array<string, string>  $langs
     * @return array{0: float, 1: list<Word>} the share of the same words in the one that has less of them, and what only the second one has
     */
    private static function compared(array $a, array $b, array $langs): array
    {
        if ($a === [] || $b === []) {
            return [0.0, $b];
        }
        $size = static fn (array $words): int => array_sum(array_column($words, 'size'));
        [$n, $m] = [count($a), count($b)];
        $best = array_fill(0, $n + 1, array_fill(0, $m + 1, -1));
        $steps = [];
        for ($i = 0; $i <= $n; $i++) {
            for ($j = 0; $j <= $m; $j++) {
                if ($i + $j === 0) {
                    $best[0][0] = 0;
                }
                foreach (self::STEPS as $step) {
                    [$di, $dj] = $step;
                    if ($di > $i || $dj > $j) {
                        continue;
                    }
                    $same = $best[$i - $di][$j - $dj];
                    if ($di * $dj > 0) {
                        [$x, $y] = [array_slice($a, $i - $di, $di), array_slice($b, $j - $dj, $dj)];
                        if (! self::isAlike($x, $y, $langs)) {
                            continue;
                        }
                        $same += $size($x) + $size($y);
                    }
                    if ($same > $best[$i][$j]) {
                        [$best[$i][$j], $steps[$i][$j]] = [$same, $step];
                    }
                }
            }
        }
        [$inA, $inB, $more] = [0, 0, []];
        for ([$i, $j] = [$n, $m]; $i + $j > 0; [$i, $j] = [$i - $di, $j - $dj]) {
            [$di, $dj] = $steps[$i][$j];
            [$x, $y] = [array_slice($a, $i - $di, $di), array_slice($b, $j - $dj, $dj)];
            if ($di * $dj > 0) {
                [$inA, $inB] = [$inA + $size($x), $inB + $size($y)];
            } else {
                $more = [...$y, ...$more];
            }
        }

        return [min($inA / $size($a), $inB / $size($b)), $more];
    }

    /**
     * The same word, or the same two words written as one. A yes is a yes ("Okay", "OK"), and no two words are the same that say another
     * number, day or "not", however alike they sound.
     *
     * @param  non-empty-list<Word>  $x
     * @param  non-empty-list<Word>  $y
     * @param  array<string, string>  $langs
     */
    private static function isAlike(array $x, array $y, array $langs): bool
    {
        [$one, $other] = [implode('', array_column($x, 'word')), implode('', array_column($y, 'word'))];
        $isSingle = count($x) + count($y) === 2;
        if ($isSingle && ($one === $other || ($x[0]['answer'] !== null && $x[0]['answer'] === $y[0]['answer']))) {
            return true;
        }
        if ($isSingle && $x[0]['fact'] !== null && $y[0]['fact'] !== null) {
            return KeyFacts::same($x[0]['fact'], $y[0]['fact']);
        }
        if (array_any([...$x, ...$y], static fn (array $w): bool => $w['fact'] !== null || ! isset($langs[$w['script']]))) {
            return false;
        }
        [$sound, $otherSound] = [implode('', array_column($x, 'sound')), implode('', array_column($y, 'sound'))];
        $isAlike = match (true) {
            $x[0]['script'] === $y[0]['script'] => $one === $other || (min(mb_strlen($one), mb_strlen($other)) >= self::LONG_WORD && Text::oneSlip($one, $other)),
            $isSingle => SoundCheck::sameSound($sound, $otherSound),
            default => $sound === $otherSound,
        };
        if (! $isAlike) {
            return false;
        }
        [$said, $otherSaid] = [implode(' ', array_column($x, 'text')), implode(' ', array_column($y, 'text'))];
        [$lang, $otherLang] = [$langs[$x[0]['script']], $langs[$y[0]['script']]];

        return KeyFacts::compare($said, $otherSaid, $lang, $otherLang) === [] && KeyFacts::answer($said, $lang) === KeyFacts::answer($otherSaid, $otherLang);
    }

    /**
     * The words of a text, each number as one. What is said twice at once ("no, no") counts once.
     *
     * @param  array<string, string>  $langs  the language of each kind of letters
     * @return list<Word>
     */
    private static function words(string $text, string $lang, array $langs): array
    {
        $line = (new Reader($text, $lang))->line();
        if (count($line->toks) > self::MOST_WORDS) {
            return [];
        }
        $facts = array_map(static fn (Fact $fact): array => [$fact, ...$line->span($fact)], $line->of(KeyFacts::COUNT));
        $out = [];
        for ($i = 0; $i < count($line->toks); $i = $to) {
            [$fact, , $to] = array_find($facts, static fn (array $f): bool => $f[1] <= $i && $i < $f[2]) ?? [null, $i, $i + 1];
            if ($fact !== null) {
                $toks = array_slice($line->toks, $i, $to - $i);
                $said = implode(' ', array_column($toks, 'text'));
                $out[] = ['word' => implode('', array_column($toks, 'word')), 'text' => $said, 'size' => self::NUMBER, 'script' => self::script($said), 'sound' => '', 'answer' => null, 'fact' => $fact];

                continue;
            }
            foreach (preg_split('/(?<=\p{Latin})(?=\p{Arabic})|(?<=\p{Arabic})(?=\p{Latin})/u', $line->toks[$i]->word) ?: [] as $word) { // الـprice
                if ($out === [] || $word !== $out[count($out) - 1]['word']) {
                    $script = self::script($word);
                    $out[] = ['word' => $word, 'text' => $word, 'size' => mb_strlen($word), 'script' => $script, 'sound' => SoundCheck::skeleton($word),
                        'answer' => isset($langs[$script]) ? KeyFacts::answer($word, $langs[$script]) : null, 'fact' => null];
                }
            }
        }

        return $out;
    }

    /** Latin, Arabic, '' for what has no letters, and "other" for all other letters and for a word of both. */
    private static function script(string $word): string
    {
        return match (true) {
            preg_match('/\p{L}/u', $word) !== 1 => '',
            preg_match('/(?!\p{Latin})\p{L}/u', $word) !== 1 => 'Latin',
            preg_match('/(?!\p{Arabic})\p{L}/u', $word) !== 1 => 'Arabic',
            default => 'other',
        };
    }
}
