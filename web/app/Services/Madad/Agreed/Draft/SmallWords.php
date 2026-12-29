<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use RuntimeException;

/**
 * Small words that sound like a name in other letters. A few are never how a person is written: "إلى" (to) is no Ella and "the"
 * no "طه". Any other one may be the person, "جو" is Joe and "who": then it is the name only where the place in the line proves
 * it, and else nobody can tell (small_words.json).
 */
final class SmallWords
{
    /** @var array{words: array<string, array<string, true>>, never_a_name: array<string, array<string, true>>, behind_a_word: array<string, array<string, true>>, names_too: array<string, list<array{names: list<string>, behind?: list<string>, before?: list<string>, word_before?: string}>>, only_a_name: array<string, array{behind?: list<string>, before?: list<string>, but_also: array<string, true>}>}|null */
    private static ?array $file = null;

    /**
     * Whether the word at [$at] of a line, which sounds like [$name] in other letters, is that name. null: nobody can tell.
     *
     * @param  list<Token>  $words  the line
     * @param  string  $form  the word, or what is left of it without "and", "to" or "the" in front
     * @param  bool  $hasRest  the rest of the whole name stands beside it: "بروس لي" is Bruce Lee
     */
    public static function isName(string $name, array $words, int $at, string $form, string $lang, bool $hasRest = false): ?bool
    {
        $word = $words[$at];
        $lang = $word->latin ? 'en' : ($lang === 'ur' ? 'ur' : 'ar');
        $keys = array_flip([self::key($form, $lang), self::key($word->text, $lang)]);
        $isOneOf = static fn (string $list): bool => array_intersect_key(self::file()[$list][$lang] ?? [], $keys) !== [];
        // "دکان کے لیے": "of" needs a word in front. And a name in Latin letters has its capital.
        $isWord = ($isOneOf('behind_a_word') && self::isBehind($words, $at)) || ($word->latin && ! self::hasCapital($word));
        foreach (self::file()['names_too'][$lang] as $too) {
            if (in_array(mb_strtolower($name), $too['names'], true) && in_array(self::bare($form), $too['names'], true)) {
                return $hasRest || self::isProved($too, $words, $at, $form) ? true : ($isWord ? false : null);
            }
        }
        if (! $isOneOf('words')) {
            return true;
        }
        $only = self::file()['only_a_name'][$lang] ?? null;

        // "إلى مع" is no Arabic, unless somebody is called so.
        return $hasRest || (! $isWord && ! $isOneOf('never_a_name')) || ($only !== null && ! isset($only['but_also'][self::key($form, $lang)]) && self::isThere($only, $words, $at, $form)) ? null : false;
    }

    /**
     * Whether the place in the line leaves nothing but the name.
     *
     * @param  array{names: list<string>, behind?: list<string>, before?: list<string>, word_before?: string}  $too
     * @param  list<Token>  $words
     */
    private static function isProved(array $too, array $words, int $at, string $form): bool
    {
        return match (true) {
            // "Send it to May" and "We may send it"; at the beginning of a sentence each word has a capital.
            $words[$at]->latin => self::hasCapital($words[$at]) && self::isBehind($words, $at),
            isset($too['word_before']) => ! str_starts_with(self::next($words, $at), $too['word_before']),
            default => self::isThere($too, $words, $at, $form),
        };
    }

    /**
     * Whether another word stands in front in the same sentence, also when that was a name that is taken out already.
     *
     * @param  list<Token>  $words
     */
    private static function isBehind(array $words, int $at): bool
    {
        return ($at > 0 || str_contains($words[$at]->gap, '…')) && preg_match('/[.!?:;،۔؟؛\n]/u', $words[$at]->gap) !== 1;
    }

    private static function hasCapital(Token $word): bool
    {
        return preg_match('/^\p{Lu}/u', $word->text) === 1;
    }

    /**
     * Whether the word stands behind one of [$place]'s words, or before one.
     *
     * @param  array{behind?: list<string>, before?: list<string>, ...}  $place
     * @param  list<Token>  $words
     */
    private static function isThere(array $place, array $words, int $at, string $form): bool
    {
        $word = $words[$at];
        $last = match (true) {
            self::bare($form) !== self::bare($word->text) => mb_substr(self::bare($word->text), 0, -mb_strlen(self::bare($form))),
            $at > 0 && trim($word->gap) === '' => self::bare($words[$at - 1]->text),
            default => '',
        };

        // "وإلى" is "إلى" with an "and".
        return in_array($last, $place['behind'] ?? [], true) || in_array((string) preg_replace('/^و/u', '', $last), $place['behind'] ?? [], true)
            || in_array(self::next($words, $at), $place['before'] ?? [], true);
    }

    /** @param  list<Token>  $words */
    private static function next(array $words, int $at): string
    {
        return isset($words[$at + 1]) && trim($words[$at + 1]->gap) === '' ? self::bare($words[$at + 1]->text) : '';
    }

    private static function bare(string $word): string
    {
        return mb_strtolower((string) preg_replace('/['.Text::MARKS.']/u', '', $word));
    }

    /** One way to write a small word. But "على" is never "علي", and "ألينا" (Alina) never "إلينا". */
    private static function key(string $word, string $lang): string
    {
        return strtr(self::bare($word), $lang === 'ur'
            ? ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ه' => 'ہ']
            : ['ی' => 'ي', 'ک' => 'ك', 'ہ' => 'ه']);
    }

    /** @return array{words: array<string, array<string, true>>, never_a_name: array<string, array<string, true>>, behind_a_word: array<string, array<string, true>>, names_too: array<string, list<array{names: list<string>, behind?: list<string>, before?: list<string>, word_before?: string}>>, only_a_name: array<string, array{behind?: list<string>, before?: list<string>, but_also: array<string, true>}>} */
    private static function file(): array
    {
        if (self::$file === null) {
            $file = json_decode((string) @file_get_contents(dirname(__DIR__, 5).'/resources/madad/words/small_words.json'), true);
            if (! isset($file['words']['ar'], $file['words']['ur'], $file['words']['en'], $file['names_too']['ar'], $file['names_too']['ur'], $file['names_too']['en'], $file['only_a_name']['ar'], $file['only_a_name']['ur'], $file['never_a_name']['ar'], $file['never_a_name']['ur'], $file['never_a_name']['en'], $file['behind_a_word']['ur'])) {
                throw new RuntimeException('The small words for the page after a call are missing or broken.');
            }
            $lists = ['words' => [], 'never_a_name' => [], 'behind_a_word' => []];
            foreach (array_keys($lists) as $list) {
                foreach ($file[$list] as $lang => $all) {
                    $lists[$list][$lang] = self::keys($all, $lang);
                }
            }
            $too = array_map(static fn (array $rows): array => array_map(static fn (array $row): array => [...$row, 'names' => array_map(self::bare(...), explode(' ', $row['names']))], $rows), $file['names_too']);
            $only = [];
            foreach ($file['only_a_name'] as $lang => $place) {
                $only[$lang] = [...$place, 'but_also' => self::keys($place['but_also'], $lang)];
            }
            self::$file = [...$lists, 'names_too' => $too, 'only_a_name' => $only];
        }

        return self::$file;
    }

    /** @return array<string, true> also without the mark on the first letter, as many write: "الى" is "إلى" */
    private static function keys(string $words, string $lang): array
    {
        $keys = array_map(static fn (string $word): string => self::key($word, $lang), explode(' ', $words));

        return array_fill_keys([...$keys, ...array_map(static fn (string $key): string => strtr($key, ['أ' => 'ا', 'إ' => 'ا']), $keys)], true);
    }
}
