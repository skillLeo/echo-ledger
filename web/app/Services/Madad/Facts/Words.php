<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Text;
use RuntimeException;

/**
 * The words the gates look for around a value ("not included", "at least", "last year"): resources/madad/facts/words.json.
 * One line often mixes languages, so every list is looked for in all of them. `not_in` names the few words of the other
 * writings that say something else in a language: Arabic "كل" is every, Urdu "کل" is tomorrow or the whole sum.
 */
final class Words
{
    /** The writings a line can be read in. */
    public const READINGS = ['ar', 'ur', 'en', 'ur-Latn'];

    /** So many letters of a word must be left in a line that is read as Urdu, and for one of many: "gas" is no many of "ga". */
    private const STEM = 3;

    /** Taking an Arabic ending off can leave another word by chance: "تمرين" is no two of "تمر". */
    private const LONG_STEM = 4;

    /** «إذاً» is "so". Without its ending it looks like «إذا», "if". */
    private const SO = '/^[إا]ذ(?:اً|ًا)$/u';

    /** «لج», «عشانج»: the Gulf says ج for the ك of "you" to a woman. */
    private const TO_HER = '/^(\p{L}+)ج$/u';

    /** From so many letters on ت may stand for ث. */
    private const SPOKEN = 4;

    /** The words of a long call stay: the same few thousand come again and again. */
    private const WORDS_KEPT = 5000;

    /** All lists together. */
    private const ANY = '*';

    /** The gates ask the same of one line again and again: so many answers stay. */
    private const SPANS_KEPT = 20000;

    /** @var array{lists: array<string, array<string, list<string>>>, not_in: array<string, list<string>>, weekdays: array{before: list<string>, names: array<string, string>}}|null */
    private static ?array $table = null;

    /** @var array<string, array{0: array<string, list<list<string>>>, 1: array<string, list<list<string>>>}> phrases as folded words by their first word: all of a list for one language, and the Arabic ones */
    private static array $phrases = [];

    /** @var array<string, list<string>> */
    private static array $forms = [];

    /** @var array<string, array<string, array<string, list<array{0: int, 1: int}>>>> where a list stands, by text, language and list */
    private static array $spans = [];

    private static int $kept = 0;

    public static function has(string $list, string $text, string $lang): bool
    {
        return self::spans($list, $text, $lang) !== [];
    }

    /**
     * The same, whatever language the line was taken for: one Urdu letter in an Arabic line is no way round it.
     */
    public static function hasInAnyReading(string $list, string $text): bool
    {
        foreach (self::READINGS as $lang) {
            if (self::has($list, $text, $lang)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> every phrase of [$list], in all writings */
    public static function phrasesOf(string $list): array
    {
        return array_merge(...array_values(self::table()['lists'][$list] ?? throw new RuntimeException("No list of words named {$list}.")));
    }

    /**
     * Where phrases of [$list] stand in [$text], in characters, the longest one at each place.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function spans(string $list, string $text, string $lang): array
    {
        if (isset(self::$spans[$text][$lang][$list])) {
            return self::$spans[$text][$lang][$list];
        }
        if (++self::$kept > self::SPANS_KEPT) {
            [self::$spans, self::$kept] = [[], 1];
        }

        return self::$spans[$text][$lang][$list] = self::look($list, $text, $lang);
    }

    /**
     * Where any list at all knows the words. What is left can be the name of a thing.
     *
     * @param  list<string>  $besides  lists that do not count
     * @return list<array{0: int, 1: int}>
     */
    public static function known(string $text, string $lang, array $besides = []): array
    {
        return self::spans(implode(' ', [self::ANY, ...$besides]), $text, $lang);
    }

    /** @return list<array{0: int, 1: int}> */
    private static function look(string $list, string $text, string $lang): array
    {
        [$all, $arabic] = self::phrases($list, $lang);
        $tokens = Text::tokens($text, $lang);
        $spans = [];
        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            if ($lang === 'ar' && preg_match(self::SO, $tokens[$i]->text) === 1) {
                continue;
            }
            $best = 0;
            foreach (self::forms($tokens[$i]->word, $lang) as $n => $first) {
                foreach (($n === 0 ? $all : $arabic)[$first] ?? [] as $phrase) {
                    $length = count($phrase);
                    // With "the" on the first word the next one has it too: "الشركة الثانية" is "شركة ثانية". No phrase goes on behind a
                    // comma: "say it before, you know that" is not "before you".
                    for ($j = 1; $j < $length && isset($tokens[$i + $j]) && ($tokens[$i + $j]->word === $phrase[$j] || ($n > 0 && $tokens[$i + $j]->word === 'ال'.$phrase[$j])) && ! self::isParted($tokens[$i + $j]->gap); $j++);
                    if ($j === $length && $length > $best) {
                        $best = $length;
                    }
                }
            }
            if ($best > 0) {
                $spans[] = [$tokens[$i]->start, $tokens[$i + $best - 1]->end];
                $i += $best - 1;
            }
        }

        return $spans;
    }

    /** Between two words of a phrase stands a mark that ends a part of the sentence. The one in "A.I." has no space behind it. */
    private static function isParted(string $gap): bool
    {
        return $gap !== ' ' && $gap !== '.' && preg_match('/[,،;؛:.?!؟۔\n]/u', $gap) === 1;
    }

    /** A phrase of [$list] is the first thing that is said in [$text]. */
    public static function startsWith(string $list, string $text, string $lang): bool
    {
        $first = Text::tokens($text, $lang)[0] ?? null;

        return $first !== null && (self::spans($list, $text, $lang)[0][0] ?? null) === $first->start;
    }

    /** [$text] begins with "and" or "also". Arabic writes it onto the next word: "ولو" is "and if", "وين" is only "where". */
    public static function startsWithAnd(string $text, string $lang): bool
    {
        $first = Text::tokens($text, $lang)[0] ?? null;

        // "والـ spare parts": the name behind the article is written in other letters.
        return self::startsWith('and', $text, $lang) || ($first !== null && $lang === 'ar' && in_array($first->word, ['و', 'وال'], true))
            || ($first !== null && $lang === 'ar' && preg_match('/^و\p{L}{2}/u', $first->word) === 1 && Text::arabicPrefixes($first->word) !== [] && ! self::startsWith('no_and', $text, $lang));
    }

    /**
     * Where one of [$names] stands in [$text]: "the app", "للتطبيق". The names are what the source itself calls a thing. One of
     * two letters counts only where it is written as a name: "DJ", "AC", "QR".
     *
     * @param  list<string>  $names
     * @return list<array{0: int, 1: int}> in characters
     */
    public static function places(array $names, string $text, string $lang): array
    {
        return array_map(static fn (array $place): array => [$place[0], $place[1]], self::find(self::index([$names], $lang), $text, $lang));
    }

    /**
     * Many names made ready to be looked for at once: a line is gone through a single time, however many there are.
     *
     * @param  array<array-key, list<string>>  $names  by whose they are
     * @return array<string, list<array{0: array-key, 1: list<string>, 2: bool}>> by a form of their first word: whose, all its words, and whether it has two letters only
     */
    public static function index(array $names, string $lang): array
    {
        $index = [];
        foreach ($names as $whose => $all) {
            foreach (array_unique($all) as $name) {
                $words = array_map(static fn ($token): string => self::withoutS($token->word), Text::tokens($name, $lang));
                $length = mb_strlen(implode('', $words), 'UTF-8');
                foreach ($length > 1 ? self::forms($words[0], $lang) : [] as $first) {
                    $index[$first][] = [$whose, $words, $length === 2];
                }
            }
        }

        return $index;
    }

    /**
     * @param  array<string, list<array{0: array-key, 1: list<string>, 2: bool}>>  $index  from index(), for the same language
     * @return list<array{0: int, 1: int, 2: array-key}> where a name stands, in characters, and whose it is
     */
    public static function find(array $index, string $text, string $lang): array
    {
        $tokens = $index === [] ? [] : Text::tokens($text, $lang);
        $said = array_map(static fn ($token): string => self::withoutS($token->word), $tokens);
        $found = [];
        foreach ($tokens as $i => $token) {
            foreach (self::forms($said[$i], $lang) as $form) {
                foreach ($index[$form] ?? [] as [$whose, $words, $isShort]) {
                    $last = $i + count($words) - 1;
                    if (! isset($tokens[$last]) || ($isShort && preg_match('/^[A-Z]{2}$/', $token->text) !== 1)) {
                        continue;
                    }
                    for ($n = 1; $n < count($words) && $said[$i + $n] === $words[$n]; $n++);
                    if ($n === count($words)) {
                        $found["{$i} {$last} {$whose}"] = [$token->start, $tokens[$last]->end, $whose];
                    }
                }
            }
        }

        return array_values($found);
    }

    /** "The website's 5,000", "the website's logo": the thing is the website. */
    private static function withoutS(string $word): string
    {
        return str_ends_with($word, "'s") && strlen($word) > 3 ? substr($word, 0, -2) : $word;
    }

    /** Both are one word, whatever Arabic writes onto it: "وثمانمية" and "ثمانمية". */
    public static function isSame(string $word, string $other, string $lang): bool
    {
        return $word === $other || array_intersect(self::forms($word, $lang), self::forms($other, $lang)) !== [];
    }

    /** One of them is the other one with an ending: "phone" and "phones", "تلفون" and "التلفونات". */
    public static function isAlike(string $word, string $other, string $lang): bool
    {
        return array_any(self::forms($word, $lang), static fn (string $one): bool => mb_strlen($one, 'UTF-8') >= self::SPOKEN
            && array_any(self::forms($other, $lang), static fn (string $two): bool => mb_strlen($two, 'UTF-8') >= self::SPOKEN && (str_starts_with($one, $two) || str_starts_with($two, $one)))) || self::isSame($word, $other, $lang);
    }

    /**
     * One and many of a word: "lantern" and "lanterns", "زيارة", "زيارتين" and "زيارات", "پردہ" and "پردے", "کرسی" and "کرسیاں", "پھول" and "پھولوں".
     *
     * @return list<string> without the word itself
     */
    public static function oneAndMany(string $word, string $lang): array
    {
        $isLatin = preg_match('/^[a-z\']+$/', $word) === 1;
        $endings = match (true) {
            $isLatin => [['y', 'ies'], ['', 's'], ['', 'es'], ...($lang === 'ur-Latn' ? [['a', 'e'], ['i', 'iyan'], ['i', 'iyaan'], ['', 'ein'], ['', 'en']] : [])],
            // Two of them have an ending of their own: "علاقتين".
            $lang === 'ar' => [['ه', 'ات'], ['', 'ات'], ['', 'ين'], ['', 'ان'], ['ه', 'تين'], ['ه', 'تان'], ['ات', 'تين'], ['ات', 'تان']],
            default => [['ه', 'ي'], ['ا', 'ي'], ['ي', 'يان'], ['', 'ين'], ['ه', 'ون'], ['ا', 'ون'], ['ي', 'يون'], ['', 'ون']],
        };
        $forms = [];
        foreach ($endings as [$one, $many]) {
            $stem = mb_substr($word, 0, mb_strlen($word, 'UTF-8') - mb_strlen($one, 'UTF-8'), 'UTF-8');
            if (str_ends_with($word, $one) && mb_strlen($stem, 'UTF-8') >= self::STEM) {
                $forms[] = $stem.$many;
            }
            $stem = mb_substr($word, 0, max(0, mb_strlen($word, 'UTF-8') - mb_strlen($many, 'UTF-8')), 'UTF-8');
            if ((mb_strlen($many, 'UTF-8') > 1 || $isLatin) && str_ends_with($word, $many) && mb_strlen($stem, 'UTF-8') >= ($isLatin ? self::STEM : self::LONG_STEM)) {
                $forms[] = $stem.$one;
            }
        }

        return array_values(array_diff(array_unique($forms), [$word]));
    }

    /**
     * The word itself, and without the letters that grow onto an Arabic one. One Urdu letter makes a whole Arabic line look
     * like Urdu, so they are taken off there too, when enough of the word is left to be no other one by chance.
     *
     * @return list<string>
     */
    private static function forms(string $word, string $lang): array
    {
        if (! in_array($lang, ['ar', 'ur'], true)) {
            return [$word];
        }
        $key = $lang.' '.$word;
        if (! isset(self::$forms[$key])) {
            $rest = array_column(Text::arabicPrefixes($word), 1);
            self::$forms = count(self::$forms) < self::WORDS_KEPT ? self::$forms : [];
            $toHer = $lang === 'ar' ? array_map(static fn (string $form): string => (string) preg_replace(self::TO_HER, '$1ك', $form), array_filter([$word, ...$rest], static fn (string $form): bool => preg_match(self::TO_HER, $form) === 1)) : [];
            self::$forms[$key] = array_values(array_unique([$word, ...($lang === 'ar' ? [...$rest, ...$toHer] : array_filter($rest, static fn (string $stem): bool => mb_strlen($stem, 'UTF-8') >= self::STEM))]));
        }

        return self::$forms[$key];
    }

    /** @return array{0: array<string, list<list<string>>>, 1: array<string, list<list<string>>>} */
    private static function phrases(string $list, string $lang): array
    {
        if (isset(self::$phrases["{$lang} {$list}"])) {
            return self::$phrases["{$lang} {$list}"];
        }
        $out = [[], []];
        $all = str_starts_with($list, self::ANY) ? self::inOne($lang, array_slice(explode(' ', $list), 1)) : self::table()['lists'][$list] ?? throw new RuntimeException("No list of words named {$list}.");
        foreach ($all as $writing => $phrases) {
            foreach ($writing === $lang ? $phrases : array_diff($phrases, self::table()['not_in'][$lang] ?? []) as $phrase) {
                $words = array_map(static fn ($token): string => $token->word, Text::tokens($phrase, $lang));
                if ($words !== []) {
                    $out[0][$words[0]][] = $words;
                    if ($writing === 'ar') {
                        $out[1][$words[0]][] = $words;
                        $spoken = self::spoken($words);
                        if ($spoken !== $words) {
                            $out[0][$spoken[0]][] = $out[1][$spoken[0]][] = $spoken;
                        }
                    }
                }
            }
        }

        return self::$phrases["{$lang} {$list}"] = $out;
    }

    /**
     * Egypt and the coast say ت for ث: "تاني", "كتير", "تلات". Of a short word that makes another one ("ثم", "تم").
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function spoken(array $words): array
    {
        return array_map(static fn (string $word): string => mb_strlen($word, 'UTF-8') >= self::SPOKEN ? str_replace('ث', 'ت', $word) : $word, $words);
    }

    /**
     * What a weekday is called behind "day" where the shared reader takes it for a number ("يوم الأربع" is Wednesday, no 4).
     *
     * @return array{before: list<string>, names: array<string, string>}
     */
    public static function weekdays(): array
    {
        return self::table()['weekdays'];
    }

    /**
     * All phrases in the writing of a line, and the English ones that stand in every other one too.
     *
     * @param  list<string>  $besides  lists that are left out
     * @return array<string, list<string>>
     */
    private static function inOne(string $lang, array $besides): array
    {
        $all = [];
        foreach (array_unique([$lang, 'en']) as $writing) {
            $all[$writing] = array_values(array_unique(array_merge(...array_values(array_map(static fn (array $list): array => $list[$writing] ?? [], array_diff_key(self::table()['lists'], array_flip($besides)))))));
        }

        return $all;
    }

    /** @return array{lists: array<string, array<string, list<string>>>, not_in: array<string, list<string>>, weekdays: array{before: list<string>, names: array<string, string>}} */
    private static function table(): array
    {
        if (self::$table === null) {
            $path = dirname(__DIR__, 4).'/resources/madad/facts/words.json';
            $table = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            self::$table = is_array($table) && is_array($table['lists'] ?? null) && is_array($table['not_in'] ?? null) && is_array($table['weekdays'] ?? null) ? $table : throw new RuntimeException('The table of words for the facts is missing or broken.');
        }

        return self::$table;
    }
}
