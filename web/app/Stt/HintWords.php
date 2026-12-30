<?php

declare(strict_types=1);

namespace App\Stt;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use RuntimeException;

/**
 * Days, months, prices, money and number words among the word hints ("Monday", "tomorrow", "half price", "شباط"): an engine
 * that is given one can write it where nobody said it. Which words those are stands in the shared table (`hint_words` in
 * resources/madad/data/number_words.json), which the relay's own guard (services/madad-engines) reads too. A name is no
 * exception: of "April Johnson" only "Johnson" goes, and a Mr May is heard without help.
 */
final class HintWords
{
    /** So long is a word at least behind an Arabic "and" or "for": باب is a door and no "in August" (آب). */
    private const LEAST = 3;

    /** عالخميس, هالأسبوع: "on the" and "this" of spoken Arabic, one letter in front of "the". */
    private const SPOKEN = '/^[عه](?=ال)/u';

    /** Letters that only Urdu writes: Arabic writes none of its "and" and "for" onto a word with one of them. */
    private const URDU = '/[ٹڈڑںےۓہۃھکیگچپژ]/u';

    /**
     * The dot of an initial in front of a word: "A. March", د. كانون, ر. سعيد. The reader of facts cuts the first letter off that
     * word, for "a.m.", a dinar (د.ك) or a riyal (ر.س).
     */
    private const INITIAL = '/(?<!['.Text::LETTER.Text::MARKS.'])(?=(?:[AaPp]\.'.Text::SPACE.'?[Mm]|د\.'.Text::SPACE.'?[إك]|ر\.'.Text::SPACE.'?[سقع])['.Text::MARKS.']*['.Text::LETTER.']).\K\./u';

    /** @var array<string, bool>|null the words that never go, folded, and whether Arabic may write its "and" and "for" onto them */
    private static ?array $listed = null;

    /** @var array<string, true> words that only look like one of them, as they are written */
    private static array $stays = [];

    /** @var array<string, bool> small words that no name ends with, folded, and whether a name may begin with them */
    private static array $small = [];

    /** @var array<string, bool> words that only belong to a number or a price ("kg"), folded */
    private static array $noName = [];

    /** [$term] without the words of the list: its longest part between two of them. Without such a word it stays as it is. */
    public static function without(string $term): string
    {
        $read = (string) preg_replace(self::INITIAL, ' ', $term);
        $goes = self::places($read);
        if ($goes === []) {
            return $term;
        }
        // What hangs together with a dot is one word: "www.monday.com".
        $words = [];
        foreach (Text::tokens($read, 'ur') as $i => $token) {
            if ($token->gap === '.' && $words !== []) {
                $words[count($words) - 1][$i] = $token;
            } else {
                $words[] = [$i => $token];
            }
        }
        // The parts are not put together: "Omar Friday Khan" is no Omar Khan.
        $best = $part = [];
        foreach ([...$words, null] as $word) {
            if ($word !== null && array_intersect_key($word, $goes) === []) {
                array_push($part, ...$word);

                continue;
            }
            $part = self::withoutSmall($part);
            // Of "J. April Johnson" goes "Johnson".
            if (count($part) > count($best) && array_any($part, static fn (Token $token): bool => self::isName($token->word))) {
                $best = $part;
            }
            $part = [];
        }

        return $best === [] ? '' : mb_substr($term, $best[0]->start, end($best)->end - $best[0]->start);
    }

    /** Whether [$word] can be a name when it is all that is left: no initial, and no "kg" of "half kg". */
    public static function isName(string $word): bool
    {
        if (self::$listed === null) {
            self::read();
        }
        $word = Text::fold($word);

        // Arabic writes "the" onto the word: الكيلو.
        return mb_strlen($word) > 1 && ! isset(self::$noName[$word]) && ! isset(self::$noName[(string) preg_replace('/^ال/u', '', $word)]);
    }

    /**
     * "Rabi al", "meeting on": what is left of a name neither begins nor ends with a small word.
     *
     * @param  list<Token>  $part
     * @return list<Token>
     */
    private static function withoutSmall(array $part): array
    {
        while ($part !== [] && (self::$small[self::folded($part[0])] ?? true) === false) {
            array_shift($part);
        }
        while ($part !== [] && isset(self::$small[self::folded(end($part))])) {
            array_pop($part);
        }

        return $part;
    }

    /** @return array<int, true> which words of [$term] are listed, by their number */
    private static function places(string $term): array
    {
        if (self::$listed === null) {
            self::read();
        }
        $goes = [];
        foreach (['ar', 'ur'] as $lang) { // a hint has no language, and each of them has its own ways to write an English word
            $tokens = Text::tokens($term, $lang);
            $written = array_map(self::written(...), $tokens);
            $folded = array_map(self::folded(...), $tokens);
            for ($i = 0, $count = count($tokens); $i < $count; $i += $length) {
                for ($length = min(KeytermPolicy::MAX_WORDS, $count - $i); $length > 0; $length--) {
                    if (isset(self::$stays[implode(' ', array_slice($written, $i, $length))])) {
                        break;
                    }
                    if (self::isListed(implode(' ', array_slice($folded, $i, $length)), $lang)) {
                        $goes += array_fill($i, $length, true);
                        break;
                    }
                }
                $length = max(1, $length);
            }
        }

        return $goes;
    }

    private static function isListed(string $words, string $lang): bool
    {
        return isset(self::$listed[$words]) || ($lang === 'ar' && array_any(
            Text::arabicPrefixes((string) preg_replace(self::SPOKEN, '', $words)),
            static fn (array $cut): bool => (self::$listed[$cut[1]] ?? false) && mb_strlen($cut[1]) >= self::LEAST,
        ));
    }

    /** A vowel sign counts only where the table has this very spelling: اِسی. */
    private static function written(Token $token): string
    {
        $text = mb_strtolower($token->text);

        return isset(self::$stays[$text]) ? $text : (string) preg_replace('/['.Text::MARKS.']/u', '', $text);
    }

    private static function folded(Token $token): string
    {
        $word = Text::fold($token->word);

        return str_ends_with($word, "'s") ? substr($word, 0, -2) : $word; // Monday's
    }

    /** @throws RuntimeException when a list is missing or empty: its words would go out as names. [$listed] is set last, so nothing counts as read then */
    private static function read(): void
    {
        $data = Book::data();
        $list = static function (string $path) use ($data): array {
            $found = array_reduce(explode('.', $path), static fn (mixed $in, string $name): mixed => $in[$name] ?? null, $data);

            return is_array($found) && $found !== [] ? $found : throw new RuntimeException("The list {$path} of number_words.json is missing or empty.");
        };
        // The words of every list whose name stands in the one at [$path].
        $words = static fn (string $path, string $in = ''): array => self::words(array_map(static fn (string $name): array => $list($in.$name), $list($path)));
        $arabic = [...$list('hint_words.words.ar'), ...$words('hint_words.lists')];
        // الخميس is listed: خميس without "the" is one as well.
        foreach ($arabic as $word) {
            if (str_starts_with($word, 'ال') && mb_strlen($word) >= 2 + self::LEAST) {
                $arabic[] = substr($word, strlen('ال'));
            }
        }
        $others = $arabic;
        array_push($arabic, ...$words('hint_words.numbers.ar', 'numbers.ar.'));
        foreach (['ur', 'ur-Latn', 'en'] as $lang) {
            array_push($others, ...$list("hint_words.words.{$lang}"), ...$words("hint_words.numbers.{$lang}", "numbers.{$lang}."));
        }
        foreach (['ur' => 3, 'ur-Latn' => 4] as $lang => $least) {
            $ends = [...$list("numbers.{$lang}.ordinal_end"), ...$list('hint_words.ordinal_end')];
            array_push($others, ...self::ordinals($list("numbers.{$lang}.value"), $least, $ends));
        }
        self::$small = self::keys($list('hint_words.not_last'), true) + self::keys($list('hint_words.not_at_an_end'), false);
        self::$noName = self::keys($list('hint_words.no_name'), true);
        self::$stays = array_fill_keys([...$list('hint_words.stays'), ...$list('other_words.ar'), ...$list('other_words.ur')], true);
        self::$listed = self::keys($words('hint_words.loans'), false)
            + self::keys(preg_grep(self::URDU, $arabic, PREG_GREP_INVERT) ?: [], true)
            + self::keys($others, false);
    }

    /**
     * گیارہویں, "gyarahwen", "gyarhwan": an ordinal of Urdu is its number and an ending, as the reader of facts takes it. The
     * first four and the sixth have words of their own, and a front of less than [$least] letters would make names of people:
     * Chevin, Nouwen.
     *
     * @param  array<string, int|float>  $numbers
     * @param  list<string>  $ends
     * @return list<string>
     */
    private static function ordinals(array $numbers, int $least, array $ends): array
    {
        $words = [];
        $high = array_keys(array_filter($numbers, static fn (int|float $value): bool => $value === 5 || $value > 6));
        $fronts = $high;
        // In front of the ending "gyarah" often loses its "a", its "h" or both, and گیارہ its last letter.
        foreach (['/a(?=h$)/', '/(?<=a)h$/', '/(?:ہ|ah?)$/u'] as $lost) {
            array_push($fronts, ...(array) preg_replace($lost, '', $high));
        }
        foreach (array_unique($fronts) as $front) {
            if (mb_strlen($front) >= $least) {
                foreach ($ends as $end) {
                    $words[] = $front.$end;
                }
            }
        }

        return $words;
    }

    /**
     * All in one go: folding them one by one takes many times as long.
     *
     * @param  array<int, string>  $words
     * @return array<string, bool>
     */
    private static function keys(array $words, bool $value): array
    {
        return array_fill_keys(explode("\n", Text::fold(implode("\n", $words))), $value);
    }

    /**
     * The words of a list, however it is made: ["percent"], {"riyal": ["ريال"]}, {"ten": 10}, {"noon": ["pm", 720]}.
     *
     * @param  array<int|string, mixed>  $list
     * @return list<string>
     */
    private static function words(array $list): array
    {
        $words = [];
        foreach ($list as $name => $value) {
            if ($name === 'about') {
                continue;
            }
            if (is_string($value)) {
                $words[] = $value;
            } elseif (is_array($value) && ! (array_is_list($value) && array_any($value, static fn (mixed $part): bool => is_int($part)))) {
                array_push($words, ...self::words($value));
            } else {
                $words[] = (string) $name;
            }
        }

        return $words;
    }
}
