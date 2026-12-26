<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Which day do these words mean? One day: clear. Two or more: the owner taps the right one. None: no day was said, or only
 * one that it is not ("before Thursday", "not on Thursday", "every Thursday"), and the words stay as they were said.
 *
 * For a page it must be one day of the calendar, so this is stricter than SaidDay, which finds the last day of a promise.
 */
final class PossibleDays
{
    private const WEEK = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const NEAR = ['today', 'tomorrow', 'day after tomorrow'];

    /**
     * @param  string  $callDay  the day of the call where the speaker was: 2027-01-05
     * @return list<string>
     */
    public static function of(string $text, string $lang, string $callDay): array
    {
        $lang = Said::language($text, $lang);
        $facts = KeyFacts::read($text, $lang);
        if (self::isNotIt($text, $lang, $facts)) {
            return [];
        }
        $call = self::day($callDay);
        $weekdays = array_values(array_filter(array_map(static fn (Fact $fact): int|false => $fact->kind === 'weekday' ? array_search($fact->value, self::WEEK, true) : false, $facts), is_int(...)));
        $dates = array_values(array_filter($facts, static fn (Fact $fact): bool => $fact->kind === 'date'));
        $found = [];
        foreach ($dates as $date) {
            [$day, $month] = [...explode('-', (string) $date->value, 2), ''];
            $is = self::next($call, (int) $day, $month === '' ? null : (int) $month, $date->unit === null ? null : (int) $date->unit);
            if ($is === null) {
                continue;
            }
            $found[] = $is;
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
            $saysNext = Said::has('next_week_word', $text, $lang);
            foreach ($weekdays as $weekday) {
                $ahead = self::mod($weekday - self::weekday($call), 7);
                $found[] = self::plus($call, $ahead);
                if ($ahead === 0 || $saysNext) {
                    $found[] = self::plus($call, $ahead + 7);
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
     * The words name a day that they do not mean: with "before", "last" or "every" right beside it, with a "not", or by the moon.
     *
     * @param  list<Fact>  $facts
     */
    private static function isNotIt(string $text, string $lang, array $facts): bool
    {
        $isMoon = static fn (Fact $fact): bool => $fact->kind === 'event' || ($fact->kind === 'date' && str_contains((string) $fact->value, 'ramadan'));

        return array_any($facts, static fn (Fact $fact): bool => $isMoon($fact) || Said::turns($fact, $text)
            || (in_array($fact->kind, ['weekday', 'date', 'day'], true) && (
                DraftWords::ends('day_in_front', mb_substr($text, 0, $fact->start, 'UTF-8'), $lang) || DraftWords::begins('day_behind', mb_substr($text, $fact->end, null, 'UTF-8'), $lang)
            )));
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
