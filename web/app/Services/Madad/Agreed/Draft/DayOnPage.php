<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Which days does the owner get to tap for a day of the call? None: the words stay as they were said.
 *
 * A page never prints one of these days by itself, not even when the list has only one (Points). No list of words knows every way to
 * say that a day is over or another one: "we painted it on Monday", "Thursday the 14th or the day after", "on the same day",
 * "I will send you on Thursday 21 photos". So this class only makes the list short and right, and the tap makes the day.
 * One day alone is offered for:
 *  - two parts right beside each other that say the same day: "Thursday the 14th", "Monday, 18 January"
 *  - "the 10th of next month", and a date with its year
 *  - today, tomorrow and the day after, in a sentence that says one single thing and names no other time; کل only with "I will"
 */
final class DayOnPage
{
    private const DAYS = ['weekday', 'date', 'day'];

    private const NEAR = ['today', 'tomorrow', 'day after tomorrow'];

    /** So many lines before a day and behind it are looked at for the other days that it can be. */
    public const LINES = 3;

    /** All that may stand between two parts of one day. */
    private const GLUE = '/^(?:'.Text::SPACE.'|[,،-]|the|of|يوم|من|في|الموافق|کو|کی|کے|ko|ki|ke)*$/ui';

    /**
     * @param  int  $from  the piece of the line that was copied; a weekday can be cut out of "Thursday the 14th", so what stands beside it is read with it
     * @param  string  $callDay  the day of the call where the speaker was: 2027-01-05
     * @param  list<string>  $near  the lines around it
     * @return list<string>
     */
    public static function in(string $line, int $from, int $to, string $lang, string $callDay, array $near = []): array
    {
        $lang = Said::language($line, $lang);
        [$from, $to] = PossibleDays::whole(KeyFacts::read($line, $lang), $from, $to);
        [$start, $end] = Sentences::around($line, $from, $to, clauses: true);
        $text = mb_substr($line, $start, $end - $start, 'UTF-8');
        // "Before Thursday", "Thursday in two weeks", "a Friday in March": no day of the calendar was said.
        if (PossibleDays::of($text, $lang, $callDay, [$from - $start, $to - $start]) === []) {
            return [];
        }
        $groups = self::groups($text, $lang, $from - $start, $to - $start);
        [$first, $last] = Sentences::around($line, $from, $to, clauses: false);
        $sentence = mb_substr($line, $first, $last - $first, 'UTF-8');
        $likely = count($groups) === 1 ? self::likely($groups[0], $text, $sentence, $lang, $callDay) : null;
        if ($likely !== null) {
            // "On Thursday 21 photos": the number can count something, and then the coming Thursday was meant.
            $isCount = in_array('number', array_column($groups[0], 'kind'), true);
            $days = array_values(array_unique([$likely, ...$isCount ? PossibleDays::of(self::words([$groups[0][0]], $text), $lang, $callDay) : []]));
            sort($days);

            return $days;
        }
        $coming = array_merge([], ...array_map(static fn (array $group): array => PossibleDays::of(self::words($group, $text), $lang, $callDay), $groups));
        // Two times in one sentence: the owner chooses between them. One alone: this one, the one before and the one behind it.
        $days = count($groups) > 1 && count(array_unique($coming)) > 1 ? $coming
            : [...$coming, ...array_merge([], ...array_map(static fn (array $group): array => self::others($group, $text, $lang, $callDay, [...$near, $line]), $groups))];
        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    /**
     * The days of the piece, each with the parts that stand right beside it.
     *
     * @return list<non-empty-list<Fact>>
     */
    private static function groups(string $text, string $lang, int $from, int $to): array
    {
        $groups = [];
        $before = null;
        foreach (KeyFacts::read($text, $lang) as $fact) {
            $isNumber = $fact->kind === 'number' && $before?->kind === 'weekday' && is_int($fact->value) && $fact->value >= 1 && $fact->value <= 31 && $fact->start - $before->end <= 2; // الاثنين 18
            if (! $isNumber && ! in_array($fact->kind, self::DAYS, true)) {
                continue;
            }
            $isBeside = $before !== null && preg_match(self::GLUE, mb_substr($text, $before->end, max(0, $fact->start - $before->end), 'UTF-8')) === 1
                && ! in_array($fact->kind, array_column($groups[count($groups) - 1], 'kind'), true);
            $isBeside ? $groups[count($groups) - 1][] = $fact : $groups[] = [$fact];
            $before = $fact;
        }
        // "Next month" and "next week" alone are no day, and what was not copied is not meant.
        $groups = array_filter($groups, static fn (array $group): bool => array_any($group, static fn (Fact $fact): bool => $fact->start < $to && $fact->end > $from)
            && array_any($group, static fn (Fact $fact): bool => ! in_array($fact->value, ['next week', 'next month'], true)));
        // "On Thursday, Thursday the 14th" names one day.
        $full = array_filter($groups, static fn (array $group): bool => count($group) > 1);

        return array_values(array_filter($groups, static fn (array $group): bool => count($group) > 1 || ! array_any($full, static fn (array $other): bool => in_array($group[0]->value, array_column($other, 'value'), true))));
    }

    /** @param  non-empty-list<Fact>  $group */
    private static function likely(array $group, string $text, string $sentence, string $lang, string $callDay): ?string
    {
        if (count($group) === 1 && $group[0]->kind === 'day') {
            $later = array_search($group[0]->value, self::NEAR, true);
            $later = $later === false ? ['kal' => 1, 'parson' => 2][$group[0]->value] ?? null : $later;

            return $later !== null && self::isPlain($group[0], $sentence, $lang) ? self::day($callDay)->modify("+{$later} days")->format('Y-m-d') : null;
        }
        $days = PossibleDays::of(self::words($group, $text), $lang, $callDay);
        if (count($days) !== 1) {
            return null;
        }
        $kinds = array_column($group, 'kind');
        $date = array_find($group, static fn (Fact $fact): bool => in_array($fact->kind, ['date', 'number'], true));
        if ($date === null) {
            return null; // a weekday alone
        }
        if ($date->kind === 'date' && $date->unit !== null) {
            return $days[0];
        }
        if (in_array('next month', array_column($group, 'value'), true)) {
            return count($group) === 2 ? $days[0] : null;
        }
        // In March the 11th is the same weekday as in February: "we hung it on Thursday the 11th" can be both.
        $before = self::last(self::day($callDay), $date);

        return $kinds !== ['date'] && ! in_array('day', $kinds, true) && $before?->format('N') !== self::day($days[0])->format('N') ? $days[0] : null;
    }

    /** "I will send it tomorrow": one single thing, and no other time in it. The verb of کل has to say "I will". */
    private static function isPlain(Fact $day, string $sentence, string $lang): bool
    {
        $times = array_filter(KeyFacts::read($sentence, $lang), static fn (Fact $fact): bool => in_array($fact->kind, [...self::DAYS, 'month', 'event', 'duration'], true));
        $one = OneThing::in($sentence, $lang);
        if ($one === null || count($times) !== 1) {
            return false;
        }

        return in_array($day->value, self::NEAR, true) || (WhoDoes::saysI($one) && KeyFacts::whichDay($sentence, $lang) === 'tomorrow' && ! DraftWords::has('day_over', $sentence, $lang));
    }

    /**
     * What this day can be besides the coming one.
     *
     * @param  non-empty-list<Fact>  $group
     * @param  list<string>  $near
     * @return list<string>
     */
    private static function others(array $group, string $text, string $lang, string $callDay, array $near): array
    {
        $call = self::day($callDay);
        [$months, $weeks] = self::spokenOf($near, $call);
        $out = [];
        foreach ($group as $fact) {
            if ($fact->kind === 'weekday') {
                $coming = $call->modify("{$fact->value} this week") < $call ? $call->modify("next {$fact->value}") : $call->modify("{$fact->value} this week");
                $isNext = Said::has('next_week_word', $text, $lang);
                array_push($out, ...array_map(static fn (int $week): DateTimeImmutable => $coming->modify("{$week} weeks"), [...$isNext ? [] : [-1], 0, 1, ...$weeks]));
            } elseif ($fact->kind === 'date' || $fact->kind === 'number') {
                [$day, $named] = [...array_map(intval(...), explode('-', (string) $fact->value, 2)), 0];
                array_push($out, self::last($call, $fact), self::coming($call, $day, $named));
                if ($named === 0) {
                    array_push($out, ...array_map(static fn (DateTimeImmutable $month): ?DateTimeImmutable => self::ofMonth($month, $day), [...$months, $call->modify('first day of next month')]));
                }
            } elseif (is_int($near = array_search($fact->value, self::NEAR, true))) {
                array_push($out, $call->modify("+{$near} days"), $call->modify('+'.($near + 1).' days'));
            } elseif (in_array($fact->value, ['kal', 'parson'], true)) {
                $days = $fact->value === 'kal' ? 1 : 2;
                array_push($out, $call->modify("-{$days} days"), $call->modify("+{$days} days"));
            }
        }
        // "Monday the fourteenth", said in October about a feast in December: the next two days on which both are right.
        $weekday = array_find($group, static fn (Fact $fact): bool => $fact->kind === 'weekday');
        $number = array_find($group, static fn (Fact $fact): bool => $fact->kind === 'number' || ($fact->kind === 'date' && ! str_contains((string) $fact->value, '-')));
        if ($weekday !== null && $number !== null) {
            $both = array_filter(array_map(static fn (int $n): ?DateTimeImmutable => self::ofMonth($call->modify('first day of this month')->modify("+{$n} months"), (int) $number->value), range(0, 11)),
                static fn (?DateTimeImmutable $day): bool => $day !== null && $day >= $call && strcasecmp($day->format('l'), (string) $weekday->value) === 0);
            array_push($out, ...array_slice(array_values($both), 0, 2));
        }

        return array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d'), array_values(array_filter($out)));
    }

    /**
     * Which other months and weeks were spoken of near it. They only make the choice longer.
     *
     * @param  list<string>  $near
     * @return array{0: list<DateTimeImmutable>, 1: list<int>} the first day of each month, and how many weeks later
     */
    private static function spokenOf(array $near, DateTimeImmutable $call): array
    {
        [$months, $weeks, $first] = [[], [], $call->modify('first day of this month')];
        foreach ($near as $text) {
            $lang = Said::language($text, null);
            foreach (KeyFacts::read($text, $lang) as $fact) {
                $named = match ($fact->kind) {
                    'month' => (int) $fact->value,
                    'date' => (int) (explode('-', (string) $fact->value)[1] ?? 0),
                    default => 0,
                };
                if ($named >= 1 && $named <= 12) {
                    $months[] = $first->modify('+'.(($named - (int) $first->format('n') + 12) % 12).' months');
                } elseif ($fact->kind === 'duration' && is_int($fact->value) && $fact->value > 0 && $fact->value < 27) {
                    $fact->unit === 'week' ? $weeks[] = $fact->value : null;
                    $fact->unit === 'month' ? $months[] = $first->modify("+{$fact->value} months") : null;
                }
            }
        }

        return [$months, $weeks];
    }

    /** @param  non-empty-list<Fact>  $group */
    private static function words(array $group, string $text): string
    {
        $from = $group[0]->start;

        return mb_substr($text, $from, $group[count($group) - 1]->end - $from, 'UTF-8');
    }

    /** The last such date before the call. */
    private static function last(DateTimeImmutable $call, Fact $date): ?DateTimeImmutable
    {
        [$day, $named] = [...array_map(intval(...), explode('-', (string) $date->value, 2)), 0];
        for ($n = 0; $n <= 12; $n++) {
            $is = self::ofMonth($call->modify("first day of -{$n} months"), $day);
            if ($is !== null && $is < $call && ($named === 0 || (int) $is->format('n') === $named)) {
                return $is;
            }
        }

        return null;
    }

    private static function coming(DateTimeImmutable $call, int $day, int $named): ?DateTimeImmutable
    {
        for ($n = 0; $n <= 12; $n++) {
            $is = self::ofMonth($call->modify("first day of +{$n} months"), $day);
            if ($is !== null && $is >= $call && ($named === 0 || (int) $is->format('n') === $named)) {
                return $is;
            }
        }

        return null;
    }

    /** The day [$day] of the month that begins at [$month]; null: it has none. */
    private static function ofMonth(DateTimeImmutable $month, int $day): ?DateTimeImmutable
    {
        return $day >= 1 && $day <= (int) $month->format('t') ? $month->modify('+'.($day - 1).' days') : null;
    }

    private static function day(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day, new DateTimeZone('UTC'));
    }
}
