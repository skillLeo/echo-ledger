<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\KeyFacts\Phrases;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * What the words of a line say beside its value. Both stand on the page, and only the value goes into the memory, so words
 * that say "4,000 SAR" beside 5,000 are a page to which nobody can say yes.
 *
 * - An amount, a percent and a date stand in the words only when they are the line's own value.
 * - A weekday, a month and an hour must fit the line's day and hour. A line without them may say "Sunday to Thursday, 9 to 5".
 * - "Tomorrow" is another day for everybody who reads it later: never. Urdu کل in front of a price is "in total".
 * - A number alone ("8 pages", "iPhone 15") is fine, but not one that can be read as the price.
 * - "Not 5,000 SAR" is not 5,000, and "4 AM" is not 16:00.
 * - In doubt the words are refused: whoever wrote them can write them plainer.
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

    /** So many times more or less than the amount of the line, and a number can still be meant as it. */
    private const NEAR = 10;

    private const KEPT = 500;

    /** @var array<string, list<Fact>> */
    private static array $read = [];

    /** A coin's name with a slip in it ("4000 riyls") is looked for from this length on: shorter ones are near too many words. */
    private const COIN_LETTERS = 4;

    /** Arabic writes "the", "for" and "and" into the next word, and nobody counts such a word: 4000 للموقع, 4000 لتصميم الموقع. */
    private const ARABIC_THE = '/^[وفبك]?ال|^و?لل/u';

    private const ARABIC_FOR = '/^[لو]\p{L}{3}/u';

    /** @var array<string, array{price: Phrases, no_thing: array<string, true>, thing: array<string, true>, total: array<string, true>, not_of_another: array<string, true>, new_part: array<string, true>, is: array<string, true>, coins: list<string>}> by language */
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

        return array_any($words, static function (string $text, string $lang) use ($value, $own, $isName): bool {
            $facts = self::facts($text, $lang);

            return array_any($facts, static function (Fact $fact) use ($facts, $text, $lang, $value, $own, $isName): bool {
                $all = self::readings($fact);
                if (! $isName && array_any($all, static fn (Fact $one): bool => self::is($one, $own))) {
                    return self::isDenied($fact, $facts, $text, $lang);
                }

                return ! array_all($all, static fn (Fact $one): bool => match ($one->kind) {
                    'amount', 'percent', 'date' => false,
                    'number' => ! self::canBeMoney($one, $text, $lang, $value),
                    'weekday', 'month' => ! isset($value['date']),
                    'time' => ! isset($value['time']),
                    'day' => $one->value === 'kal' && isset(self::words($lang)['total'][self::behind($one, $text, $lang)->word ?? '']),
                    default => true,
                });
            });
        });
    }

    /**
     * What was said, and every other right reading of it: "nine fifty riyals" are 950 and 9.50.
     *
     * @return non-empty-list<Fact>
     */
    private static function readings(Fact $fact): array
    {
        return [$fact, ...array_map(static fn (array $also): Fact => new Fact($also[0], $also[1], $also[0] === 'number' ? $fact->unit : null, start: $fact->start, end: $fact->end), $fact->also)];
    }

    /**
     * Whether a "not" in the same part of the sentence denies the value: "no longer 5,000 SAR", "5,000 SAR is not the price",
     * 5000 ریال اب نہیں. Not when a word beside it says that it is about something else: "5,000 SAR not including VAT".
     *
     * @param  list<Fact>  $facts
     */
    private static function isDenied(Fact $fact, array $facts, string $text, string $lang): bool
    {
        ['not_of_another' => $another, 'new_part' => $newPart, 'is' => $is, 'thing' => $things] = self::words($lang);
        $tokens = Text::tokens($text, $lang);
        $in = static fn (int $from, int $to): array => array_filter($tokens, static fn (Token $token): bool => $token->start >= $from && $token->end <= $to);

        return array_any($facts, static function (Fact $not) use ($fact, $text, $lang, $tokens, $in, $another, $newPart, $is, $things): bool {
            $isBehind = $not->start >= $fact->end;
            [$from, $to] = $isBehind ? [$fact->end, $not->start] : [$not->end, $fact->start];
            if ($not->kind !== 'not' || preg_match('/[.,،۔؛;:!?\n]/u', mb_substr($text, $from, max(0, $to - $from))) === 1) {
                return false;
            }
            $between = $in($from, $to);
            $own = $in($not->start, $not->end);
            if (array_any([...$between, ...($isBehind ? $own : [])], static fn (Token $token): bool => isset($newPart[$token->word]) || ($lang === 'ar' && str_starts_with($token->text, 'و') && ! isset($things[$token->word])))) {
                return false;
            }
            if ($isBehind && $between !== [] && array_all($between, static fn (Token $token): bool => isset($is[$token->word]))) {
                return true;
            }
            $next = array_find($tokens, static fn (Token $token): bool => $token->start >= $not->end);

            return ! array_any([$next, ...($isBehind ? [...$own, ...array_slice($between, -1)] : [])], static fn (?Token $token): bool => $token !== null && isset($another[$token->word]));
        });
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
            'time' => is_numeric($fact->value) && isset($value['time']) && self::isHour($fact, self::minutes((string) $value['time'])),
            default => false,
        };
    }

    /** "At 4" can be both, "4 AM" and "04:00" are never 16:00. */
    private static function isHour(Fact $fact, int $minutes): bool
    {
        $half = in_array($fact->unit, ['am', 'pm'], true) ? $fact->unit : (preg_match('/(?<!\p{Nd})[0٠۰]\p{Nd}?\p{Z}?[:.٫]/u', $fact->text) === 1 ? 'am' : null);

        return ((int) $fact->value) % 720 === $minutes % 720 && ($half === null || $half === ($minutes < 720 ? 'am' : 'pm'));
    }

    /**
     * Whether somebody can read a number alone as the price: nothing that is counted stands behind it, and it stands beside a
     * word for a price, or on a line with an amount of about that size. In doubt it can.
     *
     * @param  Value  $value
     */
    private static function canBeMoney(Fact $fact, string $text, string $lang, array $value): bool
    {
        if (! is_numeric($fact->value)) {
            return false;
        }
        $money = isset($value['money'], $value['unit']) ? $value['money'] / 10 ** PageMoney::places((string) $value['unit']) : null;
        $size = abs($fact->value);
        $behind = self::behind($fact, $text, $lang);
        if ($behind !== null && self::isCounted($behind, $lang, $size, $money)) {
            return false;
        }
        if (self::namesAPrice($text, $lang)) {
            return true;
        }
        $isYear = $size >= self::YEARS[0] && $size <= self::YEARS[1] && (float) $size !== $money;

        return $money !== null && ! $isYear && ($size >= self::SMALL || $size * self::NEAR >= $money);
    }

    /** The next word, when only a space or a hyphen stands before it. */
    private static function behind(Fact $fact, string $text, string $lang): ?Token
    {
        $next = array_find(Text::tokens($text, $lang), static fn (Token $token): bool => $token->start >= $fact->end);

        return $next !== null && in_array(trim($next->gap), ['', '-'], true) ? $next : null;
    }

    /**
     * Whether the word behind a number is a thing that is counted: "8 pages", and not "4000 for", "4000 please" or "4000 riyls".
     * Near the amount of the line a word that no list knows proves nothing: "4,000 flat".
     */
    private static function isCounted(Token $behind, string $lang, float $size, ?float $money): bool
    {
        ['no_thing' => $nothing, 'thing' => $things, 'coins' => $coins] = self::words($lang);
        if (isset($things[$behind->word])) {
            return true;
        }
        if (preg_match('/^['.Text::LETTER.']{2}/u', $behind->word) !== 1 || isset($nothing[$behind->word])
            || ($lang === 'ar' && (preg_match(self::ARABIC_THE, $behind->text) === 1 || preg_match(self::ARABIC_FOR, $behind->text) === 1))
            || ($money !== null && $size * self::NEAR >= $money && $size <= $money * self::NEAR)) {
            return false;
        }

        return $size < self::SMALL || ! array_any($coins, static fn (string $coin): bool => Text::oneSlip($coin, $behind->word));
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

    /** @return array{price: Phrases, no_thing: array<string, true>, thing: array<string, true>, total: array<string, true>, not_of_another: array<string, true>, new_part: array<string, true>, is: array<string, true>, coins: list<string>} */
    private static function words(string $lang): array
    {
        if (! isset(self::$words[$lang])) {
            $all = static fn (array $lists): array => array_values(array_unique(array_merge(...array_values(array_filter($lists, is_array(...))))));
            $folded = static fn (array $words): array => array_fill_keys(array_map(static fn (string $word): string => Text::fold($word, $lang), $words), true);
            ['units' => $units, 'when' => $when, 'not_in' => $notIn] = Book::data();
            $price = $all(array_intersect_key($units['late_money'], ['price_before' => 0, 'price_behind' => 0]));
            self::$words[$lang] = [
                'price' => new Phrases(array_combine($price, $price), $lang, $notIn),
                'no_thing' => $folded([...$all(PageWords::table()['no_thing_counted']), ...$all(array_column($units['small_money'], 'words'))]),
                'thing' => $folded($all(PageWords::table()['thing_counted'])),
                'total' => $folded($all($when['kal_total'])),
                'not_of_another' => $folded($all(PageWords::table()['not_of_another'])),
                'new_part' => $folded($all(PageWords::table()['new_part'])),
                'is' => $folded($all(PageWords::table()['is'])),
                'coins' => array_values(array_filter(array_map(strval(...), array_keys($folded($all($units['currency'])))), static fn (string $coin): bool => ! str_contains($coin, ' ') && mb_strlen($coin) >= self::COIN_LETTERS)),
            ];
        }

        return self::$words[$lang];
    }

    private static function minutes(string $time): int
    {
        [$hours, $minutes] = array_map(intval(...), explode(':', $time));

        return $hours * 60 + $minutes;
    }
}
