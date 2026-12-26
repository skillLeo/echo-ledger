<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\KeyFacts\Phrases;
use App\Services\Madad\KeyFacts\Text;

/**
 * What the words of a line say beside its value. Both stand on the page, and only the value goes into the memory, so words
 * that say "4,000 SAR" beside 5,000 are a page to which nobody can say yes.
 *
 * - An amount, a percent and a date stand in the words only when they are the line's own value.
 * - A weekday, a month and an hour must fit the line's day and hour. A line without them may say "Sunday to Thursday, 9 to 5".
 * - "Tomorrow" is another day for everybody who reads it later: never.
 * - A number alone ("8 pages", "iPhone 15") is fine, but not one that can be read as the price.
 *
 * The words are read by the same reader as a call (KeyFacts).
 *
 * @phpstan-import-type Value from Body
 */
final class PageSays
{
    /** A smaller number with nothing counted behind it is a part of a name, when it is also far from the amount. */
    private const SMALL = 100;

    private const YEARS = [2020, 2039];

    private const KEPT = 500;

    /** @var array<string, list<Fact>> */
    private static array $read = [];

    /** @var array<string, array{price: Phrases, no_thing: array<string, true>}> by language */
    private static array $words = [];

    /**
     * Whether the words of a line say another value than it has.
     *
     * @param  array<string, string>  $words  by language
     * @param  Value  $value
     * @param  bool  $isName  what the line is called stays when its value changes: it says no value at all
     */
    public static function another(array $words, array $value, bool $isName = false): bool
    {
        // What is counted again with each new price is never written out in words.
        $own = isset($value['of']) || isset($value['rest_of']) ? array_diff_key($value, ['money' => 0]) : $value;

        return array_any($words, static fn (string $text, string $lang): bool => array_any(self::facts($text, $lang), static function (Fact $fact) use ($text, $lang, $value, $own, $isName): bool {
            $isIt = static fn (): bool => ! $isName && self::is($fact, $own);

            return ! match ($fact->kind) {
                'amount', 'percent', 'date' => $isIt(),
                'number' => ! self::canBeMoney($fact, $text, $lang, $value) || $isIt(),
                'weekday', 'month' => ! isset($value['date']) || $isIt(),
                'time' => ! isset($value['time']) || $isIt(),
                'day' => false,
                default => true,
            };
        }));
    }

    /**
     * Whether words that belong to no line, such as the title, say an amount or a percent.
     *
     * @param  array<string, string>  $words
     */
    public static function money(array $words): bool
    {
        return array_any($words, static fn (string $text, string $lang): bool => array_any(self::facts($text, $lang), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'percent'], true)));
    }

    /** @param  Value  $value */
    private static function is(Fact $fact, array $value): bool
    {
        $day = isset($value['date']) ? new \DateTimeImmutable((string) $value['date'], new \DateTimeZone('UTC')) : null;

        return match ($fact->kind) {
            'amount', 'number' => isset($value['money'], $value['unit']) && ($fact->unit === null || Lists::all()->sameMoney($fact->unit, (string) $value['unit']))
                && is_numeric($fact->value) && round($fact->value * 10 ** PageMoney::places((string) $value['unit'])) === (float) $value['money'],
            'percent' => is_numeric($fact->value) && (float) $fact->value === (float) ($value['percent'] ?? -1),
            'date' => $day !== null && (string) $fact->value === implode('-', array_slice(explode('-', $day->format('j-n')), 0, substr_count((string) $fact->value, '-') + 1))
                && ($fact->unit === null || (string) $fact->unit === $day->format('Y')),
            'weekday' => $day !== null && (string) $fact->value === strtolower($day->format('l')),
            'month' => $day !== null && (string) $fact->value === $day->format('n'),
            'time' => is_numeric($fact->value) && isset($value['time']) && ((int) $fact->value) % 720 === self::minutes((string) $value['time']) % 720,
            default => false,
        };
    }

    /**
     * Whether somebody can read a number alone as the price: nothing that is counted stands behind it, and it stands beside a
     * word for a price, or on a line with an amount of about that size.
     *
     * @param  Value  $value
     */
    private static function canBeMoney(Fact $fact, string $text, string $lang, array $value): bool
    {
        if (! is_numeric($fact->value)) {
            return false;
        }
        $behind = array_find(Text::tokens($text, $lang), static fn ($token): bool => $token->start >= $fact->end);
        if ($behind !== null && trim($behind->gap) === '' && preg_match('/^['.Text::LETTER.']/u', $behind->word) === 1 && ! isset(self::words($lang)['no_thing'][$behind->word])) {
            return false;
        }
        if (self::namesAPrice($text, $lang)) {
            return true;
        }
        $money = isset($value['money'], $value['unit']) ? $value['money'] / 10 ** PageMoney::places((string) $value['unit']) : null;
        $isYear = $fact->value >= self::YEARS[0] && $fact->value <= self::YEARS[1] && (float) $fact->value !== $money;

        return $money !== null && ! $isYear && ($fact->value >= self::SMALL || $fact->value * 10 >= $money);
    }

    private static function namesAPrice(string $text, string $lang): bool
    {
        $words = Text::tokens($text, $lang);
        $price = self::words($lang)['price'];

        return array_any(array_keys($words), static fn (int $at): bool => $price->at($words, $at) !== null || ($lang === 'ar' && $price->at($words, $at, strip: true) !== null));
    }

    /**
     * The words that are written for one language are read in it, and once more as what they look like: somebody types Urdu in
     * Latin letters into the English field.
     *
     * @return list<Fact>
     */
    private static function facts(string $text, string $lang): array
    {
        if (count(self::$read) > self::KEPT) {
            self::$read = [];
        }

        return self::$read[$lang.' '.$text] ??= array_merge(...array_map(static fn (string $as): array => KeyFacts::read($text, $as), array_values(array_unique([$lang, KeyFacts::guessLang($text)]))));
    }

    /** @return array{price: Phrases, no_thing: array<string, true>} */
    private static function words(string $lang): array
    {
        if (! isset(self::$words[$lang])) {
            $price = array_unique(array_merge(...array_values(array_intersect_key(Book::data()['units']['late_money'], ['price_before' => 0, 'price_behind' => 0]))));
            $table = PageWords::table()['no_thing_counted'];
            $nothing = array_map(static fn (string $word): string => Text::fold($word, $lang), array_merge(...array_values(array_filter($table, is_array(...)))));
            self::$words[$lang] = ['price' => new Phrases(array_combine($price, $price), $lang, Book::data()['not_in']), 'no_thing' => array_fill_keys($nothing, true)];
        }

        return self::$words[$lang];
    }

    private static function minutes(string $time): int
    {
        [$hours, $minutes] = array_map(intval(...), explode(':', $time));

        return $hours * 60 + $minutes;
    }
}
