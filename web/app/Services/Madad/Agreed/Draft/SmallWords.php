<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use RuntimeException;

/**
 * Small words that sound like a name in other letters. A few never write a person: "إلى" (to) is no Ella and "the" no "طه".
 * Any other one may be the person or the word, "جو" is Joe and "who": nobody can tell, and our user is asked. No place in
 * the line proves the one or the other (small_words.json).
 */
final class SmallWords
{
    /** What Arabic writes onto the word behind it: and, so. And in, to, as, where the whole can be a name by chance. */
    private const AND_SO = ['و', 'ف'];

    private const IN_TO_AS = ['ب', 'ل', 'ك', 'وب', 'ول', 'وك'];

    /** Ali, Mona and Lana: not "على" (on) and "مني" (from me) with another last letter, and no "to" on "I". */
    private const NAMES = ['علي', 'منى', 'لانا'];

    /** @var array{words: array<string, array<string, true>>, never: array<string, array<string, true>>}|null */
    private static ?array $lists = null;

    /**
     * Whether the word at [$at] of a line, which is or sounds like the name of somebody, is that name. null: nobody can tell.
     *
     * @param  list<Token>  $words  the line
     * @param  string  $form  the word, or what is left of it without "and", "to" or "the" in front
     * @param  bool  $isSameLetters  the name is written in the letters of the line: a person "علي" may stand there as "على"
     * @param  bool  $hasRest  the rest of the whole name stands beside it: "إلى ميلر" may be all of Ella Miller
     */
    public static function isName(array $words, int $at, string $form, string $lang, bool $isSameLetters, bool $hasRest): ?bool
    {
        $word = $words[$at];
        $lang = $word->latin ? 'en' : ($lang === 'ur' ? 'ur' : 'ar');
        $form = self::key($form, $lang);
        $keys = [$form => true, self::key($word->text, $lang) => true, $form.'_'.self::key($words[$at + 1]->text ?? '', $lang) => true];

        return match (true) {
            array_intersect_key(self::lists()['words'][$lang], $keys) === [] => true,
            $isSameLetters || $hasRest || array_intersect_key(self::lists()['never'][$lang], $keys) === [] => null,
            default => false,
        };
    }

    private static function key(string $word, string $lang): string
    {
        $word = mb_strtolower((string) preg_replace('/['.Text::MARKS.']/u', '', $word));

        return $lang === 'ur' ? strtr($word, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ه' => 'ہ']) : $word;
    }

    /** @return array{words: array<string, array<string, true>>, never: array<string, array<string, true>>} */
    private static function lists(): array
    {
        if (self::$lists === null) {
            $file = json_decode((string) @file_get_contents(dirname(__DIR__, 5).'/resources/madad/words/small_words.json'), true);
            $lists = ['words' => [], 'never' => []];
            foreach (['ar', 'ur', 'en'] as $lang) {
                if (! isset($file['can_be_a_name'][$lang], $file['never_a_name'][$lang])) {
                    throw new RuntimeException('The small words for the page after a call are missing or broken.');
                }
                [$can, $never] = array_map(static fn (string $list): array => array_map(static fn (string $word): string => self::key($word, $lang), explode(' ', $file[$list][$lang])), ['can_be_a_name', 'never_a_name']);
                $sure = $never;
                if ($lang === 'ar') {
                    $sure = self::glued([...$never, ...self::changed($never, ['أ' => 'ا', 'إ' => 'ا'])], self::AND_SO);
                    $can = self::glued(self::written([...$can, ...$never]), [...self::AND_SO, ...self::IN_TO_AS]);
                }
                $lists['words'][$lang] = array_fill_keys(array_diff([...$can, ...$sure], self::NAMES), true);
                // "بلا" (without) is a word of its own, and "الان" may be Alan without his mark.
                $lists['never'][$lang] = array_diff_key(array_fill_keys($sure, true), array_flip(explode(' ', $file['can_be_a_name'][$lang])));
            }
            self::$lists = $lists;
        }

        return self::$lists;
    }

    /**
     * Each word in every way that people write it: "الى" for "إلى", "الان" for "الآن", "فى" and "فی" for "في".
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function written(array $words): array
    {
        foreach ([['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا'], ['ى' => 'ي'], ['ي' => 'ى'], ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ه' => 'ہ']] as $letters) {
            $words = array_values(array_unique([...$words, ...array_diff(self::changed($words, $letters), self::NAMES)]));
        }

        return $words;
    }

    /**
     * @param  list<string>  $words
     * @param  array<string, string>  $letters
     * @return list<string>
     */
    private static function changed(array $words, array $letters): array
    {
        return array_map(static fn (string $word): string => strtr($word, $letters), $words);
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $letters
     * @return list<string>
     */
    private static function glued(array $words, array $letters): array
    {
        return array_merge($words, ...array_map(static fn (string $letter): array => array_map(static fn (string $word): string => $letter.$word, $words), $letters));
    }
}
