<?php

namespace App\Services\Madad;

use App\Services\Madad\KeyFacts\KeyFacts;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use RuntimeException;

/**
 * Which calendar day "Friday", "the 15th", "next week" or "after Eid" means (Madad MM-09c). From the day of the call where
 * the speaker is, and the speaker's country; the caller brings both, there is no clock here. The rules are the same as in
 * services/madad-days/src/said.rs, from one table (said_days.json) and one list of cases. Never a guess: when two readings
 * are possible it gives both, and what is not clear stays unclear.
 */
final class SaidDay
{
    public const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const SHORT = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** Farther away than this, the feast or the date in between is one that the table does not know. */
    private const TOO_FAR = 300;

    /** @var array<string, mixed>|null */
    private static ?array $table = null;

    /** It follows the moon, or the state has not said the day yet. */
    private bool $expected = false;

    private int $year;

    private int $month;

    private int $dayOfMonth;

    private function __construct(private readonly int $on, private readonly string $country)
    {
        [$this->year, $this->month, $this->dayOfMonth] = self::ymd($on);
    }

    /** What a line says about days. `$on` is the day where the speaker is: a date, or a time in the speaker's zone. */
    public static function when(string $text, string $lang, string|DateTimeInterface $on, ?string $country): SaidWhen
    {
        $answers = [];
        foreach (SaidWords::read($text, $lang, KeyFacts::read($text, $lang), KeyFacts::whichDay($text, $lang)) as $meaning) {
            $answer = $meaning === null ? new SaidWhen : self::at($on, $country)->answer($meaning);
            $answers[serialize($answer)] = $answer;
        }

        // Two places in one line that do not say the same: nobody knows here which one is asked for.
        return count($answers) === 1 ? reset($answers) : new SaidWhen;
    }

    /**
     * What one kept fact says (contract 4.3: kind `date`, `weekday`, `day`, `month` or `event`), without the words beside it.
     *
     * @param  array{kind: string, value: mixed, unit?: ?string}  $fact
     */
    public static function fact(array $fact, string|DateTimeInterface $saidAt, ?string $country): SaidWhen
    {
        $meaning = SaidWords::fact($fact['kind'], $fact['value'], $fact['unit'] ?? null);

        return $meaning === null ? new SaidWhen : self::at($saidAt, $country)->answer($meaning);
    }

    /**
     * The last day that fits a kept fact: the `due` of a promise. Null: see SaidWhen::lastMoment.
     *
     * @param  array{kind: string, value: mixed, unit?: ?string}  $fact
     */
    public static function lastDay(array $fact, string|DateTimeInterface $saidAt, ?string $country): ?CarbonImmutable
    {
        return self::fact($fact, $saidAt, $country)->lastMoment();
    }

    /** @return array<string, mixed> the shared table (a byte-identical copy of services/madad-days/data/said_days.json) */
    public static function table(): array
    {
        if (self::$table === null) {
            $json = @file_get_contents(dirname(__DIR__, 3).'/resources/madad/days/said_days.json');
            $table = $json === false ? null : json_decode($json, true);
            self::$table = is_array($table) ? $table : throw new RuntimeException('The shared table said_days.json is missing or broken.');
        }

        return self::$table;
    }

    private static function at(string|DateTimeInterface $on, ?string $country): self
    {
        $date = is_string($on) ? substr($on, 0, 10) : $on->format('Y-m-d');
        $day = preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $date, $m) === 1 ? self::day((int) $m[1], (int) $m[2], (int) $m[3]) : null;

        return new self($day ?? throw new RuntimeException('The day of the call must be a date.'), strtoupper((string) $country));
    }

    /** @param  array<string, mixed>  $m  the shape of SaidWords::NOTHING */
    private function answer(array $m): SaidWhen
    {
        $spans = $this->spans($m);
        $rel = $m['rel'];
        if ($m['n'] !== null) {
            $spans = $spans !== null && $m['anchored'] ? $this->shifted($spans, $m['n'], $rel === 'before' ? -1 : 1) : $spans;
            $rel = null;
        }
        $out = [];
        foreach ($spans ?? [] as [$from, $to, $begin]) {
            // "Before the end of January" lasts to its last day; before anything else ends on the day before it.
            $span = match ($rel) {
                'before' => [$this->on, $m['part'] === 'end' || $m['last_day'] ? $to : $begin - 1],
                'after', 'day_after' => [$to + 1, $to + 1],
                'day_before' => [min($from, $begin) - 1, $begin - 1],
                'from' => [$from, $from],
                default => [$from, $to],
            };
            if ($span[0] <= $span[1]) {
                $out[] = $span;
            }
        }
        $out = self::merged($out);

        $open = in_array($rel, ['after', 'from'], true);
        $past = ! $open && $out !== [] && max(array_column($out, 1)) < $this->on;

        return count($out) > 2 || $out === [] ? new SaidWhen : new SaidWhen($out, $this->expected, $open, $past);
    }

    /**
     * The readings of what was named, as [first, last, the latest day it may begin]. Null: unclear.
     *
     * @param  array<string, mixed>  $m
     * @return list<array{0: int, 1: int, 2: int}>|null
     */
    private function spans(array $m): ?array
    {
        if (! $m['anchored']) {
            return $this->counted($m['n'], $m['rel']);
        }
        $readings = null;
        $keep = static function (?array $spans) use (&$readings): void {
            // Two names of one day must agree ("Friday the fifteenth").
            $readings = $spans === null ? [] : ($readings === null ? $spans : array_values(array_filter($readings, static fn (array $r): bool => in_array($r, $spans, false))));
        };
        if ($m['day'] !== null) {
            $keep(array_map(fn (int $d): array => self::one($this->on + $d), ['today' => [0], 'tomorrow' => [1], 'yesterday' => [-1], 'day after tomorrow' => [2], 'kal' => [-1, 1]][$m['day']] ?? []));
        }
        if ($m['date'] !== null) {
            $keep($this->dates($m));
        }
        if ($m['weekday'] !== null) {
            if ($readings !== null) {
                $readings = array_values(array_filter($readings, fn (array $r): bool => self::weekday($r[0]) === $m['weekday']));
            } else {
                $keep($this->weekdays($m['weekday'], $m['mod'], $m['unit'] === 'week'));
            }
        }

        return $readings ?? match (true) {
            $m['month'] !== null => $this->months($m),
            $m['event'] !== null => $this->events($m['event']),
            $m['unit'] === 'weekend' => $this->weekend($m['mod']),
            $m['unit'] !== null => $this->period($m['unit'], $m['mod'], $m['part'], $m['last_day']),
            default => null,
        };
    }

    /**
     * "In two weeks", "within ten days", "two days ago".
     *
     * @param  array{0: int, 1: string}  $n
     * @return list<array{0: int, 1: int, 2: int}>|null
     */
    private function counted(array $n, ?string $rel): ?array
    {
        [$count, $unit] = $n;
        if ($rel === 'before') {
            return $unit === 'day' ? [self::one($this->on - $count)] : null;
        }
        $day = $this->plus($this->on, $count, $unit);
        // Nobody means the 14th day to the day: "in two weeks" lasts to the end of that week, "in a year" of that month.
        $end = match ($unit) {
            'day' => $day,
            'year' => $this->lastOfMonth($day),
            default => max(array_column($this->week($unit === 'month' ? max($day, $this->on + 30 * $count) : $day, 0), 1)),
        };

        return match ($rel) {
            'after' => [[$day, $end, $day]],
            'mein' => [[$this->on, $end, $this->on]],
            'within' => [[$this->on, $unit === 'month' ? max($day, $this->on + 30 * $count) : $day, $this->on]],
            default => null,
        };
    }

    /**
     * @param  list<array{0: int, 1: int, 2: int}>  $spans
     * @param  array{0: int, 1: string}  $n
     * @return list<array{0: int, 1: int, 2: int}> "two days after Eid", counted from its first or its last day
     */
    private function shifted(array $spans, array $n, int $sign): array
    {
        return array_map(function (array $s) use ($n, $sign): array {
            [$from, $to] = $sign < 0 ? [$s[0], $s[2]] : [$s[2], $s[1]];

            return [$this->plus($from, $sign * $n[0], $n[1]), $to = $this->plus($to, $sign * $n[0], $n[1]), $to];
        }, $spans);
    }

    /**
     * @param  array<string, mixed>  $m
     * @return list<array{0: int, 1: int, 2: int}>|null
     */
    private function dates(array $m): ?array
    {
        [$day, $month, $year] = $m['date'];
        if ($month === 'ramadan') {
            $this->expected = true;
            $days = [];
            foreach (self::table()['events']['ramadan'] as $r) {
                $first = self::parse($r['from']);
                if ($first + $day - 1 <= self::parse($r['to']) && ($year === null || self::ymd($first)[0] === $year)) {
                    $days[] = self::one($first + $day - 1);
                }
            }

            return $this->nearest($days, self::TOO_FAR, true);
        }
        if ($month === null) {
            // A month without that day ("the 31st" in June) leaves it unclear.
            $of = fn (int $k): ?int => self::day($this->year, $this->month + $k, $day);
            $k = $m['unit'] === 'month' && $m['mod'] !== null ? $this->away($m['mod']) : null;
            $days = $k !== null ? [$of($k)] : match (true) {
                $day < $this->dayOfMonth => [$of(1)],
                $day === $this->dayOfMonth => [$of(0), $of(1)],
                default => [$of(0)],
            };

            return $of(0) === null && $k === null || in_array(null, $days, true) ? null : array_map(self::one(...), $days);
        }
        $year ??= $m['unit'] === 'year' && $m['mod'] !== null ? $this->year + $this->away($m['mod']) : null;
        $days = array_map(fn (int $y): ?int => self::day($y, $month, $day), $year !== null ? [$year] : range($this->year - 1, $this->year + 1));
        $days = array_map(self::one(...), array_values(array_filter($days, static fn (?int $d): bool => $d !== null)));

        return $year !== null ? ($days ?: null) : $this->nearest($days, 366, true);
    }

    /** @return list<array{0: int, 1: int, 2: int}>|null */
    private function weekdays(int $weekday, ?string $mod, bool $ofWeek): ?array
    {
        $inWeek = fn (int $k): array => array_map(static fn (array $w): int => $w[0] + ($weekday - self::weekday($w[0]) + 7) % 7, $this->week($this->on, $k, false));
        $ahead = ($weekday - self::weekday($this->on) + 7) % 7;
        $strict = $this->on + ($ahead ?: 7);
        $days = match (true) {
            $ofWeek => $mod === null ? [] : $inWeek($this->away($mod)),
            $mod === 'past' => [$strict - 7 === $this->on ? $this->on - 7 : $strict - 7],
            $mod === 'coming' => [$strict],
            // "Next Friday" on a Monday: this week's or the one of next week.
            $mod === 'next' => [$strict, ...$inWeek(1)],
            $mod === 'next2' => [],
            default => $ahead === 0 ? [$this->on, $strict] : [$strict],
        };

        return $days === [] ? null : array_map(self::one(...), array_values(array_unique($days)));
    }

    /**
     * @param  array<string, mixed>  $m
     * @return list<array{0: int, 1: int, 2: int}>|null
     */
    private function months(array $m): ?array
    {
        [$month, $year] = $m['month'];
        $of = fn (int $y): array => $this->part('month', $m['part'], $m['last_day'], $y, $month);
        $year ??= $m['unit'] === 'year' && $m['mod'] !== null ? $this->year + $this->away($m['mod']) : null;
        if ($year !== null) {
            return [$of($year)];
        }
        $next = $month > $this->month ? $this->year : $this->year + 1;

        return match ($m['unit'] === 'month' ? null : $m['mod']) {
            'past' => [$of($month < $this->month ? $this->year : $this->year - 1)],
            'coming' => [$of($next)],
            'next' => $next === $this->year + 1 ? [$of($next)] : [$of($next), $of($this->year + 1)],
            'next2' => null,
            default => $this->nearest(array_map($of, [$this->year - 1, $this->year, $this->year + 1]), 366),
        };
    }

    /** @return list<array{0: int, 1: int, 2: int}>|null */
    private function events(string $event): ?array
    {
        $all = self::table()['events'];
        if ($this->on < self::parse(self::table()['events_from'])) {
            return null;
        }
        $rows = $event === 'ramadan' ? $all['ramadan'] : ($all[$this->country] ?? ($event === 'national_day' ? [] : $all['other']));
        $rows = array_filter($rows, static fn (array $r): bool => $r['event'] === $event || ($event === 'eid' && str_starts_with($r['event'], 'eid_')));
        $this->expected = in_array(true, array_column($rows, 'expected'), true);

        return $this->nearest(array_map(static fn (array $r): array => [self::parse($r['from']), self::parse($r['to']), self::parse($r['day'])], array_values($rows)), self::TOO_FAR);
    }

    /** @return list<array{0: int, 1: int, 2: int}>|null */
    private function weekend(?string $mod): ?array
    {
        [$name, $length, $later] = self::table()['weekends'][$this->country] ?? self::table()['weekends']['other'];
        $first = array_search($name, self::SHORT, true);
        $start = $this->on - (self::weekday($this->on) - $first + 7) % 7;
        $inside = $this->on < $start + $length;
        $starts = match ($mod) {
            null, 'this' => $inside ? [$start, $start + 7] : [$start + 7],
            'coming' => [$start + 7],
            'next' => [$start + 7, ...array_map(static fn (array $w): int => $w[0] + ($first - self::weekday($w[0]) + 7) % 7, $this->week($this->on, 1, false))],
            'past' => [$inside ? $start - 7 : $start],
            default => [],
        };

        return $starts === [] ? null : array_map(static fn (int $s): array => [$s, $s + $length - 1, $s + $later], array_values(array_unique($starts)));
    }

    /**
     * A week, a month or a year, or its start, middle or end.
     *
     * @return list<array{0: int, 1: int, 2: int}>|null
     */
    private function period(string $unit, ?string $mod, ?string $part, bool $lastDay): ?array
    {
        if ($unit === 'week' && $lastDay) {
            return null;
        }
        $of = fn (int $k): array => match ($unit) {
            'week' => $this->week($this->on, $k, true, $part),
            'month' => [$this->part('month', $part, $lastDay, $this->year, $this->month + $k)],
            default => [$this->part('year', $part, $lastDay, $this->year + $k)],
        };
        if ($mod !== null && ! ($mod === 'this' && $part === null && ! $lastDay)) {
            return $of($this->away($mod));
        }
        // On its last day "this week" and "the end of the month" can already mean the next one.
        $out = [];
        foreach ($of(0) as $i => [$from, $to, $begin]) {
            $late = $unit === 'week' ? $to - ($this->weeks()[$i][1] ?? 0) : $to;
            $early = $part === 'start' || $part === 'middle';
            if ($this->on <= $to) {
                $out[] = [$from, $to, $begin];
            }
            if ($this->on > $to || $this->on >= $late || ($early && $this->on >= $from)) {
                $out[] = $of(1)[$i];
            }
        }

        return self::merged($out);
    }

    /**
     * The week `$k` weeks after the one of `$day`, once for each week the country may count in. With `$grace` it may end a
     * day later: see `weeks` in the table.
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private function week(int $day, int $k, bool $grace = true, ?string $part = null): array
    {
        return array_map(function (array $w) use ($day, $k, $grace, $part): array {
            $first = $day - (self::weekday($day) - array_search($w[0], self::SHORT, true) + 7) % 7 + 7 * $k;
            [$from, $to] = $part === null ? [0, 6] : self::table()['parts']['week'][$part];
            $later = $grace ? $w[1] : 0;

            return [$first + $from, $first + $to + $later, $first + $from + $later];
        }, $this->weeks());
    }

    /** @return list<array{0: string, 1: int}> */
    private function weeks(): array
    {
        return self::table()['weeks'][$this->country] ?? self::table()['weeks']['other'];
    }

    /**
     * A month or a year, or a part of it.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function part(string $unit, ?string $part, bool $lastDay, int $year, int $month = 1): array
    {
        $lines = $part === null ? null : self::table()['parts'][$unit][$part];
        if ($unit === 'year') {
            [$a, $b] = $lines ?? [1, 12];
            [$from, $to] = [self::day($year, $a, 1), $this->lastOfMonth(self::day($year, $b, 1))];
        } else {
            $first = self::day($year, $month, 1);
            $last = $this->lastOfMonth($first);
            [$from, $to] = [$first + ($lines[0] ?? 1) - 1, min($last, $first + ($lines[1] ?? 31) - 1)];
        }

        return $lastDay ? self::one($to) : [$from, $to, $from];
    }

    /**
     * The one that runs now, else the next one. One that ended nearer than the next one begins can be meant as well.
     *
     * @param  list<array{0: int, 1: int, 2: int}>  $spans  in order
     * @return list<array{0: int, 1: int, 2: int}>|null
     */
    private function nearest(array $spans, int $tooFar, bool $oneDay = false): ?array
    {
        $past = $next = null;
        $now = [];
        foreach ($spans as $s) {
            match (true) {
                $s[1] < $this->on => $past = $s,
                $s[0] > $this->on => $next ??= $s,
                default => $now[] = $s,
            };
        }
        if ($now !== []) {
            // A date said on the day itself: today, or the next one.
            return $oneDay && $next !== null ? [...$now, $next] : $now;
        }
        if ($next === null || $tooFar < $next[0] - $this->on) {
            return null;
        }

        return $past !== null && $this->on - $past[1] < $next[0] - $this->on ? [$past, $next] : [$next];
    }

    /**
     * Readings with the same last day are one.
     *
     * @param  list<array<int, int>>  $spans
     * @return list<array<int, int>>
     */
    private static function merged(array $spans): array
    {
        $out = [];
        foreach ($spans as $s) {
            $old = $out[$s[1]] ?? $s;
            $out[$s[1]] = isset($s[2]) ? [min($s[0], $old[0]), $s[1], max($s[2], $old[2])] : [min($s[0], $old[0]), $s[1]];
        }
        ksort($out);

        return array_values($out);
    }

    private function away(string $mod): int
    {
        return ['past' => -1, 'this' => 0, 'coming' => 1, 'next' => 1, 'next2' => 2][$mod];
    }

    private function plus(int $day, int $count, string $unit): int
    {
        if ($unit === 'day' || $unit === 'week') {
            return $day + $count * ($unit === 'week' ? 7 : 1);
        }
        [$y, $m, $d] = self::ymd($day);
        $m += $unit === 'month' ? $count : 12 * $count;
        $last = $this->lastOfMonth(self::day($y, $m, 1));

        return min($last, self::day($y, $m, 1) + $d - 1);
    }

    private function lastOfMonth(int $day): int
    {
        [$y, $m] = self::ymd($day);

        return self::day($y, $m + 1, 1) - 1;
    }

    /** The day's number; a month above 12 or below 1 runs into the next or the last year. Null: no such day. */
    public static function day(int $year, int $month, int $day): ?int
    {
        $year += intdiv($month - 1, 12) - (($month - 1) % 12 < 0 ? 1 : 0);
        $month = (($month - 1) % 12 + 12) % 12 + 1;

        return checkdate($month, $day, $year) ? intdiv((int) gmmktime(0, 0, 0, $month, $day, $year), 86400) : null;
    }

    private static function parse(string $date): int
    {
        return self::day((int) substr($date, 0, 4), (int) substr($date, 5, 2), (int) substr($date, 8, 2)) ?? throw new RuntimeException('A day in said_days.json does not exist.');
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function ymd(int $day): array
    {
        return array_map(intval(...), explode('-', gmdate('Y-n-j', $day * 86400)));
    }

    /** 0 is Monday; 1 January 1970 was a Thursday. */
    private static function weekday(int $day): int
    {
        return (($day + 3) % 7 + 7) % 7;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function one(int $day): array
    {
        return [$day, $day, $day];
    }
}
