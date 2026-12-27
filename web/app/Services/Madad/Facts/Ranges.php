<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;

/** Two values said in one breath: "4 to 5 thousand", "between four and five", "200, 250", "two weeks, three". Neither of the two is it. */
final class Ranges
{
    private const NUMBERS = ['amount', 'number', 'percent', 'duration'];

    private const DAYS = ['date', 'day', 'weekday', 'month', 'time'];

    /** "Four, five thousand": the word for the size is said once, behind the second number. */
    private const SIZES = [1, 100, 1_000, 100_000, 10_000_000];

    /** The second number of a range is at most so many times the first. */
    private const NEAR = 2;

    /** The longest number has so many words. */
    private const WORDS = 8;

    /** Words that may stand behind the second number and name no thing it counts. */
    private const NO_THING = ['filler', 'links', 'takes_behind', 'roughly', 'roughly_in_clause', 'limit_after', 'at_latest', 'with_yes', 'maybe', 'fee'];

    public static function holds(Line $line, Fact $fact): bool
    {
        $isDay = in_array($fact->kind, self::DAYS, true);
        $family = $isDay ? self::DAYS : self::NUMBERS;
        // "Eight five" for 8,500 is one price in two numbers.
        $all = array_values(array_filter($line->facts(), static fn (Fact $f): bool => in_array($f->kind, $family, true) && ($f->start < $fact->start || $f->end > $fact->end)));
        $all[] = $fact;
        usort($all, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);
        foreach ($all as $n => $one) {
            $next = $all[$n + 1] ?? null;
            if ($next !== null && in_array($fact->start, [$one->start, $next->start], true) && self::isLinked($line, $one, $next, $isDay)) {
                return true;
            }
        }

        return ! $isDay && self::isCounting($line, $fact);
    }

    private static function isLinked(Line $line, Fact $one, Fact $next, bool $isDay): bool
    {
        $lang = $line->lang();
        $fold = static fn (array $list): array => array_map(static fn (string $word): string => Text::fold($word, $lang), $list);
        $between = mb_substr($line->text, $one->end, $next->start - $one->end, 'UTF-8');
        $words = array_values(array_diff(array_map(static fn ($token): string => $token->word, Text::tokens($between, $lang)), ['the', 'a', 'an']));
        $link = Book::data()['range_link'];
        if ($words === []) {
            // "chaar paanch hazaar", "4-5", "جمعرات جمعہ". A comma or a full stop parts them, "Thursday 14 January" is one
            // day, and in "five five thousand" somebody only starts again.
            // "300 riyals one hour", "آدھے تین مہینے بعد": the first one is whole, the second says something else.
            if (! $isDay && ($one->unit !== null || ($one->kind === 'percent' && $next->kind === 'duration')) && $one->kind !== $next->kind) {
                return false;
            }
            $isPair = $isDay ? $one->kind === $next->kind && $one->value !== $next->value && ! self::isDenied($line, $one) : ! self::isStutter($one, $next, $lang);

            return $isPair && preg_match('/^[\s\-–—~]*$/u', $between) === 1;
        }
        // "12 up to 40", "بارہ سے لے کر چالیس تک". "5,000 riyals, up to 10 pages" is a price and a count.
        if (($one->unit === null || $one->kind === $next->kind) && Nearby::isOnly(['range_links'], $between, $lang)) {
            return true;
        }
        if (count($words) !== 1) {
            return false;
        }
        $before = Text::tokens(mb_substr($line->text, 0, $one->start, 'UTF-8'), $lang);

        return in_array($words[0], $fold($link['words']), true)
            || ($before !== [] && in_array(end($before)->word, $fold($link['between']), true) && in_array($words[0], $fold(['and', 'و', 'اور', 'aur']), true));
    }

    /** "مو الخميس الأحد": the first of the two is only named to be put away. */
    private static function isDenied(Line $line, Fact $one): bool
    {
        return array_filter($line->facts(), static fn (Fact $not): bool => $not->kind === 'not' && $not->end <= $one->start && Nearby::words($line, $not->end, $one->start) === 0) !== [];
    }

    /** "Five five thousand", "پانچ پانچ ہزار": the first word is said twice. */
    private static function isStutter(Fact $one, Fact $next, string $lang): bool
    {
        $words = static fn (Fact $fact): array => array_map(static fn ($token): string => $token->word, Text::tokens($fact->text, $lang));

        return count($words($one)) === 1 && $words($one)[0] === ($words($next)[0] ?? null);
    }

    // ---- Two numbers and nothing but a comma, or nothing at all, between them --------------------------------------

    /**
     * "200, 250 riyals", "bees, pachees page", "two weeks, three". Here the small numbers count that are other words too ("do",
     * "two", "ألف").
     */
    private static function isCounting(Line $line, Fact $fact): bool
    {
        if (! is_numeric($fact->value) || $fact->value <= 0) {
            return false;
        }
        $numbers = $line->once('numbers in a row', static fn (): array => self::numbers($line));
        foreach ($numbers as $n => $one) {
            $next = $numbers[$n + 1] ?? null;
            if ($next !== null && ($fact->start === $one->start || $fact->start === $next->start) && self::isRow($line, $one, $next)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The second number is a little larger. When the first one has its own unit ("1,000 riyals, 1,500 riyals on delivery") the
     * second may be another sum, so nothing may stand behind it that says what it is for.
     */
    private static function isRow(Line $line, Fact $one, Fact $next): bool
    {
        $between = mb_substr($line->text, $one->end, $next->start - $one->end, 'UTF-8');
        if (preg_match('/^\s*[,،]?\s*$/u', $between) !== 1 || ! self::isNear($one, $next)) {
            return false;
        }

        return $one->unit === null || (in_array($next->unit, [null, $one->unit], true) && self::isLast($line, $next));
    }

    private static function isNear(Fact $one, Fact $next): bool
    {
        $isYear = $one->value >= 1990 && $one->value <= 2099 && $one->value != 2000;

        return ! $isYear && array_any($one->unit === null ? self::SIZES : [1],
            static fn (int $size): bool => $next->value > $one->value * $size && $next->value <= self::NEAR * $one->value * $size);
    }

    /** Behind the number its part of the sentence ends: "three people work on it" is about people. */
    private static function isLast(Line $line, Fact $next): bool
    {
        $clause = (new Span($line, $next->start, $next->end))->clause();

        return Nearby::isOnly(self::NO_THING, mb_substr($line->text, $next->end, $clause->to - $next->end, 'UTF-8'), $line->lang());
    }

    /**
     * Every number of the line in order, the small ones too that the reader leaves out.
     *
     * @return list<Fact>
     */
    private static function numbers(Line $line): array
    {
        $lang = $line->lang();
        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::NUMBERS, true) && is_numeric($fact->value) && $fact->value > 0));
        $each = Words::spans('each_one', $line->text, $lang);
        $reader = new Reader($line->text, $lang);
        $tokens = $reader->toks;
        $found = [];
        for ($n = 0, $count = count($tokens); $n < $count; $n++) {
            $token = $tokens[$n];
            $number = $reader->isWeak($n) ? $reader->number($n) : null;
            if ($number === null || $number['value'] <= 0 || $number['next'] > $n + self::WORDS || Nearby::isInside($token->start, $token->end, $each) || MoreNumbers::isBehind($line, 'no_count_before', $token->start)) {
                continue;
            }
            $found[] = MoreNumbers::fact($line, 'number', $number['value'], $token->start, $tokens[$number['next'] - 1]->end);
            $n = $number['next'] - 1;
        }

        return MoreNumbers::add($facts, $found);
    }
}
