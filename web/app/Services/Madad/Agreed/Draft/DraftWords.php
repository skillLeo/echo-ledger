<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Phrases;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use RuntimeException;

/** The word lists that only the preparing of a page needs (resources/madad/draft/words.json). Read once per process. */
final class DraftWords
{
    /** @var array<string, mixed>|null */
    private static ?array $table = null;

    /** @var array<string, Phrases> */
    private static array $phrases = [];

    /** So many words beside a day are looked at: "سے پہلے", "or any day before". */
    private const NEAR = 3;

    /** One of the phrases stands anywhere in the text. */
    public static function has(string $list, string $text, string $lang): bool
    {
        return Said::hasOf("draft {$list}", array_filter(self::table()[$list], is_array(...)), $text, $lang);
    }

    /** @return list<string> */
    public static function list(string $list, string $lang): array
    {
        return self::table()[$list][$lang] ?? [];
    }

    /** One of the phrases is the last thing in the text, an "on" or "the" behind it left aside. */
    public static function ends(string $list, string $text, string $lang): bool
    {
        $words = array_slice(Text::tokens($text, $lang), -self::NEAR);
        while ($words !== [] && in_array(end($words)->word, ['on', 'the', 'يوم', 'day'], true)) {
            array_pop($words);
        }

        return array_any(array_keys($words), static fn (int $at): bool => self::at($list, $words, $at, $lang) === count($words) - $at);
    }

    /** One of the phrases is the first thing in the text. */
    public static function begins(string $list, string $text, string $lang): bool
    {
        $words = array_slice(Text::tokens($text, $lang), 0, self::NEAR);

        return $words !== [] && preg_match('/^'.Text::SPACE.'*[.,;!?،؛۔]/u', $text) !== 1 && self::at($list, $words, 0, $lang) !== null;
    }

    /**
     * How many words the phrase at [$at] has; null: there is none.
     *
     * @param  list<Token>  $words
     */
    private static function at(string $list, array $words, int $at, string $lang): ?int
    {
        $all = self::table()[$list][$lang] ?? [];
        $phrases = self::$phrases["{$list} {$lang}"] ??= new Phrases(array_fill_keys($all, true), $lang, Book::data()['not_in']);

        return $phrases->at($words, $at)[1] ?? ($lang === 'ar' ? $phrases->at($words, $at, strip: true)[1] ?? null : null);
    }

    /** @return array{per: array<string, array<string, string>>, tax: array<string, array<string, string>>, in_price: array<string, string>, countries: array<string, string>} what code writes beside a value or a thing, and the money of each country */
    public static function said(): array
    {
        return array_intersect_key(self::table(), ['per' => 0, 'tax' => 0, 'in_price' => 0, 'countries' => 0]);
    }

    /** @return array<string, mixed> */
    private static function table(): array
    {
        if (self::$table === null) {
            $json = @file_get_contents(dirname(__DIR__, 5).'/resources/madad/draft/words.json');
            $table = $json === false ? null : json_decode($json, true);
            self::$table = is_array($table) ? $table : throw new RuntimeException('The words for the page after a call are missing or broken.');
        }

        return self::$table;
    }
}
