<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use RuntimeException;

/**
 * Short lines that code can say in every language of a page by itself (resources/madad/words/two_languages.json): "Not in this
 * price", "Send the photos", "8 pages". Only a whole line counts, never a part of one, so nothing is put together from pieces.
 */
final class FixedLines
{
    /** @var array{lines: array<string, array<string, array<string, string>>>, counted: array<string, array<string, array<string, string|array<string, string>>>>}|null by language and by words */
    private static ?array $table = null;

    /** @return string|null null: code does not know this line */
    public static function say(string $text, string $from, string $to): ?string
    {
        $table = self::table();
        $words = array_column(Text::tokens($text, $from), 'text');
        // "Goods?" asks and "Goods: 2-3" is more than its words.
        if ($words === [] || preg_match('/[^\p{L}\p{M}\p{N}\p{Cf}\s.۔,،\']/u', $text) === 1) {
            return null;
        }
        $line = $table['lines'][$from][self::key($words, $from)][$to] ?? null;
        $numbers = array_values(array_filter($words, static fn (string $word): bool => preg_match('/^\p{Nd}{1,2}$/u', $word) === 1));
        if ($line !== null || count($numbers) !== 1) {
            return $line;
        }
        $n = (int) Text::fold($numbers[0], $from);
        $counted = $table['counted'][$from][self::key(array_map(static fn (string $word): string => $word === $numbers[0] ? 'n' : $word, $words), $from)][$to] ?? null;

        // For 1 and 2 the words are others.
        return $counted === null || $n < 3 ? null : str_replace('{n}', (string) $n, is_array($counted) ? $counted[$n <= 10 ? 'few' : 'many'] : $counted);
    }

    /** @param  list<string>  $words */
    private static function key(array $words, string $lang): string
    {
        return implode(' ', array_map(static fn (string $word): string => Text::fold($word, $lang), $words));
    }

    /** @return array{lines: array<string, array<string, array<string, string>>>, counted: array<string, array<string, array<string, string|array<string, string>>>>} */
    private static function table(): array
    {
        if (self::$table !== null) {
            return self::$table;
        }
        $file = json_decode((string) @file_get_contents(dirname(__DIR__, 5).'/resources/madad/words/two_languages.json'), true);
        if (! isset($file['things'], $file['lines'], $file['counted']['lines'])) {
            throw new RuntimeException('The fixed lines for the page after a call are missing or broken.');
        }
        $key = static fn (string $text, string $lang): string => self::key(array_map(static fn (Token $word): string => $word->text, Text::tokens($text, $lang)), $lang);
        $table = ['lines' => [], 'counted' => []];
        foreach ($file['lines'] as $line) {
            $isWithThing = str_contains($line['en'][0], '{thing}');
            foreach ($isWithThing ? $file['things'] : [[]] as $thing) {
                $say = static fn (string $lang, string $text): string => str_replace('{thing}', $thing[$lang] ?? '', $text);
                $first = array_map(static fn (string $lang): string => $say($lang, $line[$lang][0]), ['en' => 'en', 'ar' => 'ar', 'ur' => 'ur']);
                foreach (['en', 'ar', 'ur'] as $lang) {
                    foreach ($line[$lang] as $text) {
                        $table['lines'][$lang][$key($say($lang, $text), $lang)] ??= $first;
                    }
                }
            }
        }
        foreach ($file['counted']['lines'] as $line) {
            foreach ($line as $lang => $forms) {
                foreach ((array) $forms as $form) {
                    $table['counted'][$lang][$key(str_replace('{n}', 'n', $form), $lang)] ??= $line;
                }
            }
        }

        return self::$table = $table;
    }
}
