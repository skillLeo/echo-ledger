<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;
use Illuminate\Support\Carbon;

/**
 * Days the shared reader leaves out or gives only half: "the first of August" (it finds the month), "the twelfth", "بیس
 * کو", "عشرة الشهر", and "it takes a month" where no number is said. A day without its month gets one only when the talk leaves no
 * other choice.
 */
final class MoreDays
{
    private const LAST = 31;

    /** "The second", "the third" say which one far more often than which day: up to here a word like "on" must stand before. */
    private const RANKS = 3;

    /** Up to here a number behind a weekday can be the hour: "الخميس عشرة". */
    private const HOURS = 12;

    /** So many lines back a month can have been named for a day without one. */
    private const NAMED = 15;

    /** So many words may stand between a weekday and its day of the month: "Wednesday, that is the sixteenth". */
    private const BESIDE = 4;

    private const YEARS = [1990, 2100];

    /**
     * "The first of August", "September the third", "یکم جون", "أول يونيو": the month alone would be another value than was
     * said. For every kind of fact. It works before the line knows its facts.
     *
     * @param  list<Fact>  $facts
     * @return list<Fact>
     */
    public static function ofMonths(Line $line, array $facts): array
    {
        $lang = $line->lang();
        $tokens = Text::tokens($line->text, $lang);
        $months = [];
        foreach ($tokens as $n => $token) {
            $hit = Book::for($lang)->at('month', $tokens, $n);
            if ($hit !== null) {
                $months[] = [$n, $token->start, $tokens[$n + $hit[1] - 1]->end, (string) $hit[0]];
            }
        }
        $days = $months === [] ? [] : self::ranks($line);
        $found = [];
        foreach ($months as [$n, $from, $to, $month]) {
            foreach ($days as [$start, $end, $day, $isRank]) {
                $isBefore = $end <= $from && self::isOnly($line, $end, $from, $isRank ? 'of_month_name' : 'month_word', mayBeEmpty: ! $isRank);
                // "September third" but not "may first ask": such a month needs its day in front.
                $isBehind = $start >= $to && ! in_array($tokens[$n]->word, Book::data()['when']['month_needs_day'], true) && self::isOnly($line, $to, $start, 'before_rank', mayBeEmpty: $isRank)
                    && self::isDayEnd($line, $end);
                if ($isBefore || $isBehind) {
                    $year = array_values(array_filter($facts, static fn (Fact $fact): bool => $fact->kind === 'number' && $fact->start >= max($to, $end) && $fact->value >= self::YEARS[0] && $fact->value <= self::YEARS[1]
                        && trim(mb_substr($line->text, max($to, $end), $fact->start - max($to, $end), 'UTF-8'), ' ,،') === ''))[0] ?? null;
                    $found[] = MoreNumbers::fact($line, 'date', "{$day}-{$month}", min($start, $from), $year->end ?? max($to, $end), $year === null ? null : (string) $year->value);
                }
            }
        }
        // "The first or second of August": both must be there to see that neither is it.
        foreach ($found as $date) {
            foreach ($days as [$start, $end, $day]) {
                $between = $end <= $date->start ? Text::tokens(mb_substr($line->text, $end, $date->start - $end, 'UTF-8'), $lang) : [];
                if (count(array_filter($between, static fn ($token): bool => $token->word !== 'the')) === 1 && isset(Reader::rangeWords()[$between[0]->word])) {
                    $found[] = MoreNumbers::fact($line, 'date', $day.'-'.explode('-', (string) $date->value)[1], $start, $end);
                }
            }
        }

        return $found === [] ? $facts : MoreNumbers::add($found, $facts);
    }

    /**
     * The days of a fact of the kind date or payment.
     *
     * @param  list<Line>  $before
     * @param  list<Fact>  $facts
     * @return list<Fact>
     */
    public static function of(Line $line, array $before, ?Carbon $on, array $facts): array
    {
        $facts = self::put($facts, [...self::theDay($line), ...self::numbered($line), ...self::besideWeekday($line, $before, $on)]);

        return array_map(static fn (Fact $fact): Fact => self::withMonth($line, $fact, $facts, $before, $on), $facts);
    }

    /**
     * "ياخذ شهر", "خلال أسبوع", "ہفتہ لگے گا": one month, one week. Behind it stands no other time ("يوم الخميس").
     *
     * @return list<Fact>
     */
    public static function lengths(Line $line): array
    {
        $lang = $line->lang();
        $tokens = Text::tokens($line->text, $lang);
        $units = Words::spans('one_unit', $line->text, $lang);
        $found = [];
        foreach ($tokens as $n => $token) {
            $unit = Nearby::isInside($token->start, $token->end, $units) ? Book::for($lang)->at('duration', $tokens, $n) : null;
            if ($unit === null || ! (MoreNumbers::isBehind($line, 'takes', $token->start) || MoreNumbers::startsWith($line, 'takes_behind', $token->end))) {
                continue;
            }
            $next = MoreNumbers::next($line, $token->end);
            if ($next === null || array_filter($line->facts(), static fn (Fact $fact): bool => $fact->start === $next[0] && $fact->kind !== 'duration' && $fact->kind !== 'not') === []) {
                $found[] = MoreNumbers::fact($line, 'duration', 1, $token->start, $token->end, (string) $unit[0], soft: true);
            }
        }

        return $found;
    }

    // ---- Which day of the month ------------------------------------------------------------------------------------

    /**
     * "First" to "thirty first" and the words the other languages have for the first day.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: bool}> from, to, the day, and whether it is one of the English words
     */
    private static function ranks(Line $line): array
    {
        $lang = $line->lang();
        $first = array_map(static fn (array $span): array => [$span[0], $span[1], 1, false], Words::spans('first_day', $line->text, $lang));

        return [...array_map(static fn (array $one): array => [...$one, true], Words::inOrder('day_numbers', $line->text, $lang)), ...$first];
    }

    /**
     * "The ninth, around noon", "on the second", "Tuesday the ninth", "یکم کو": no thing stands behind it.
     *
     * @return list<Fact>
     */
    private static function theDay(Line $line): array
    {
        $found = [];
        foreach (self::ranks($line) as [$from, $to, $day, $isRank]) {
            if (! $isRank) {
                if (MoreNumbers::startsWith($line, 'on_day', $to)) {
                    $found[] = MoreNumbers::fact($line, 'date', (string) $day, $from, $to);
                }

                continue;
            }
            $the = Nearby::wordBefore((new Span($line, $from, $to))->clause(), $from);
            if ($the === null || ! Nearby::isInside($the[0], $the[1], Words::spans('before_rank', $line->text, $line->lang()))) {
                continue;
            }
            $isOfMonth = MoreNumbers::startsWith($line, 'of_the_month', $to);
            $isDay = $day > self::RANKS || $isOfMonth || MoreNumbers::isBehind($line, 'before_day', $the[0]) || self::weekdayAt($line, $the[0]) !== null;
            if ($isDay && ($isOfMonth || self::isDayEnd($line, $to))) {
                $found[] = MoreNumbers::fact($line, 'date', (string) $day, $the[0], $to);
            }
        }

        return $found;
    }

    /**
     * "بیس کو", "عشرة الشهر", "مہینے کی پانچ": a number that is a day by the word beside it. "ان بارہ کو" are twelve people, and
     * "يوم واحد" is one day.
     *
     * @return list<Fact>
     */
    private static function numbered(Line $line): array
    {
        $found = [];
        foreach (self::numbers($line) as [$from, $to, $day]) {
            $isDay = (MoreNumbers::startsWith($line, 'on_day', $to) && ! MoreNumbers::isBehind($line, 'no_day_before', $from))
                || MoreNumbers::startsWith($line, 'of_the_month', $to) || ($day > 1 && MoreNumbers::isBehind($line, 'month_of', $from));
            if ($isDay) {
                $found[] = MoreNumbers::fact($line, 'date', (string) $day, $from, $to);
            }
        }

        return $found;
    }

    /**
     * "الأربعاء اللي هو ستطعش", "بدھ سولہ": the number behind a weekday. A small one can be the hour, so it counts only when that
     * day is this weekday.
     *
     * @param  list<Line>  $before
     * @return list<Fact>
     */
    private static function besideWeekday(Line $line, array $before, ?Carbon $on): array
    {
        $found = [];
        foreach (self::numbers($line) as [$from, $to, $day]) {
            $weekday = self::weekdayAt($line, $from, 'that_is');
            if ($weekday === null || ! self::isDayEnd($line, $to)) {
                continue;
            }
            $date = MoreNumbers::fact($line, 'date', (string) $day, $from, $to);
            if ($day > self::HOURS || self::monthOf($line, $date, $weekday, $line->facts(), $before, $on) !== null) {
                $found[] = $date;
            }
        }

        return $found;
    }

    /** @return list<array{0: int, 1: int, 2: int}> every number that can be a day of a month, and nothing else yet */
    private static function numbers(Line $line): array
    {
        $lang = $line->lang();
        $reader = new Reader($line->text, $lang);
        $numbers = array_map(static fn (Fact $fact): array => [$fact->start, $fact->end, $fact->value], array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'number'));
        foreach (Text::tokens($line->text, $lang) as $n => $token) {
            $number = $reader->isWeak($n) ? $reader->number($n) : null;
            if ($number !== null && $number[1] === $n + 1) {
                $numbers[] = [$token->start, $token->end, $number[0]];
            }
        }

        return array_values(array_filter($numbers, static fn (array $number): bool => is_int($number[2]) && $number[2] >= 1 && $number[2] <= self::LAST));
    }

    /** The weekday right before [$at], with nothing between them but words of [$list] ("that is", "اللي هو"). */
    private static function weekdayAt(Line $line, int $at, ?string $list = null): ?Fact
    {
        foreach ($line->facts() as $fact) {
            if ($fact->kind === 'weekday' && $fact->end <= $at) {
                $between = mb_substr($line->text, $fact->end, $at - $fact->end, 'UTF-8');
                if (trim($between) === '' || ($list !== null && Nearby::isOnly([$list], $between, $line->lang()) && preg_match('/[.?!؟۔]/u', $between) !== 1)) {
                    return $fact;
                }
            }
        }

        return null;
    }

    /** Behind the day the part of the sentence ends, or goes on with words people say around a day: no thing that is counted. */
    private static function isDayEnd(Line $line, int $at): bool
    {
        return MoreNumbers::next($line, $at) === null || MoreNumbers::startsWith($line, 'around_day', $at) || MoreNumbers::startsWith($line, 'on_day', $at) || Words::startsWithAnd(mb_substr($line->text, $at, null, 'UTF-8'), $line->lang());
    }

    private static function isOnly(Line $line, int $from, int $to, string $list, bool $mayBeEmpty): bool
    {
        $between = mb_substr($line->text, $from, max(0, $to - $from), 'UTF-8');

        return preg_match('/[.,،;؛:?!؟۔]/u', $between) !== 1 && (trim($between) === '' ? $mayBeEmpty : Nearby::isOnly([$list], $between, $line->lang()));
    }

    // ---- Which month -----------------------------------------------------------------------------------------------

    /**
     * @param  list<Fact>  $facts
     * @param  list<Line>  $before
     */
    private static function withMonth(Line $line, Fact $fact, array $facts, array $before, ?Carbon $on): Fact
    {
        // "The 100th" is read as a day too, and no month has one.
        $isDay = $fact->kind === 'date' && ctype_digit((string) $fact->value) && (int) $fact->value >= 1 && (int) $fact->value <= self::LAST;
        if (! $isDay || Nearby::stands('every_month', new Span($line, $fact->start, $fact->end), 'clause')) {
            return $fact;
        }
        $weekday = null;
        $sentence = (new Span($line, $fact->start, $fact->end))->sentence(PHP_INT_MAX);
        foreach ($facts as $other) {
            $isBefore = $other->end <= $fact->start;
            // "Tuesday the ninth and Friday": the one in front is meant.
            if ($other->kind === 'weekday' && ($isBefore || $weekday === null) && $sentence->holds($other->start, $other->end)
                && Nearby::words($line, min($other->end, $fact->end), max($other->start, $fact->start)) <= self::BESIDE) {
                $weekday = $other;
            }
        }
        $month = self::monthOf($line, $fact, $weekday, $facts, $before, $on);

        return $month === null ? $fact : MoreNumbers::fact($line, 'date', $fact->value.'-'.$month, $fact->start, $fact->end);
    }

    /**
     * With its weekday a day fits one month only of those that were named, or the next one. Without it the month named in the same
     * line counts, and one named before only when it is also the next such day.
     *
     * @param  list<Fact>  $facts
     * @param  list<Line>  $before
     */
    private static function monthOf(Line $line, Fact $date, ?Fact $weekday, array $facts, array $before, ?Carbon $on): ?int
    {
        $day = (int) $date->value;
        $here = self::named(array_filter($facts, static fn (Fact $fact): bool => $fact->end <= $date->start));
        $earlier = array_merge([], ...array_map(static fn (Line $other): array => self::named($other->facts()), $before));
        $next = $on === null ? null : self::nextMonth($day, $on);
        if ($weekday !== null && $on !== null) {
            $fits = [];
            foreach ([...$here, ...$earlier, ...($next === null ? [] : [[0, $next]])] as [, $month]) {
                foreach ([$month, $month % 12 + 1] as $one) {
                    if (self::isOn($day, $one, (string) $weekday->value, $on)) {
                        $fits[$one] = $one;
                    }
                }
            }

            return count($fits) === 1 ? current($fits) : null;
        }
        if ($here !== []) {
            [$start, $month] = end($here);

            return $day >= $start && checkdate($month, $day, 2028) ? $month : null;
        }
        $near = self::named(array_merge([], ...array_map(static fn (Line $other): array => $other->facts(), array_slice($before, -self::NAMED))));
        if ($near === [] || $next === null) {
            return null;
        }
        [$start, $month] = end($near);

        return ($day >= $start ? $month : $month % 12 + 1) === $next ? $next : null;
    }

    /**
     * @param  array<Fact>  $facts
     * @return list<array{0: int, 1: int}> the day (0: none) and the month of each that has one
     */
    private static function named(array $facts): array
    {
        $named = [];
        foreach ($facts as $fact) {
            $parts = explode('-', (string) $fact->value);
            if ($fact->kind === 'month' || ($fact->kind === 'date' && ctype_digit($parts[1] ?? ''))) {
                $named[] = $fact->kind === 'month' ? [0, (int) $fact->value] : [(int) $parts[0], (int) $parts[1]];
            }
        }

        return $named;
    }

    /** The month of the next day with this number, today included: this month, or one of the two after it. */
    private static function nextMonth(int $day, Carbon $on): ?int
    {
        $month = $on->copy()->startOfMonth();
        foreach ([0, 1, 2] as $later) {
            if ($day <= $month->daysInMonth && ($later > 0 || $day >= $on->day)) {
                return $month->month;
            }
            $month->addMonth();
        }

        return null;
    }

    /** The next such day of the year is this weekday. */
    private static function isOn(int $day, int $month, string $weekday, Carbon $on): bool
    {
        foreach ([$on->year, $on->year + 1] as $year) {
            $date = checkdate($month, $day, $year) ? Carbon::create($year, $month, $day) : null;
            if ($date !== null && $date->greaterThanOrEqualTo($on->copy()->startOfDay())) {
                return strtolower($date->englishDayOfWeek) === $weekday;
            }
        }

        return false;
    }

    /**
     * The new days take the place of the numbers they are made of.
     *
     * @param  list<Fact>  $facts
     * @param  list<Fact>  $days
     * @return list<Fact>
     */
    private static function put(array $facts, array $days): array
    {
        $rest = array_filter($facts, static fn (Fact $fact): bool => $fact->kind !== 'number' || array_filter($days, static fn (Fact $day): bool => $fact->start < $day->end && $fact->end > $day->start) === []);

        return MoreNumbers::add(array_values($rest), $days);
    }
}
