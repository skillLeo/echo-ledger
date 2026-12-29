<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use RuntimeException;

/**
 * Small words that sound like a name in other letters: "إلى" (to) like Ella, "کے" (of) like Kay, "the" like "طه". They are no
 * name. A few are also how the name is written, "جو" is Joe and "who": there the place in the line decides, and when it
 * does not, nobody can tell (small_words.json).
 */
final class SmallWords
{
    /** @var array{words: array<string, array<string, true>>, names_too: array<string, list<array{names: list<string>, behind?: list<string>, before?: list<string>, word_before?: string, always_behind_a_word?: bool}>>, only_a_name: array<string, array{behind?: list<string>, before?: list<string>, but_also: array<string, true>}>}|null */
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
        foreach (self::file()['names_too'][$lang] as $too) {
            if (in_array(mb_strtolower($name), $too['names'], true) && in_array(self::bare($form), $too['names'], true)) {
                return $hasRest ? true : self::byPlace($too, $words, $at, $form);
            }
        }
        $small = self::file()['words'][$lang];
        if (! isset($small[self::key($form, $lang)]) && ! isset($small[self::key($word->text, $lang)])) {
            return true;
        }
        $only = self::file()['only_a_name'][$lang] ?? null;
        $isWhole = self::bare($form) === self::bare($word->text) || ! isset($small[self::key($word->text, $lang)]);

        // "رہے کو" and "إلى بل" are no Urdu and no Arabic, unless somebody is called so.
        return $hasRest || ($only !== null && $isWhole && ! isset($only['but_also'][self::key($form, $lang)]) && self::isThere($only, $words, $at, $form)) ? null : false;
    }

    /**
     * @param  array{names: list<string>, behind?: list<string>, before?: list<string>, word_before?: string, always_behind_a_word?: bool}  $too
     * @param  list<Token>  $words
     */
    private static function byPlace(array $too, array $words, int $at, string $form): ?bool
    {
        $word = $words[$at];
        if ($word->latin) {
            // "Send it to May" and "We may send it"; at the beginning of a sentence each word has a capital.
            $isFirst = $at === 0 || preg_match('/[.!?:;،۔؟؛\n]/u', $word->gap) === 1;

            return preg_match('/^\p{Lu}/u', $word->text) === 1 ? ($isFirst ? null : true) : false;
        }
        if (isset($too['word_before'])) {
            return str_starts_with(self::next($words, $at), $too['word_before']) ? null : true;
        }

        if (self::isThere($too, $words, $at, $form)) {
            return true;
        }
        // "کے" (of) has a word in front, also when that was a name that is taken out already.
        $isBehind = ($at > 0 || str_contains($word->gap, '…')) && preg_match('/[.!?:;،۔؟؛\n]/u', $word->gap) !== 1;

        return ($too['always_behind_a_word'] ?? false) && $isBehind ? false : null;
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

    /** @return array{words: array<string, array<string, true>>, names_too: array<string, list<array{names: list<string>, behind?: list<string>, before?: list<string>, word_before?: string, always_behind_a_word?: bool}>>, only_a_name: array<string, array{behind?: list<string>, before?: list<string>, but_also: array<string, true>}>} */
    private static function file(): array
    {
        if (self::$file === null) {
            $file = json_decode((string) @file_get_contents(dirname(__DIR__, 5).'/resources/madad/words/small_words.json'), true);
            if (! isset($file['words']['ar'], $file['words']['ur'], $file['words']['en'], $file['names_too']['ar'], $file['names_too']['ur'], $file['names_too']['en'], $file['only_a_name']['ar'], $file['only_a_name']['ur'])) {
                throw new RuntimeException('The small words for the page after a call are missing or broken.');
            }
            $words = [];
            foreach ($file['words'] as $lang => $all) {
                $words[$lang] = self::keys($all, $lang);
            }
            $too = array_map(static fn (array $rows): array => array_map(static fn (array $row): array => [...$row, 'names' => array_map(self::bare(...), explode(' ', $row['names']))], $rows), $file['names_too']);
            $only = [];
            foreach ($file['only_a_name'] as $lang => $place) {
                $only[$lang] = [...$place, 'but_also' => self::keys($place['but_also'], $lang)];
            }
            self::$file = ['words' => $words, 'names_too' => $too, 'only_a_name' => $only];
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
