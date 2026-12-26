<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Which day do these words mean? One day: clear. Two or more: the owner taps the right one. None: no day was said, or only
 * one that it is not ("before Thursday", "not on Thursday", "every Thursday"), and the words stay as they were said.
 *
 * This is the table that all apps share (agreed_page.json): it reads the words alone. What a page may print without a question is
 * stricter (DayOnPage).
 */
final class PossibleDays
{
    private const WEEK = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const NEAR = ['today', 'tomorrow', 'day after tomorrow'];

    /** "Monday, the 18th": a weekday and a date with no more than this between them are one day. */
    private const APART = 6;

    /**
     * The piece with the weekday and the date that stand right beside its own: "Thursday" of "Thursday the 14th".
     *
     * @param  list<Fact>  $facts
     * @return array{0: int, 1: int}
     */
    public static function whole(array $facts, int $from, int $to): array
    {
        $days = array_values(array_filter($facts, static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'date'], true)));
        if (array_any($days, static fn (Fact $fact): bool => $fact->start < $to && $fact->end > $from)) {
            foreach ([...$days, ...array_reverse($days)] as $fact) {
                if ($fact->start - $to <= self::APART && $from - $fact->end <= self::APART) {
                    [$from, $to] = [min($from, $fact->start), max($to, $fact->end)];
                }
            }
        }

        return [$from, $to];
    }

    /**
     * Every day that a line names, each read as the coming one: whether a yes names another day than what it says yes to.
     *
     * @return list<string>
     */
    public static function named(string $line, string $lang, string $callDay): array
    {
        return array_values(array_unique(array_merge([], ...array_map(static fn (Fact $fact): array => self::of($line, $lang, $callDay, self::whole(KeyFacts::read($line, $lang), $fact->start, $fact->end)),
            array_values(array_filter(KeyFacts::read($line, $lang), static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'date', 'day'], true)))))));
    }

    /**
     * @param  string  $callDay  the day of the call where the speaker was: 2027-01-05
     * @param  array{0: int, 1: int}|null  $piece  only a day that stands here is meant; the rest of the text says how
     * @return list<string>
     */
    public static function of(string $text, string $lang, string $callDay, ?array $piece = null): array
    {
        $lang = Said::language($text, $lang);
        $all = KeyFacts::read($text, $lang);
        $facts = $piece === null ? $all : array_values(array_filter($all, static fn (Fact $fact): bool => $fact->start < $piece[1] && $fact->end > $piece[0]));
        if (array_any($all, static fn (Fact $fact): bool => Said::turns($fact, $text)) || self::isNotIt($text, $lang, $facts)) {
            return [];
        }
        $call = self::day($callDay);
        $dayWords = array_column(array_filter($all, static fn (Fact $fact): bool => $fact->kind === 'day'), 'value');
        $months = array_map(static fn (Fact $fact): int => (int) $fact->value, array_values(array_filter($all, static fn (Fact $fact): bool => $fact->kind === 'month')));
        if (self::isMoved($text, $lang, $all) || count($months) > 1) {
            return [];
        }
        $isOver = self::isOver($text, $lang);
        $month = in_array('next month', $dayWords, true) ? self::plus($call->modify('first day of this month'), 31) : null;
        $weekdays = array_values(array_filter(array_map(static fn (Fact $fact): int|false => $fact->kind === 'weekday' ? array_search($fact->value, self::WEEK, true) : false, $facts), is_int(...)));
        $dates = array_values(array_filter($facts, static fn (Fact $fact): bool => $fact->kind === 'date'));
        if ($dates === [] && $weekdays !== [] && ($month !== null || $months !== [])) {
            return []; // "a Friday in March"
        }
        $found = [];
        foreach ($dates as $date) {
            [$day, $named] = [...explode('-', (string) $date->value, 2), ''];
            $isOpen = $named === '' && $months === [] && $month === null;
            $is = match (true) {
                $named === '' && $month !== null => self::ofMonth($month, (int) $day),
                default => self::next($call, (int) $day, $named === '' ? $months[0] ?? null : (int) $named, $date->unit === null ? null : (int) $date->unit),
            };
            if ($is === null) {
                continue;
            }
            $found[] = $is;
            if ($isOver && $isOpen && $is > $call) {
                $found[] = self::last($call, (int) $day) ?? $is;
            }
            if ($weekdays !== [] && ! in_array(self::weekday($is), $weekdays, true)) { // "Monday the seventeenth", and the 17th is a Sunday
                array_push($found, ...array_map(static fn (int $weekday): DateTimeImmutable => self::plus($is, self::mod($weekday - self::weekday($is) + 3, 7) - 3), $weekdays));
            }
        }
        $isSure = $dates !== [];
        foreach ($facts as $n => $fact) { // الاثنين 18: a weekday and a number close together
            $next = $facts[$n + 1] ?? null;
            if ($dates === [] && $next !== null && $fact->kind === 'weekday' && $next->kind === 'number' && is_int($next->value) && $next->value >= 1 && $next->value <= 31 && $next->start - $fact->end <= 2) {
                $is = self::next($call, $next->value, null, null);
                if ($is !== null) {
                    $found[] = $is;
                    $isSure = self::weekday($is) === array_search($fact->value, self::WEEK, true); // when they do not fit, both stay: ask
                }
            }
        }
        if (! $isSure) {
            $saysNext = in_array('next week', $dayWords, true) || Said::has('next_week_word', $text, $lang);
            foreach ($weekdays as $weekday) {
                $ahead = self::mod($weekday - self::weekday($call), 7);
                $found[] = self::plus($call, $ahead);
                if ($ahead === 0 || $saysNext) {
                    $found[] = self::plus($call, $ahead + 7);
                }
                if ($isOver) {
                    $found[] = self::plus($call, $ahead - 7);
                }
            }
            foreach ($facts as $fact) {
                if ($fact->kind !== 'day') {
                    continue;
                }
                $near = array_search($fact->value, self::NEAR, true);
                if (is_int($near)) {
                    $found[] = self::plus($call, $near);
                } elseif (in_array($fact->value, ['kal', 'parson'], true)) { // the verb says whether it is before or after today
                    $days = $fact->value === 'kal' ? 1 : 2;
                    array_push($found, ...array_map(static fn (int $side): DateTimeImmutable => self::plus($call, $side * $days), match (KeyFacts::whichDay($text, $lang)) {
                        'tomorrow' => [1],
                        'yesterday' => [-1],
                        default => [-1, 1],
                    }));
                }
            }
        }
        $days = array_values(array_unique(array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d'), $found)));
        sort($days);

        return $days;
    }

    /**
     * The words name a day that they do not mean: with "before", "last" or "every" right beside it, or by the moon.
     *
     * @param  list<Fact>  $facts
     */
    private static function isNotIt(string $text, string $lang, array $facts): bool
    {
        $isMoon = static fn (Fact $fact): bool => $fact->kind === 'event' || ($fact->kind === 'date' && str_contains((string) $fact->value, 'ramadan'));

        return array_any($facts, static fn (Fact $fact): bool => $isMoon($fact)
            || ($fact->kind === 'weekday' && preg_match('/days$/i', mb_substr($text, $fact->start, $fact->end - $fact->start, 'UTF-8')) === 1) // "on Thursdays"
            || (in_array($fact->kind, ['weekday', 'date', 'day'], true) && (
                DraftWords::ends('day_in_front', mb_substr($text, 0, $fact->start, 'UTF-8'), $lang) || DraftWords::begins('day_behind', mb_substr($text, $fact->end, null, 'UTF-8'), $lang)
            )));
    }

    /**
     * Beside the day stands a time that moves it: "in two weeks", "of every month", "three days after".
     *
     * @param  list<Fact>  $all
     */
    private static function isMoved(string $text, string $lang, array $all): bool
    {
        if (! array_any($all, static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'date', 'day'], true))) {
            return false;
        }
        if (array_any($all, static fn (Fact $fact): bool => $fact->kind === 'duration' && in_array($fact->unit, ['day', 'week', 'month', 'year'], true))) {
            return true;
        }
        // ہفتہ is a week and a Saturday, and "next week" and "next month" are counted: what the reader knows as a day moves none.
        foreach ($all as $fact) {
            if (in_array($fact->kind, ['weekday', 'date', 'day'], true)) {
                $text = mb_substr($text, 0, $fact->start, 'UTF-8').str_repeat(' ', $fact->end - $fact->start).mb_substr($text, $fact->end, null, 'UTF-8');
            }
        }

        return DraftWords::has('day_moves', $text, $lang);
    }

    /** The sentence tells what was, so its Monday can be the last one. */
    private static function isOver(string $text, string $lang): bool
    {
        if (str_starts_with($lang, 'ur')) {
            $which = KeyFacts::whichDay($text, $lang);

            return $which === 'yesterday' || ($which === null && (DraftWords::has('day_over', $text, $lang) || Words::has('has_done', $text, $lang)));
        }

        return DraftWords::has('day_over', $text, $lang) || Words::has('past', $text, $lang) || Words::has('has_done', $text, $lang);
    }

    /** The day [$day] of the month that begins at [$month]; null: it has none. */
    private static function ofMonth(DateTimeImmutable $month, int $day): ?DateTimeImmutable
    {
        return $day >= 1 && $day <= (int) $month->format('t') ? self::plus($month->modify('first day of this month'), $day - 1) : null;
    }

    /** The last such day before the call. */
    private static function last(DateTimeImmutable $call, int $day): ?DateTimeImmutable
    {
        for ($n = 0; $n <= 12; $n++) {
            $is = self::ofMonth($call->modify('first day of this month')->modify("-{$n} months"), $day);
            if ($is !== null && $is <= $call) {
                return $is;
            }
        }

        return null;
    }

    /** The first such day that is not before the call. */
    private static function next(DateTimeImmutable $call, int $day, ?int $month, ?int $year): ?DateTimeImmutable
    {
        [$y, $m] = [$year ?? (int) $call->format('Y'), $month ?? (int) $call->format('n')];
        for ($n = 0; $n < 14; $n++) {
            $is = $m >= 1 && $m <= 12 && checkdate($m, max(1, $day), $y) && $day >= 1 ? self::day(sprintf('%04d-%02d-%02d', $y, $m, $day)) : null; // 31 in a month with 30 days
            if ($is !== null && ($is >= $call || $year !== null)) {
                return $is;
            }
            if ($month !== null) {
                if ($year !== null || $y > (int) $call->format('Y') + 1) {
                    return null;
                }
                $y++;
            } else {
                [$y, $m] = $m < 12 ? [$y, $m + 1] : [$y + 1, 1];
            }
        }

        return null;
    }

    private static function day(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day, new DateTimeZone('UTC'));
    }

    private static function weekday(DateTimeImmutable $day): int
    {
        return (int) $day->format('N') - 1;
    }

    private static function plus(DateTimeImmutable $day, int $days): DateTimeImmutable
    {
        return $day->modify(($days < 0 ? '-' : '+').abs($days).' days');
    }

    private static function mod(int $a, int $b): int
    {
        return (($a % $b) + $b) % $b;
    }
}
