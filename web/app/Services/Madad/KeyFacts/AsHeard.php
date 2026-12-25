<?php

namespace App\Services\Madad\KeyFacts;

/** English words as an engine writes them in Urdu or Arabic letters: ڈیرہمز is درہم (`as_heard` in the lists). */
final class AsHeard
{
    /** @var array<string, array<string, string>> language => spelling => usual word, both folded */
    private static array $words = [];

    /**
     * The usual word for one that an engine writes in many ways, and the word itself when it is none. In Arabic with the letter
     * that stands before it, and without an article, which such a word has none of in the lists: الثرسدي, بالثرسدي.
     */
    public static function usual(string $folded, string $lang): string
    {
        if (($lang !== 'ur' && $lang !== 'ar') || preg_match('/[^\x00-\x7F]/', $folded) !== 1) {
            return $folded;
        }
        $all = self::all($lang);
        if (isset($all[$folded]) || $lang === 'ur') {
            return $all[$folded] ?? $folded;
        }
        foreach (['ال' => '', 'وال' => 'و', 'و' => 'و', 'بال' => 'ب', 'ب' => 'ب', 'لل' => 'ل', 'ل' => 'ل'] as $before => $letter) {
            if (str_starts_with($folded, $before) && isset($all[substr($folded, strlen($before))])) {
                return $letter.$all[substr($folded, strlen($before))];
            }
        }

        return $folded;
    }

    /**
     * Every spelling with its usual word.
     *
     * @return array<string, string>
     */
    public static function all(string $lang): array
    {
        return self::$words[$lang] ??= self::read($lang);
    }

    /** After another folder of tables was chosen. */
    public static function forget(): void
    {
        self::$words = [];
    }

    /** @return array<string, string> */
    private static function read(string $lang): array
    {
        $out = [];
        foreach (Book::data()['as_heard'][$lang] as $word => $patterns) {
            $usual = Text::fold($word, $lang);
            foreach ($patterns as $pattern) {
                foreach (self::spellings($pattern) as $spelling) {
                    $folded = Text::fold($spelling, $lang);
                    if ($folded !== $usual) {
                        $out[$folded] ??= $usual;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Every spelling of a pattern: `ج(|ا)ن` is جن and جان.
     *
     * @return list<string>
     */
    private static function spellings(string $pattern): array
    {
        $parts = explode('(', $pattern);
        $out = [array_shift($parts)];
        foreach ($parts as $part) {
            [$letters, $rest] = [...explode(')', $part, 2), ''];
            $next = [];
            foreach ($out as $begin) {
                foreach (explode('|', $letters) as $x) {
                    $next[] = $begin.$x.$rest;
                }
            }
            $out = $next;
        }

        return $out;
    }
}
