<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Stt\Data\Word;

/**
 * What a person should check after a call. The best transcript is laid beside the captions that stood on the screen, and
 * where a price, a percent, a date or a "not" is not the same in both, that is a point. The best transcript is only the
 * better hearing, not the truth: a point asks somebody to listen again, and nothing is changed here.
 *
 * How the two are laid beside each other. Two engines never cut a talk at the same places, so lines are not paired:
 *
 * 1. Each side of the call goes alone. A piece of talk ends where both transcripts are silent for [PAUSE_MS], so a
 *    transcript that runs late by less than that still lands in the same piece.
 * 2. Inside a piece the lines of each transcript are one text again, read sentence by sentence and without its "um". So
 *    a number that a line end cuts in two is whole, and both texts are read alike wherever their lines end.
 * 3. The facts of the two texts are paired in their order, so that together they cost the least: the same value costs
 *    nearly nothing, another value of the same kind at the same moment less than two facts that stand alone. The time
 *    decides between equals. That is how a lost "not" is found among the others.
 * 4. A fact that stands alone is a point only where the other transcript has talk near it. Captions that started late or
 *    lost their connection are no mistake.
 *
 * Arrays in, arrays out. A line is a row of a transcript (App\Stt\Data\Segment) or the record of a line
 * (docs/MADAD_CONTRACT.md, 4), which also knows what was never cleared.
 *
 * @phpstan-type Mark array{start: int, end: int, kind: string, state: string, sound: array{int, int}|null}
 * @phpstan-type Line array{side: string, from: int, to: int, until: int, text: string, lang: string|null, state: string|null, unsure: bool, words: list<array{int, int, int, int, bool}>, marks: list<Mark>}
 * @phpstan-type Heard array{facts: non-empty-list<Fact>, text: string, lang: string, from: int, to: int, at: int, play: int, unsure: bool, state: string|null}
 * @phpstan-type Pair array{side: string, screen: Heard|null, best: Heard|null, same: bool, yearInOne: bool, corrected: bool, lostIn: Line|null}
 */
final class ToConfirm
{
    public const DIFFERS = 'differs';

    public const ONLY_ON_SCREEN = 'only on the screen';

    public const ONLY_IN_TRANSCRIPT = 'only in the transcript';

    public const NEVER_CLEARED = 'was never cleared';

    /** A longer list is not read. The sixth point is dropped. */
    public const MOST = 5;

    /** What matters most comes first. "500 a month" or "500 a year" is a question about money. */
    private const ORDER = [
        'amount' => 0, 'per' => 0, 'percent' => 1, 'date' => 2, 'weekday' => 2, 'month' => 2, 'day' => 2, 'event' => 2,
        'time' => 3, 'prayer' => 3, 'duration' => 4, 'not' => 5, 'number' => 6, 'code' => 7,
    ];

    /** A year that only one has comes behind every value that differs. */
    private const LAST = 8;

    /** Kinds of which one can be heard for the other: "five riyals" for "5 am", "Monday" for "today". */
    private const GROUP = [
        'amount' => 'number', 'percent' => 'number', 'number' => 'number', 'duration' => 'number', 'time' => 'number',
        'date' => 'number', 'code' => 'number', 'month' => 'day', 'weekday' => 'day', 'day' => 'day', 'prayer' => 'day',
        'event' => 'day', 'per' => 'per', 'not' => 'not',
    ];

    private const MINUTES = ['minute' => 1, 'hour' => 60, 'day' => 1440, 'week' => 10_080, 'month' => 43_830, 'year' => 525_960];

    /** What a transcript has at one place of the talk. */
    private const SURE = 'sure';

    private const UNSURE = 'unsure';

    private const SILENT = 'silent';

    private const UNREADABLE = 'unreadable';

    private const PAUSE_MS = 1500;

    /** The other transcript is heard at all when it has a line, of either side, this near. */
    private const NEAR_MS = 5000;

    /** Captions that correct themselves do it at once. The next price a minute later is another price. */
    private const CORRECTED_MS = 10_000;

    /** The costs of pairing, in milliseconds of distance: a fact alone, another value, another kind. */
    private const ALONE = 2500;

    private const OTHER_VALUE = 2000;

    private const OTHER_KIND = 1500;

    /** No two facts further apart are ever paired (the same value costs half its distance, two alone cost 5000). */
    private const REACH_MS = 10_000;

    /** Only a transcript without any times gets here: its facts cannot be laid beside others. */
    private const MOST_CELLS = 250_000;

    /** Talk without a full stop is read in parts of about this many bytes, always whole lines. */
    private const LONG_SENTENCE = 2000;

    /** After a full stop, but not after "p.m." or the dirham's "د.": a mark behind two letters or digits. */
    private const SENTENCE_END = '/\n|(?<=[\p{L}\p{N}%٪]{2}[.!?؟۔])\s+/u';

    /** "Fifteen, um, thousand" is fifteen thousand. */
    private const FILLER = '/(?:[,،] ?)?(?<![\p{L}\p{N}])(?:u+h*m+|u+h+|e+r+m*|h+m+|m{2,}|[اآہ]{0,3}م{2,}|[اآ]{2,})(?![\p{L}\p{N}\'’])(?:[,،…]|\.{3})?/iu';

    /**
     * At most five points, what matters most first.
     *
     * @param  array<mixed>  $best  the lines of the best transcript
     * @param  array<mixed>  $live  the lines that stood on the screen
     * @return list<array{side: string, at_ms: int, kind: string, screen: string|null, best: string|null, why: string}> side is `me`, `them` or, with one microphone for all, `both`; at_ms is where to play from
     */
    public static function points(array $best, array $live): array
    {
        $points = [];
        foreach (self::compared($best, $live) as $pair) {
            ['screen' => $a, 'best' => $b] = $pair;
            // "15% or 50%?" still stood there when the call ended: the screen never said which, also when one of them is right.
            $asked = $a !== null && count($a['facts']) > 1;
            // "21 August 2026" and "21 August": the day is right, and only one of the two has heard the year.
            $isYear = $pair['same'] && ! $asked && $pair['yearInOne'];
            if ($pair['corrected'] || ($pair['same'] && ! $asked && ! $isYear)) {
                continue;
            }
            $open = $a !== null && $a['state'] !== null && $a['state'] !== 'clear';
            $kinds = array_map(static fn (array $heard): string => $heard['facts'][0]->kind, array_values(array_filter([$a, $b])));
            usort($kinds, static fn (string $x, string $y): int => self::ORDER[$x] <=> self::ORDER[$y]);
            $at = $b['play'] ?? $a['play'] ?? 0;
            $points[] = [
                'order' => [$isYear ? self::LAST : self::ORDER[$kinds[0]], $open ? 0 : 1, -self::difference($a, $b), $at],
                'point' => [
                    'side' => $pair['side'],
                    'at_ms' => $at,
                    'kind' => $kinds[0],
                    'screen' => $a['text'] ?? null,
                    'best' => $b['text'] ?? null,
                    'why' => match (true) {
                        $open => self::NEVER_CLEARED,
                        $a === null => self::ONLY_IN_TRANSCRIPT,
                        $b === null => self::ONLY_ON_SCREEN,
                        default => self::DIFFERS,
                    },
                ],
            ];
        }
        usort($points, static fn (array $p, array $q): int => $p['order'] <=> $q['order']);

        return array_column(array_slice($points, 0, self::MOST), 'point');
    }

    /**
     * Whether at least half of these lines are in letters and a language that can be compared here. Where they are not, that
     * no point was found says nothing.
     *
     * @param  array<mixed>  $rows  the lines of a transcript, or those that stood on the screen
     */
    public static function readable(array $rows): bool
    {
        $lines = self::lines($rows);

        return 2 * count(array_filter($lines, static fn (array $line): bool => $line['lang'] !== null)) >= count($lines);
    }

    /**
     * How often the screen was right where it said "clear", for the weekly table: numbers only, a row for each language.
     * Only a line's record says "clear", so plain captions count nothing. A value the captions corrected themselves counts
     * as wrong: it stood there as settled. So does a "not" that is missing in a clear line: "I agree" for "I do not agree" is
     * the worst mistake there is, and no fact on the screen shows it.
     *
     * @param  array<mixed>  $best
     * @param  array<mixed>  $live
     * @return list<array{language: string, clear_checked: int, clear_wrong: int}>
     */
    public static function counts(array $best, array $live): array
    {
        $rows = [];
        foreach (self::compared($best, $live) as ['screen' => $a, 'best' => $b, 'same' => $same, 'lostIn' => $line]) {
            if (($a['state'] ?? $line['state'] ?? null) !== 'clear' || ($b['unsure'] ?? false)) {
                continue; // an unsure hearing proves nothing, also when it says the same
            }
            $language = $a['lang'] ?? (($line['lang'] ?? '') ?: $b['lang'] ?? 'en');
            $row = $rows[$language] ?? ['language' => $language, 'clear_checked' => 0, 'clear_wrong' => 0];
            $row['clear_checked']++;
            $row['clear_wrong'] += $same ? 0 : 1;
            $rows[$language] = $row;
        }
        ksort($rows);

        return array_values($rows);
    }

    /**
     * Every fact of the screen with its partner in the best transcript, without those nobody can judge.
     *
     * @param  array<mixed>  $best
     * @param  array<mixed>  $live
     * @return list<Pair>
     */
    private static function compared(array $best, array $live): array
    {
        $screen = self::lines($live);
        $better = self::lines($best);
        $sides = array_unique(array_column([...$screen, ...$better], 'side'));
        $oneMicrophone = in_array('both', $sides, true);
        $read = [];
        $out = [];
        foreach ($oneMicrophone ? ['both'] : $sides as $side) {
            $ofSide = static fn (array $line): bool => $oneMicrophone || $line['side'] === $side;
            $mine = array_values(array_filter($screen, $ofSide));
            $theirs = array_values(array_filter($better, $ofSide));
            if ($mine === [] || $theirs === []) {
                continue; // one of the two never heard this side: there is nothing to lay beside
            }
            foreach (self::pieces($mine, $theirs) as [$mineHere, $theirsHere]) {
                $x = self::facts($mineHere, $read);
                $y = self::facts($theirsHere, $read);
                $pairs = self::align($x, $y);
                $right = [];
                foreach ($pairs as [$i, $j]) {
                    if ($i !== null && $j !== null && self::isSame($x[$i], $y[$j])) {
                        $right[$i] = true;
                    }
                }
                foreach ($pairs as [$i, $j]) {
                    $a = $i === null ? null : $x[$i];
                    $b = $j === null ? null : $y[$j];
                    $same = $i !== null && isset($right[$i]);
                    if (! $same && ! self::canJudge($a, $b, $mineHere, $theirsHere, $screen, $better)) {
                        continue;
                    }
                    $out[] = [
                        'side' => $side, 'screen' => $a, 'best' => $b, 'same' => $same,
                        'yearInOne' => $same && $b !== null && KeyFacts::isYearInOne($a['facts'][0], $b['facts'][0]) && self::canJudge($a, $b, $mineHere, $theirsHere, $screen, $better),
                        'corrected' => $i !== null && $j === null && self::isCorrected($x, $i, $right),
                        'lostIn' => $a === null && $b !== null && $b['facts'][0]->kind === 'not' ? self::lineAt($mineHere, $b) : null,
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Whether two facts that are not the same, or one alone, say anything about the captions.
     *
     * @param  Heard|null  $a  on the screen
     * @param  Heard|null  $b  in the best transcript
     * @param  list<Line>  $mineHere  the lines of this piece
     * @param  list<Line>  $theirsHere
     * @param  list<Line>  $screen  the lines of the whole call
     * @param  list<Line>  $better
     */
    private static function canJudge(?array $a, ?array $b, array $mineHere, array $theirsHere, array $screen, array $better): bool
    {
        $alone = $a === null ? $b : ($b === null ? $a : null);
        if ($alone !== null) {
            if ($alone['facts'][0]->soft) {
                return false; // "a week or so"
            }
            if ($alone['facts'][0]->value === null) {
                return false; // an open doubt about a "not" that the best transcript does not hear either
            }
            if (self::near($a === null ? $screen : $better, $alone, self::NEAR_MS) === []) {
                return false; // the other one was not running here
            }
        }
        $onScreen = $a === null ? self::around($mineHere, $alone) : (($a['state'] === null ? ! $a['unsure'] : $a['state'] === 'clear') ? self::SURE : self::UNSURE);
        $inBest = $b === null ? self::around($theirsHere, $alone) : ($b['unsure'] ? self::UNSURE : self::SURE);
        if ($onScreen === self::UNREADABLE || $inBest === self::UNREADABLE) {
            return false; // it may well stand there, in letters or a language the word lists do not know
        }

        return $inBest !== self::UNSURE || $onScreen !== self::SURE; // where the better hearing is unsure and the captions were clear, nobody knows better
    }

    /**
     * Whether the captions put it right themselves: the next value of this kind, soon after, is the one that was said.
     *
     * @param  list<Heard>  $x
     * @param  array<int, true>  $right
     */
    private static function isCorrected(array $x, int $i, array $right): bool
    {
        $fact = $x[$i]['facts'][0];
        if ($fact->kind === 'not' || ! in_array($x[$i]['state'], [null, 'clear'], true)) {
            return false; // the next "not" belongs to other words, and an open question was not answered
        }
        for ($n = $i + 1; $n < count($x) && $x[$n]['at'] - $x[$i]['at'] <= self::CORRECTED_MS; $n++) {
            if (self::isAlike($fact, $x[$n]['facts'][0])) {
                return isset($right[$n]);
            }
        }

        return false;
    }

    /**
     * The lines of which less than [$reach] lies between them and the fact, in their order.
     *
     * @param  list<Line>  $lines
     * @param  Heard  $fact
     * @return list<Line>
     */
    private static function near(array $lines, array $fact, int $reach): array
    {
        $low = 0;
        $high = count($lines);
        while ($low < $high) { // the first line that starts too late; a walk through a long call for every fact takes minutes
            $middle = intdiv($low + $high, 2);
            if ($lines[$middle]['from'] - $reach < $fact['to']) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $near = [];
        while ($low-- > 0 && $lines[$low]['until'] + $reach > $fact['from']) {
            if ($lines[$low]['to'] + $reach > $fact['from']) {
                $near[] = $lines[$low];
            }
        }

        return array_reverse($near);
    }

    /**
     * The line that shares the most time with a fact of the other transcript, or is the nearest; null when all is silent there.
     *
     * @param  list<Line>  $lines
     * @param  Heard  $fact
     * @return Line|null
     */
    private static function lineAt(array $lines, array $fact): ?array
    {
        $at = null;
        $most = -self::PAUSE_MS;
        foreach (self::near($lines, $fact, self::PAUSE_MS) as $line) {
            $together = min($line['to'], $fact['to']) - max($line['from'], $fact['from']);
            if ($together > $most) {
                [$at, $most] = [$line, $together];
            }
        }

        return $at;
    }

    /**
     * How sure a transcript is of its words around a fact that stands only in the other one.
     *
     * @param  list<Line>  $lines
     * @param  Heard  $fact
     */
    private static function around(array $lines, array $fact): string
    {
        $line = self::lineAt($lines, $fact);
        if ($line === null) {
            return self::SILENT;
        }
        if ($line['lang'] === null) {
            return self::UNREADABLE;
        }
        $unsure = $line['unsure'];
        foreach ($line['words'] as [, , $from, $to, $wordUnsure]) {
            $unsure = $unsure || ($wordUnsure && $from <= $fact['to'] && $to >= $fact['from']);
        }

        return $unsure ? self::UNSURE : self::SURE;
    }

    /**
     * The lines of both transcripts, cut where both are silent.
     *
     * @param  list<Line>  $mine
     * @param  list<Line>  $theirs
     * @return list<array{list<Line>, list<Line>}>
     */
    private static function pieces(array $mine, array $theirs): array
    {
        $pieces = [];
        $end = null;
        for ($i = $j = 0; isset($mine[$i]) || isset($theirs[$j]);) {
            $which = isset($mine[$i]) && (! isset($theirs[$j]) || $mine[$i]['from'] <= $theirs[$j]['from']) ? 0 : 1;
            $line = $which === 0 ? $mine[$i++] : $theirs[$j++];
            if ($end === null || $line['from'] - $end >= self::PAUSE_MS) {
                $pieces[] = [[], []];
            }
            $pieces[count($pieces) - 1][$which][] = $line;
            $end = max($end ?? 0, $line['to']);
        }

        return $pieces;
    }

    /**
     * The pairing that costs the least: [place in $x, place in $y], null for "stands alone". Each row looks only at the
     * facts within reach of its own, so three hours without a pause stay quick.
     *
     * @param  list<Heard>  $x
     * @param  list<Heard>  $y
     * @return list<array{int|null, int|null}>
     */
    private static function align(array $x, array $y): array
    {
        $n = count($x);
        $m = count($y);
        $soonest = [$n => PHP_INT_MAX];
        for ($i = $n - 1; $i >= 0; $i--) {
            $soonest[$i] = min($soonest[$i + 1], $x[$i]['from']);
        }
        $first = $last = [];
        $latest = PHP_INT_MIN;
        for ($i = $low = $high = 0; $i <= $n; $i++) {
            $first[$i] = $low; // a step into this row pairs the fact before it, so it starts where that one may look
            while ($low < $m && $y[$low]['to'] + self::REACH_MS < $soonest[$i]) {
                $low++; // too early for this fact and for all that follow
            }
            $latest = $i < $n ? max($latest, $x[$i]['to']) : $latest;
            while ($high < $m && $y[$high]['from'] - self::REACH_MS <= $latest) {
                $high++;
            }
            $last[$i] = max($low, $high);
        }
        $last[$n] = $m;
        $cells = 0;
        for ($i = 0; $i <= $n; $i++) {
            $last[$i] = $i < $n ? max($last[$i], $first[$i + 1]) : $m;
            $cells += $last[$i] - $first[$i] + 1;
        }
        if ($cells > self::MOST_CELLS) {
            return [];
        }

        $before = [];
        $steps = [];
        for ($i = 0; $i <= $n; $i++) {
            $row = [];
            for ($j = $first[$i]; $j <= $last[$i]; $j++) {
                $cost = $i === 0 && $j === 0 ? 0 : PHP_INT_MAX;
                $step = 0;
                if (isset($before[$j - 1]) && ($pair = self::cost($x[$i - 1], $y[$j - 1])) !== null) {
                    [$cost, $step] = [$before[$j - 1] + $pair, 1];
                }
                if (isset($before[$j]) && $cost > $before[$j] + self::ALONE) {
                    [$cost, $step] = [$before[$j] + self::ALONE, 2];
                }
                if (isset($row[$j - 1]) && $cost > $row[$j - 1] + self::ALONE) {
                    [$cost, $step] = [$row[$j - 1] + self::ALONE, 3];
                }
                $row[$j] = $cost;
                $steps[$i][$j] = $step;
            }
            $before = $row;
        }

        $pairs = [];
        for ($i = $n, $j = $m; $i > 0 || $j > 0;) {
            $step = $steps[$i][$j];
            $pairs[] = [$step === 3 ? null : --$i, $step === 2 ? null : --$j];
        }

        return array_reverse($pairs);
    }

    /**
     * What it costs to take two facts for one place of the talk; null when they cannot be.
     *
     * @param  Heard  $a
     * @param  Heard  $b
     */
    private static function cost(array $a, array $b): ?int
    {
        [$one, $two] = [$a['facts'][0], $b['facts'][0]];
        if (self::GROUP[$one->kind] !== self::GROUP[$two->kind]) {
            return null;
        }
        // The silence between them counts whole. How far apart they start counts less: without the times of the words that is an estimate.
        $far = max(0, $a['from'] - $b['to'], $b['from'] - $a['to']) + intdiv(abs($a['at'] - $b['at']), 4);
        if (self::isSame($a, $b)) {
            return $one->kind === 'not' ? 2 * $far : intdiv($far, 2); // a "not" is said every few seconds, a price is not
        }

        return self::OTHER_VALUE + $far + ($one->kind === $two->kind ? 0 : self::OTHER_KIND);
    }

    /**
     * The same value in any of its readings.
     *
     * @param  Heard  $a
     * @param  Heard  $b
     */
    private static function isSame(array $a, array $b): bool
    {
        foreach ($a['facts'] as $one) {
            foreach ($b['facts'] as $two) {
                if ($one->value !== null && $two->value !== null
                    && (KeyFacts::same($one, $two) || self::isSameLength($one, $two) || self::isSameHour($one, $two) || self::isSameHour($two, $one))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** "An hour" and "60 minutes", "two years" and "24 months". */
    private static function isSameLength(Fact $a, Fact $b): bool
    {
        return $a->kind === 'duration' && $b->kind === 'duration' && isset(self::MINUTES[$a->unit ?? ''], self::MINUTES[$b->unit ?? '']) && self::size($a) === self::size($b);
    }

    /** "At three" and "at 3:00". */
    private static function isSameHour(Fact $time, Fact $number): bool
    {
        return $time->kind === 'time' && $number->kind === 'number' && $number->unit === null && $number->value >= 1 && $number->value < 13
            && fmod((float) $time->value, 720) === fmod(round($number->value * 60), 720);
    }

    /** Two values of which one can stand for the other: "five thousand" and "7,000 riyals". */
    private static function isAlike(Fact $a, Fact $b): bool
    {
        return $a->kind === $b->kind || (in_array($a->kind, ['amount', 'number'], true) && in_array($b->kind, ['amount', 'number'], true));
    }

    /**
     * How far the two are apart, to put the larger mistake first. A value that is missing counts whole.
     *
     * @param  Heard|null  $a
     * @param  Heard|null  $b
     */
    private static function difference(?array $a, ?array $b): float
    {
        $most = 0.0;
        foreach ($a['facts'] ?? [null] as $one) {
            foreach ($b['facts'] ?? [null] as $two) {
                $most = max($most, self::apart($one, $two));
            }
        }

        return $most;
    }

    private static function apart(?Fact $a, ?Fact $b): float
    {
        if ($a !== null && $b !== null) {
            $sameMoney = $a->kind !== 'amount' || $b->kind !== 'amount' || KeyFacts::same(new Fact('amount', 1, $a->unit), new Fact('amount', 1, $b->unit));
            if (! self::isAlike($a, $b) || ! $sameMoney) {
                return INF;
            }
        }
        $x = $a === null ? 0.0 : self::size($a);
        $y = $b === null ? 0.0 : self::size($b);

        return $x === null || $y === null ? 0.0 : abs($x - $y);
    }

    /** A fact as one number: money and percent as they are, spans and times in minutes, dates in days. A weekday has none. */
    private static function size(Fact $fact): ?float
    {
        if ($fact->kind === 'date' && $fact->value !== null) {
            [$day, $month] = [...explode('-', (string) $fact->value), '0'];

            return (float) $day + 31 * (float) $month;
        }
        if (! is_int($fact->value) && ! is_float($fact->value)) {
            return null;
        }

        return (float) $fact->value * ($fact->kind === 'duration' ? self::MINUTES[$fact->unit ?? ''] ?? 1 : 1);
    }

    /**
     * The facts of one transcript in a piece, in the order they were said. Lines in one language are one text.
     *
     * @param  list<Line>  $lines
     * @param  array<string, list<Fact>>  $read  what was read before: two good transcripts share most of their sentences
     * @return list<Heard>
     */
    private static function facts(array $lines, array &$read): array
    {
        $runs = [];
        $lang = null;
        foreach ($lines as $n => $line) {
            if ($line['lang'] === null) {
                $lang = null;

                continue;
            }
            if ($lang === null || ($line['lang'] !== '' && $line['lang'] !== $lang)) {
                $lang = $line['lang'] ?: array_find(array_slice($lines, $n), static fn (array $next): bool => (string) $next['lang'] !== '')['lang'] ?? 'en';
                $runs[] = ['lang' => $lang, 'lines' => []];
            }
            $runs[count($runs) - 1]['lines'][] = $line;
        }
        $out = [];
        foreach ($runs as $run) {
            array_push($out, ...self::factsOf($run['lines'], $run['lang'], $read));
        }

        return $out;
    }

    /**
     * @param  list<Line>  $lines  all in one language
     * @param  array<string, list<Fact>>  $read
     * @return list<Heard>
     */
    private static function factsOf(array $lines, string $lang, array &$read): array
    {
        // All places here are bytes of $text.
        $text = '';
        $starts = $marks = [];
        $cut = 0;
        foreach ($lines as $line) {
            if ($text !== '') {
                $long = strlen($text) - $cut > self::LONG_SENTENCE;
                $text .= $long ? "\n" : ' ';
                $cut = $long ? strlen($text) : $cut;
            }
            $start = strlen($text);
            $starts[] = $start;
            foreach ($line['marks'] as $mark) {
                $marks[] = [...$mark, 'start' => $start + $mark['start'], 'end' => $start + $mark['end']];
            }
            $text .= $line['text'];
            $cut = preg_match('/[.!?؟۔]\s*$/u', $line['text']) === 1 ? strlen($text) : $cut;
        }

        /** @var list<array{int, int, Fact}> $found */
        $found = [];
        $no = null;
        foreach (preg_split(self::SENTENCE_END, $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [$sentence, $offset]) {
            // Spaces of the same length, so every place stays where it is.
            $plain = preg_replace_callback(self::FILLER, static fn (array $m): string => str_repeat(' ', strlen($m[0])), $sentence) ?? $sentence;
            foreach ($read[$lang.'|'.$plain] ??= KeyFacts::read($plain, $lang) as $fact) {
                $start = $offset + strlen(mb_substr($plain, 0, $fact->start, 'UTF-8'));
                $again = $fact->kind === 'not' && $no !== null && preg_match('/^[\s\p{P}]*$/u', substr($text, $no, $start - $no)) === 1;
                $end = $offset + strlen(mb_substr($plain, 0, $fact->end, 'UTF-8'));
                $no = $fact->kind === 'not' ? $end : null;
                if (! $again) { // "no, no, no" is one no
                    $found[] = [$start, $end, $fact];
                }
            }
        }

        $out = [];
        $m = $k = 0;
        $asked = null;
        $place = static function (int $start, int $end, Fact $fact, ?array $mark) use (&$k, $lines, $starts, $text, $lang): array {
            while (isset($starts[$k + 1]) && $starts[$k + 1] <= $start) {
                $k++;
            }

            return self::place($lines, $starts, $k, $start, $end, $mark) + ['facts' => [$fact], 'text' => trim(substr($text, $start, $end - $start)), 'lang' => $lang];
        };
        foreach ([...$found, null] as $next) {
            // The doubts of the record behind which the reader finds no fact: "can", where one ear heard "can't".
            while (isset($marks[$m]) && ($next === null || $marks[$m]['end'] <= $next[0])) {
                if ($asked !== $m && $marks[$m]['state'] !== 'clear' && isset(self::ORDER[$marks[$m]['kind']])) {
                    $out[] = $place($marks[$m]['start'], $marks[$m]['end'], new Fact($marks[$m]['kind'], null), $marks[$m]);
                }
                $m++;
            }
            if ($next === null) {
                break;
            }
            [$start, $end, $fact] = $next;
            $mark = isset($marks[$m]) && $marks[$m]['start'] < $end ? $marks[$m] : null;
            if ($mark !== null && $mark['state'] !== 'clear') {
                if ($asked === $m) {
                    $out[count($out) - 1]['facts'][] = $fact; // "15% or 50%?" is one open question, not two facts

                    continue;
                }
                [$start, $end] = [min($start, $mark['start']), max($end, $mark['end'])];
            }
            $out[] = $place($start, $end, $fact, $mark);
            $asked = $mark === null ? $asked : $m;
        }

        return $out;
    }

    /**
     * When a fact was said: by its own sound or words, else somewhere in its line.
     *
     * @param  list<Line>  $lines
     * @param  list<int>  $starts  where each line starts in the text
     * @param  int  $k  the line the fact starts in
     * @param  Mark|null  $mark  what the record of the line says about it
     * @return array{from: int, to: int, at: int, play: int, unsure: bool, state: string|null}
     */
    private static function place(array $lines, array $starts, int $k, int $start, int $end, ?array $mark): array
    {
        $line = $lines[$k];
        $from = $to = null;
        $unsure = false;
        for ($n = $k; isset($lines[$n]) && $starts[$n] < $end; $n++) {
            $unsure = $unsure || $lines[$n]['unsure'];
            foreach ($lines[$n]['words'] as [$first, $behind, $wordFrom, $wordTo, $wordUnsure]) {
                if ($end > $starts[$n] + $first && $start < $starts[$n] + $behind) {
                    $from ??= $wordFrom;
                    $to = $wordTo;
                    $unsure = $unsure || $wordUnsure;
                }
            }
        }
        [$from, $to] = $mark['sound'] ?? [$from, $to];

        return [
            'from' => $from ?? $line['from'],
            'to' => max($from ?? $line['from'], $to ?? $lines[$n - 1]['to']),
            'at' => $from ?? $line['from'] + intdiv(($line['to'] - $line['from']) * ($start - $starts[$k]), strlen($line['text'])),
            'play' => $from ?? $line['from'],
            'unsure' => $unsure,
            'state' => $mark['state'] ?? null,
        ];
    }

    /**
     * The one reader for both forms of a line: a row of a transcript, or the record of a caption with its facts.
     *
     * @param  array<mixed>  $rows
     * @return list<Line> in the order they were said
     */
    private static function lines(array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $text = is_array($row) ? $row['shown']['text'] ?? $row['text'] ?? null : null;
            if (! is_array($row) || ! is_string($text) || trim($text) === '') {
                continue;
            }
            $text = mb_scrub($text, 'UTF-8');
            $from = (int) ($row['start_ms'] ?? 0);
            $lines[] = [
                'side' => self::sideOf($row),
                'from' => $from,
                'to' => max($from, (int) ($row['end_ms'] ?? $from)),
                'until' => 0,
                'text' => $text,
                'lang' => isset($row['flag']) ? null : self::languageOf($text, $row['lang'] ?? $row['language'] ?? null), // flagged: heard in the wrong letters
                'state' => is_string($row['state'] ?? null) ? $row['state'] : null,
                'unsure' => (bool) ($row['uncertain'] ?? false),
                'words' => self::words($text, (array) ($row['words'] ?? [])),
                'marks' => self::marks($text, (array) ($row['facts'] ?? [])),
            ];
        }
        usort($lines, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
        $until = 0;
        foreach ($lines as $n => $line) {
            $lines[$n]['until'] = $until = max($until, $line['to']);
        }

        return $lines;
    }

    /**
     * Whose line it is. "Speaker 2" is a voice an engine told apart in one recording of everybody: its channel is not a side
     * of the call.
     *
     * @param  array<mixed>  $row
     */
    private static function sideOf(array $row): string
    {
        return match (true) {
            in_array($row['side'] ?? null, ['me', 'them', 'both'], true) => $row['side'],
            is_string($row['speaker'] ?? null) && str_starts_with($row['speaker'], 'Speaker') => 'both',
            default => (int) ($row['channel'] ?? 1) === 2 ? 'them' : 'me',
        };
    }

    /** The word lists a line is read with; '' for a line without letters ("50%"), null when there are none for it. */
    private static function languageOf(string $text, mixed $tag): ?string
    {
        if (preg_match('/\p{L}/u', $text) !== 1) {
            return '';
        }
        $tag = is_string($tag) ? strtolower($tag) : '';
        $main = explode('-', $tag)[0];
        $main = $main === 'hi' ? 'ur' : $main; // spoken Urdu, as everywhere in the app
        if (! in_array($main, ['', 'en', 'ar', 'ur'], true) || preg_match('/[^\P{L}\p{Latin}\p{Arabic}\p{Common}\p{Inherited}]/u', $text) === 1) {
            return null;
        }
        if (preg_match('/(?=\p{L})\p{Arabic}/u', $text) === 1) {
            return $main === 'ar' || $main === 'ur' ? $main : KeyFacts::guessLang($text);
        }

        return match (true) {
            $main === 'en', $main === 'ar' => 'en', // English words in an Arabic call
            $tag === 'ur-latn' => 'ur-Latn',
            default => KeyFacts::guessLang($text),
        };
    }

    /**
     * Where the words of a line stand in its text (in bytes) and when they were said: [start, end, from, to, unsure].
     *
     * @param  array<mixed>  $words
     * @return list<array{int, int, int, int, bool}>
     */
    private static function words(string $text, array $words): array
    {
        $out = [];
        $at = 0;
        foreach ($words as $word) {
            $said = is_array($word) && is_string($word['text'] ?? null) ? trim($word['text']) : '';
            $start = $said === '' ? false : strpos($text, $said, $at);
            if ($start !== false) { // a word that somebody corrected is passed over
                $at = $start + strlen($said);
                $out[] = [$start, $at, (int) ($word['start_ms'] ?? 0), (int) ($word['end_ms'] ?? 0), Word::isUncertain($word['confidence'] ?? null)];
            }
        }

        return $out;
    }

    /**
     * What the record of a line says about its facts, in the order they stand on the screen. Its places are UTF-16 units.
     *
     * @param  array<mixed>  $facts
     * @return list<Mark>
     */
    private static function marks(string $text, array $facts): array
    {
        if ($facts === []) {
            return [];
        }
        $wide = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $bytes = static fn (int $units): int => strlen(mb_convert_encoding(substr($wide, 0, 2 * $units), 'UTF-8', 'UTF-16LE'));
        $out = [];
        foreach ($facts as $fact) {
            $kind = is_array($fact) ? $fact['kind'] ?? null : null;
            if (! is_array($fact) || ! is_string($kind) || in_array($kind, ['name', 'word'], true) || ! isset($fact['in_shown'][1])) {
                continue; // the best transcript is no judge of names, and a word is no number
            }
            $out[] = [
                'start' => $bytes((int) $fact['in_shown'][0]),
                'end' => $bytes((int) $fact['in_shown'][1]),
                'kind' => $kind,
                'state' => (string) ($fact['state'] ?? 'clear'),
                'sound' => isset($fact['sound'][1]) ? [(int) $fact['sound'][0], (int) $fact['sound'][1]] : null,
            ];
        }
        usort($out, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $out;
    }
}
