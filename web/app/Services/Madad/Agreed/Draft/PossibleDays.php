<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Sentences;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Which day do these words mean? One day: clear. Two or more: the owner taps the right one. None: no day was said, or only
 * one that it is not ("before Thursday", "not on Thursday", "every Thursday"), and the words stay as they were said.
 *
 * For a page it must be one day of the calendar, so this is stricter than SaidDay, which finds the last day of a promise. Whatever
 * can move the day counts: "in two weeks" beside it, a sentence that tells what was, "next month" in the lines before.
 */
final class PossibleDays
{
    private static ?string $near = null;

    private const WEEK = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const NEAR = ['today', 'tomorrow', 'day after tomorrow'];

    /** "Monday, the 18th": a weekday and a date with no more than this between them are one day. */
    private const APART = 6;

    /** So many lines before a day and behind it can say which week or month is meant. */
    public const LINES = 3;

    /** The 4th of January, said on the 5th: it can be the one that was. */
    private const FAR = 240;

    /**
     * The same for a piece [$from, $to) of a line of the call. "Thursday" can be cut out of "before Thursday", "next Thursday" or
     * "Thursday, 14 January", so the words around the piece are read with it.
     *
     * A weekday or "the 12th" without its month is one day only when its sentence says one single thing that is still to come, and
     * nothing near it speaks of a week, a month, before or after. Else the days that it can be: "we painted it on Monday", "Next month
     * then?" "Yes, on the 12th". No list of words knows every verb, so this does not look for what was; it looks for what will be.
     *
     * @param  list<string>  $near  the lines around it
     * @return list<string>
     */
    public static function in(string $line, int $from, int $to, string $lang, string $callDay, array $near = []): array
    {
        $lang = Said::language($line, $lang);
        $days = array_values(array_filter(KeyFacts::read($line, $lang), static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'date'], true)));
        if (array_any($days, static fn (Fact $fact): bool => $fact->start < $to && $fact->end > $from)) {
            foreach ([...$days, ...array_reverse($days)] as $fact) {
                if ($fact->start - $to <= self::APART && $from - $fact->end <= self::APART) {
                    [$from, $to] = [min($from, $fact->start), max($to, $fact->end)];
                }
            }
        }
        [$start, $end] = Sentences::around($line, $from, $to, clauses: true);

        [$first, $last] = Sentences::around($line, $from, $to, clauses: false);

        return self::of(mb_substr($line, $start, $end - $start, 'UTF-8'), $lang, $callDay, [$from - $start, $to - $start], [...$near, mb_substr($line, 0, $start, 'UTF-8'), mb_substr($line, $end, null, 'UTF-8')],
            isAhead: self::isAhead(mb_substr($line, $first, $last - $first, 'UTF-8'), $lang), isAlone: ! array_any([...$near, $line], self::speaksOfOthers(...)));
    }

    /**
     * @param  string  $callDay  the day of the call where the speaker was: 2027-01-05
     * @param  array{0: int, 1: int}|null  $piece  only a day that stands here is meant; the rest of the text says how
     * @param  list<string>  $near  what else was said around it
     * @param  bool  $isAhead  it is known to be still to come
     * @param  bool  $isAlone  no other week or month is spoken of
     * @return list<string>
     */
    public static function of(string $text, string $lang, string $callDay, ?array $piece = null, array $near = [], bool $isAhead = true, bool $isAlone = true): array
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
        $isOver = ! $isAhead || self::isOver($text, $lang);
        $month = in_array('next month', $dayWords, true) ? self::plus($call->modify('first day of this month'), 31) : null;
        $weekdays = array_values(array_filter(array_map(static fn (Fact $fact): int|false => $fact->kind === 'weekday' ? array_search($fact->value, self::WEEK, true) : false, $facts), is_int(...)));
        $dates = array_values(array_filter($facts, static fn (Fact $fact): bool => $fact->kind === 'date'));
        if ($dates === [] && $weekdays !== [] && ($month !== null || $months !== [])) {
            return []; // "a Friday in March"
        }
        [$found, $others] = [[], self::others($near, $callDay)];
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
            if ($named !== '' && $date->unit === null && $piece !== null && $is > self::plus($call, self::FAR)) {
                $found[] = self::last($call, (int) $day, (int) $named) ?? $is;
            }
            if ($isOpen && in_array(self::weekday($is), $weekdays, true)) {
                continue; // "Thursday the 14th": the two say the same day
            }
            if ($isOpen && ! $isAlone && $others['months'] === []) {
                $found[] = self::ofMonth($is->modify('first day of next month'), (int) $day) ?? $is;
            }
            if ($isOpen) {
                array_push($found, ...array_filter(array_map(static fn (DateTimeImmutable $month): ?DateTimeImmutable => self::ofMonth($month, (int) $day), $others['months'])));
            }
            if ($isOpen && $isOver && $is > $call) {
                $found[] = self::last($call, (int) $day, null) ?? $is;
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
                if ($ahead === 0 || $saysNext || (! $isAlone && $others['weeks'] === [])) {
                    $found[] = self::plus($call, $ahead + 7);
                }
                if ($isOver && ! $saysNext) {
                    $found[] = self::plus($call, $ahead - 7);
                }
                array_push($found, ...array_map(static fn (int $weeks): DateTimeImmutable => self::plus($call, $ahead + 7 * $weeks), $others['weeks']));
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

    /** The sentence says one single thing, and that it is still to come. */
    private static function isAhead(string $sentence, string $lang): bool
    {
        $one = OneThing::in($sentence, $lang);
        if ($one === null || self::isOver($sentence, $lang)) {
            return false;
        }
        $s = Text::SPACE;

        return preg_match("/(?<!\p{L})(?:will|shall|going to|\p{L}+'ll)(?!\p{L})/ui", $one) === 1 || KeyFacts::whichDay($sentence, $lang) === 'tomorrow'
            // I send, we meet: a verb that has the same form for what was ("I put it there") says nothing.
            || (preg_match("/(?<!\p{L})(?:I|we){$s}+(?!(?:put|set|cut){$s})\p{L}+/ui", $one) === 1 && $lang === 'en' && WhoDoes::saysI($one))
            // راح أرسل, سأرسل, بأرسل, بنرسل; and بنينا is "we built"
            || preg_match("/(?<!\p{L})(?:(?:راح|رح|سوف){$s}+[أاني]\p{L}{2,}|سأ\p{L}{3,}|سن\p{L}{3,}|بأ\p{L}{3,}|بن\p{L}{3,})(?<!نا|ت|ته|تها|وات|تين|وية|ية)(?!\p{L})/u", $one) === 1;
    }

    /** Whether a line speaks of another week or month, or of before and after. الخميس القادم alone is the coming one. */
    private static function speaksOfOthers(string $line): bool
    {
        $lang = Said::language($line, null);
        foreach (KeyFacts::read($line, $lang) as $fact) {
            if ($fact->kind === 'weekday') { // ہفتے is a Saturday too
                $line = mb_substr($line, 0, $fact->start, 'UTF-8').str_repeat('_', $fact->end - $fact->start).mb_substr($line, $fact->end, null, 'UTF-8');
            }
        }
        $line = preg_replace('/_'.Text::SPACE.'+(?:القادم|الجاي|الياي|المقبل)(?!\p{L})/u', '_', $line) ?? $line;
        self::$near ??= '/(?<!\p{L})(?:'.implode('|', array_map(preg_quote(...), [...DraftWords::list('day_near', 'en'), ...DraftWords::list('day_near', 'ur'), ...DraftWords::list('day_near', 'ur-Latn')])).')|'
            .implode('|', array_map(preg_quote(...), DraftWords::list('day_near', 'ar'))).'/ui';

        return preg_match(self::$near, $line) === 1;
    }

    /**
     * Which other months and weeks were spoken of around it.
     *
     * @param  list<string>  $near
     * @return array{months: list<DateTimeImmutable>, weeks: list<int>} the first day of each month, and how many weeks later
     */
    private static function others(array $near, string $callDay): array
    {
        [$months, $weeks, $first] = [[], [], self::day($callDay)->modify('first day of this month')];
        foreach ($near as $text) {
            $lang = Said::language($text, null);
            foreach (KeyFacts::read($text, $lang) as $fact) {
                $named = match ($fact->kind) {
                    'month' => (int) $fact->value,
                    'date' => (int) (explode('-', (string) $fact->value)[1] ?? 0),
                    default => 0,
                };
                if ($named >= 1 && $named <= 12) {
                    $months[] = $first->modify('+'.self::mod($named - (int) $first->format('n'), 12).' months');
                } elseif ($fact->kind === 'day' && $fact->value === 'next month') {
                    $months[] = $first->modify('+1 month');
                } elseif ($fact->kind === 'day' && $fact->value === 'next week') {
                    $weeks[] = 1;
                } elseif ($fact->kind === 'duration' && $fact->unit === 'week' && is_int($fact->value) && $fact->value > 0 && $fact->value < 27
                    && (str_starts_with($lang, 'ur') ? DraftWords::begins('from_now', mb_substr($text, $fact->end, null, 'UTF-8'), $lang) : DraftWords::ends('from_now', mb_substr($text, 0, $fact->start, 'UTF-8'), $lang))) {
                    $weeks[] = $fact->value;
                }
            }
        }

        return ['months' => $months, 'weeks' => $weeks];
    }

    /** The day [$day] of the month that begins at [$month]; null: it has none. */
    private static function ofMonth(DateTimeImmutable $month, int $day): ?DateTimeImmutable
    {
        return $day >= 1 && $day <= (int) $month->format('t') ? self::plus($month->modify('first day of this month'), $day - 1) : null;
    }

    /** The last such day before the call. */
    private static function last(DateTimeImmutable $call, int $day, ?int $month): ?DateTimeImmutable
    {
        for ($n = 0; $n < 12; $n++) {
            $is = self::ofMonth($call->modify('first day of this month')->modify("-{$n} months"), $day);
            if ($is !== null && $is <= $call && ($month === null || (int) $is->format('n') === $month)) {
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
