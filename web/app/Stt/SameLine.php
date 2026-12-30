<?php

declare(strict_types=1);

namespace App\Stt;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;
use IntlChar;
use Normalizer;

/**
 * Whether two engines wrote the same words in the same order. Only then does the second one take away the doubt that the first one left on
 * a line. One line too many in doubt is better than one that is falsely sure.
 *
 * The same word is the same word: no list of fillers, short forms, spellings or words for "yes" is here, for each such list let through a
 * line that says something else. Only the writing may differ: capital letters, punctuation at the ends of a word, vowel marks that only one
 * of the two wrote, tatweel, a letter with another code point (LETTERS), and a number in digits or in words.
 */
final class SameLine
{
    /**
     * One letter, two code points. Not here is what only looks alike or is often mixed up, for it can be another word: "ابنه" (his son) and
     * "ابنة" (daughter), "ادفع" (pay!) and "أدفع" (I pay), "دی" (gave) and "دے" (give), "کہا" (said) and "کھا" (eat).
     */
    private const LETTERS = ['ی' => 'ي', 'ک' => 'ك', 'ہ' => 'ه', 'ۃ' => 'ة', '’' => "'"];

    /** In Urdu ى is the same letter as ی; in Arabic "على" (on) is not "علي" (a name). */
    private const URDU_LETTERS = ['ى' => 'ي'];

    private const PUNCTUATION = '.,!?;:…"“”„\'‘’()\[\]«»،؛؟۔';

    /** Every sign is a word of its own, so that no currency, "+" or "~" gets lost beside a number. */
    private const SIGNS = '\p{S}%٪‰#@&*\/\\\\';

    private const DASH = '\p{Pd}\x{2212}';

    /** So many words of a fact are not its number at most: "nine thousand" in "nine thousand Saudi riyals". */
    private const MOST_BESIDE = 3;

    /** @param  string|null  $language  what the engine said about the line */
    public static function canBe(string $line, string $heard, ?string $language = null): bool
    {
        $lang = (new Line(ref: '', text: $line, language: $language))->lang();
        $words = self::words($line, $lang, $lang);
        $others = self::words($heard, (new Line(ref: '', text: $heard, language: $language))->lang(), $lang);

        return $words !== [] && array_column($words, 0) === array_column($others, 0)
            && array_all($words, static fn (array $word, int $i): bool => ! self::hasOtherVowels($word, $others[$i]));
    }

    /**
     * Whether both engines wrote vowel marks on the same word, and not the same ones: "سيُدفع" (it will be paid), "سيَدفع" (he will pay).
     *
     * @param  array{0: string, 1: string}  $one
     * @param  array{0: string, 1: string}  $other
     */
    private static function hasOtherVowels(array $one, array $other): bool
    {
        return $one[1] !== '' && $other[1] !== '' && $one[1] !== $other[1];
    }

    /**
     * The words of a text as they are compared, each number as one.
     *
     * @param  string  $lang  the language its numbers are read in
     * @param  string  $letters  the language of the line, for its letters
     * @return list<array{0: string, 1: string}> each word, and the word with its vowel marks when it has any
     */
    private static function words(string $text, string $lang, string $letters): array
    {
        $words = self::cut($text);
        $out = array_map(static fn (array $w): string => self::letters($w[0], $letters), $words);
        $vowels = array_map(static fn (array $w): string => self::vowels($w[0], $letters), $words);
        $line = (new Reader($text, $lang))->line();
        foreach ($line->of(KeyFacts::COUNT) as $fact) {
            $in = array_keys(array_filter($words, static fn (array $w): bool => $w[1] < $fact->end && $fact->start < $w[2]));
            [$at, $count, $value] = self::number($text, $lang, $fact, array_map(static fn (int $i): array => $words[$i], $in));
            if ($count > 0) {
                $first = $in[$at];
                $out[$first] = 'number '.$value; // no word has a space
                foreach (array_slice($in, $at + 1, $count - 1) as $i) {
                    $out[$i] = '';
                    $vowels[$first] = trim($vowels[$first].' '.$vowels[$i]);
                }
            }
            foreach ($in as $i) {
                if ($words[$i][1] > 0 && preg_match('/['.self::DASH.']/u', mb_substr($text, $words[$i][1] - 1, 1)) === 1) {
                    $out[$i] = '-'.$out[$i]; // "–nine" is not nine
                }
            }
        }

        return array_values(array_filter(array_map(null, $out, $vowels), static fn (array $word): bool => $word[0] !== ''));
    }

    /**
     * Where in the words of a fact its bare number stands, without the "riyals", which is a word like any other.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $words
     * @return array{0: int, 1: int, 2: string} the first word, how many, and the number; 0 words when it is not plain
     */
    private static function number(string $text, string $lang, Fact $fact, array $words): array
    {
        $isCount = in_array($fact->kind, ['number', 'amount', 'percent', 'duration'], true);
        if ($isCount && ! self::isClear($fact)) {
            return [0, 0, ''];
        }
        $all = count($words);
        for ($count = $all; $count > 0 && $count >= $all - self::MOST_BESIDE; $count--) {
            for ($at = 0; $at + $count <= $all; $at++) {
                $start = $words[$at][1];
                $said = mb_substr($text, $start, $words[$at + $count - 1][2] - $start);
                $value = self::value($said, $lang);
                if ($value === null || self::saysMore($said, $lang, $value)) {
                    continue;
                }
                // In a time or a day only a whole number: "3.30" is no 3.3.
                if ($isCount ? Text::same($fact->value, $value) : Text::isWhole($value) && preg_match('/\p{Nd}\p{P}/u', $said) !== 1) {
                    return [$at, $count, Text::str($value)];
                }
            }
        }

        return [0, 0, ''];
    }

    /**
     * The number that [$said] is, when it is nothing else: "nine fifty" can be 9:50 too, and "007" is not 7. The reader leaves out what it does
     * not know ("§9", "–9"), so only letters, digits and what may stand inside a number are let to it.
     */
    private static function value(string $said, string $lang): int|float|null
    {
        $letters = '[\p{L}\p{M}\p{N}'.Text::MARKS.']';
        if (preg_match("/^{$letters}(?:(?:{$letters}|[\\s\\p{Pd}.,٫٬،'’])*{$letters})?$/u", $said) !== 1) {
            return null;
        }
        $line = (new Reader($said, $lang))->line();
        $facts = $line->of(KeyFacts::COUNT);
        $is = count($facts) === 1 && $facts[0]->kind === 'number' && self::isClear($facts[0]) && $facts[0]->also === []
            && $line->span($facts[0]) === [0, count($line->toks)] && preg_match('/^[0٠۰]\p{Nd}/u', $said) !== 1;

        return $is ? Text::number($facts[0]->value) : null;
    }

    /** Whether the number is the same without its first or last word, or without what Arabic writes in front of it: "وتسعة" is "and nine". */
    private static function saysMore(string $said, string $lang, int|float $value): bool
    {
        [$first, $rest] = [...explode(' ', $said, 2), ''];
        $without = $rest === '' ? [] : [$rest, (string) preg_replace('/ [^ ]*$/', '', $said)];
        foreach ($lang === 'ar' ? Text::arabicPrefixes(Text::fold($first)) : [] as [, $word]) {
            $without[] = trim($word.' '.$rest);
        }

        return array_any($without, static fn (string $other): bool => Text::same(self::value($other, $lang), $value));
    }

    /** Whether the reader is sure of a number. */
    private static function isClear(Fact $fact): bool
    {
        return Text::number($fact->value) !== null && $fact->withOne === null && ! $fact->odd && ! $fact->late && ! $fact->maybe && ! $fact->bare;
    }

    /**
     * What stands between two spaces, without the punctuation at its ends, and where. A dash beside a digit stays ("-5", "5 - 10", "-$5"), and
     * a sign like "$" or "%" is a word of its own.
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private static function cut(string $text): array
    {
        [$ends, $dash] = [self::PUNCTUATION, self::DASH];
        preg_match_all('/['.self::SIGNS.']|[^\s\p{Z}'.self::SIGNS.']+/u', $text, $found, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($found[0] as $n => [$raw, $byte]) {
            $word = (string) preg_replace(["/^(?:[{$ends}](?!\\p{Nd})|[\"“”„'‘’(\\[«:;]|[{$dash}](?![^\\p{L}\\p{N}]*\\p{Nd}))+/u", "/(?:[{$ends}]|(?<!\\p{Nd})[{$dash}])+$/u"], '', $raw);
            if ($word === '') {
                $beside = [$found[0][$n - 1][0] ?? '', $found[0][$n + 1][0] ?? ''];
                if (preg_match("/[{$dash}]/u", $raw) !== 1 || (preg_match('/\p{Nd}$/u', $beside[0]) !== 1 && preg_match('/^[\p{Nd}'.self::SIGNS.']/u', $beside[1]) !== 1)) {
                    continue;
                }
                $word = '-';
            }
            $start = mb_strlen(substr($text, 0, $byte + max(0, (int) strpos($raw, $word))));
            $out[] = [$word, $start, $start + mb_strlen($word)];
        }

        return $out;
    }

    /** The word with its vowel marks, but without tatweel and invisible signs; empty when it has no such mark. */
    private static function vowels(string $word, string $lang): string
    {
        $with = self::letters($word, $lang, '\x{0640}\p{Cf}');

        return $with === self::letters($word, $lang) ? '' : $with;
    }

    /** A word without its vowel marks and tatweel, in small letters, each letter and digit with one code point. */
    private static function letters(string $word, string $lang, string $without = Text::MARKS): string
    {
        $word = (string) preg_replace("/[{$without}]/u", '', (string) Normalizer::normalize($word, Normalizer::FORM_C));
        $word = strtr($word, $lang === 'ur' ? [...self::LETTERS, ...self::URDU_LETTERS] : self::LETTERS);

        return mb_strtolower((string) preg_replace_callback('/\p{Nd}/u', static fn (array $m): string => (string) IntlChar::charDigitValue($m[0]), $word));
    }
}
