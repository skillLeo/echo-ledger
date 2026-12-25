<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Text;
use RuntimeException;

/**
 * The words the gates look for around a value ("not included", "at least", "last year"): resources/madad/facts/words.json.
 * One line often mixes languages, so every list is looked for in all of them.
 */
final class Words
{
    /** @var array<string, array<string, list<string>>>|null */
    private static ?array $lists = null;

    /** @var array<string, array<string, list<list<string>>>> phrases as folded words, by folding, list and first word */
    private static array $phrases = [];

    public static function has(string $list, string $text, string $lang): bool
    {
        return self::spans($list, $text, $lang) !== [];
    }

    /**
     * Where phrases of [$list] stand in [$text], in characters, the longest one at each place.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function spans(string $list, string $text, string $lang): array
    {
        $phrases = self::phrases($list, $lang);
        $tokens = Text::tokens($text, $lang);
        $spans = [];
        for ($i = 0; $i < count($tokens); $i++) {
            $best = 0;
            foreach (self::forms($tokens[$i]->word) as $first) {
                foreach ($phrases[$first] ?? [] as $phrase) {
                    $length = count($phrase);
                    for ($j = 1; $j < $length && isset($tokens[$i + $j]) && $tokens[$i + $j]->word === $phrase[$j]; $j++);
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

    /** A phrase of [$list] is the first thing that is said in [$text]. */
    public static function startsWith(string $list, string $text, string $lang): bool
    {
        $first = Text::tokens($text, $lang)[0] ?? null;

        return $first !== null && (self::spans($list, $text, $lang)[0][0] ?? null) === $first->start;
    }

    /**
     * Where one of [$names] stands in [$text]: "the app", "للتطبيق". The names are what the source itself calls a thing.
     *
     * @param  list<string>  $names
     * @return list<array{0: int, 1: int}> in characters
     */
    public static function places(array $names, string $text, string $lang): array
    {
        $tokens = Text::tokens($text, $lang);
        $words = array_map(static fn ($token): string => $token->word, $tokens);
        $places = [];
        foreach ($names as $name) {
            $wanted = array_map(static fn ($token): string => $token->word, Text::tokens($name, $lang));
            if (mb_strlen(implode('', $wanted), 'UTF-8') < 3) {
                continue;
            }
            for ($i = 0; $i + count($wanted) <= count($words); $i++) {
                if (array_intersect(self::forms($words[$i]), self::forms($wanted[0])) !== [] && array_slice($words, $i + 1, count($wanted) - 1) === array_slice($wanted, 1)) {
                    $places[] = [$tokens[$i]->start, $tokens[$i + count($wanted) - 1]->end];
                }
            }
        }

        return $places;
    }

    /** @return list<string> the word itself, and without the Arabic letters that grow onto it */
    private static function forms(string $word): array
    {
        return array_values(array_unique([$word, ...array_column(Text::arabicPrefixes($word), 1)]));
    }

    /** @return array<string, list<list<string>>> by their first word */
    private static function phrases(string $list, string $lang): array
    {
        $folding = $lang === 'ur' ? 'ur' : 'ar';
        if (isset(self::$phrases["{$folding} {$list}"])) {
            return self::$phrases["{$folding} {$list}"];
        }
        $out = [];
        foreach (self::lists()[$list] ?? throw new RuntimeException("No list of words named {$list}.") as $phrases) {
            foreach ($phrases as $phrase) {
                $words = array_map(static fn ($token): string => $token->word, Text::tokens($phrase, $lang));
                if ($words !== []) {
                    $out[$words[0]][] = $words;
                }
            }
        }

        return self::$phrases["{$folding} {$list}"] = $out;
    }

    /** @return array<string, array<string, list<string>>> */
    private static function lists(): array
    {
        if (self::$lists === null) {
            $path = dirname(__DIR__, 4).'/resources/madad/facts/words.json';
            $table = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            self::$lists = is_array($table) && is_array($table['lists'] ?? null) ? $table['lists'] : throw new RuntimeException('The table of words for the facts is missing or broken.');
        }

        return self::$lists;
    }
}
