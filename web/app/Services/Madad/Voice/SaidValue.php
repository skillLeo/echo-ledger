<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\SaidDay;

/**
 * Reads one part of a line (an amount, a percent, a day, an hour) out of the words somebody said for it. It is sure only when there
 * is one reading: both ears have it, nothing else of its kind was said that nobody can explain, and the number is of the size that
 * stands there. Everything else is two readings to choose from, or none.
 */
final class SaidValue
{
    private const MONEY = ['amount', 'number'];

    private const DAYS = ['date', 'weekday', 'day', 'month', 'event'];

    /** From here on a number is another size: "four and a half" for 4,500, or a zero too many. */
    private const FACTOR = 10;

    /** Half the price or less, double or more: nobody takes that from a voice without asking. */
    private const LEAP = 2;

    /** @var list<string> as a field of the page takes them, those of the first one before those of the second */
    public array $readings = [];

    /** @var list<string> what the second one heard for a part of which the first heard nothing: never on a button, always shown */
    public array $onlySecond = [];

    public bool $isSure = false;

    /** They named another money than the line has. */
    public bool $isOther = false;

    /** They said what stands there already, and nothing else. */
    public bool $isNow = false;

    /** Not said for this line: it stands outside of its words, and nobody claims it. */
    public bool $isBeside = false;

    /** @var array{0: list<string>, 1: list<string>} what each of the two heard, alone */
    public array $each = [[], []];

    /** @var array{0: bool, 1: bool} whether each of them heard it in the words of the line */
    public array $isInside = [false, false];

    /** @var array{0: bool, 1: bool} whether each of them heard something of this kind there that nobody can read: "in February" */
    public array $isUnread = [false, false];

    /** He names another whole day than the one that a button would have, or one that does not exist: no button, he writes it. */
    public bool $isMoved = false;

    /** What stands there is one of the readings. */
    public bool $canBeNow = false;

    private function __construct() {}

    /**
     * Each of the two is read alone, from its own words, and only then are they laid together. So nothing that one of them heard
     * can hide what the other did.
     *
     * @param  'money'|'percent'|'date'|'time'  $part
     * @param  list<Span>  $places  the words that were said for this line
     * @param  array{0: list<Fact>, 1: list<Fact>}  $free  what he said and nobody claims, outside of these words, as each of the two heard it
     * @param  array<string, int|string>  $now  the value of the line
     * @param  bool  $bareIsMoney  a number without a word beside it is an amount here
     */
    public static function read(string $part, BothEars $ears, array $places, array $free, array $now, string $today, bool $bareIsMoney): self
    {
        $value = new self;
        $unit = (string) ($now['unit'] ?? '');
        $old = match (true) {
            ! isset($now[$part]) => '',
            $part === 'money' => self::amount($now['money'] / 10 ** PageMoney::places($unit), $unit),
            default => (string) $now[$part],
        };
        if ($part === 'money' && $unit !== '') {
            $all = [...self::factsAt($ears->line, $places, self::MONEY), ...$ears->factsBeside($places, self::MONEY)];
            $value->isOther = array_any($all, static fn (Fact $fact): bool => $fact->unit !== null && ! Lists::all()->sameMoney($fact->unit, $unit));
            if ($value->isOther) {
                return $value;
            }
        }
        $both = [];
        foreach ([[$ears->line, $places, $free[0]], [$ears->other, $ears->besideAll($places), $free[1]]] as [$line, $at, $beside]) {
            $both[] = match ($part) {
                'money' => self::numbers(self::factsAt($line, $at, self::MONEY), array_filter($beside, static fn (Fact $fact): bool => in_array($fact->kind, self::MONEY, true)), $old, static fn (int|float|string $number): string => self::amount((float) $number, $unit)),
                'percent' => self::numbers(self::percents($line, $at, $bareIsMoney), array_filter($beside, static fn (Fact $fact): bool => $fact->kind === 'percent'), $old, static fn (int|float|string $number): string => (string) $number),
                'date' => self::days($line, $at, $beside, $old, $today),
                'time' => self::times($line, $at, $beside, $old),
            };
        }
        [[$first, $isInside, $isClear], [$second, $isInsideToo, $isClearToo]] = $both;
        $value->isMoved = $part === 'date' && (self::isMoved($ears->line, $places, $free[0], $old, $today) || self::isMoved($ears->other, $ears->besideAll($places), $free[1], $old, $today));
        $value->isUnread = [$first === [] && $isInside && $part === 'date', $second === [] && $isInsideToo && $part === 'date'];
        // "40% on Friday the 18th", and the 18th is a Monday, or "on Friday or Monday": the day of the page beside his 40% would be
        // one that he did not say.
        $value->isMoved = $value->isMoved || ($old !== '' && $value->isUnread[0] && self::factsAt($ears->line, $places, ['date', 'weekday', 'event']) !== []);
        if ($first === []) {
            $value->onlySecond = $second;

            return $value;
        }
        $value->isBeside = ! $isInside;
        $value->isInside = [$isInside, $isInsideToo];
        if ($part === 'money' && $old !== '') {
            [$first, $second] = [self::withThousand($first, (float) $old), self::withThousand($second, (float) $old)];
        }
        $value->each = [$first, $second];
        $value->readings = array_values(array_unique([...$first, ...$second]));
        $value->canBeNow = in_array($old, $value->readings, true);
        $value->isSure = $isClear && $isClearToo && $isInside && count($value->readings) === 1 && ! array_any(self::factsAt($ears->line, $places, self::kinds($part)),
            static fn (Fact $fact): bool => $ears->doubtsAt(new Span($ears->line, $fact->start, $fact->end)) !== []);
        if ($part === 'money' && $old !== '' && (float) $old > 0 && ! self::isNear((float) $value->readings[0], (float) $old, self::LEAP)) {
            $value->isSure = false;
        }
        if (! $value->isBeside && ! $value->isMoved && $value->readings === [$old]) {
            [$value->isNow, $value->readings] = [true, []];
        }

        return $value;
    }

    /**
     * Whether [$typed] has every number, day and hour that [$sentence] says, but for what stands in [$others]. A day that nobody can
     * read, or a number that no part of it has, is not in it.
     *
     * @param  array<string, string>  $typed  the fields of one button
     * @param  list<Span>  $others  words that were said for other lines, as each of the two heard them, and what he only takes back
     */
    public static function isIn(Span $sentence, array $typed, array $others, string $today): bool
    {
        $line = $sentence->line;
        $isInText = static fn (Fact $fact): bool => preg_match('/(?<![\p{L}\p{N}.,])'.preg_quote($fact->text, '/').'(?![\p{L}\p{N}]|[.,]\p{N})/u', $typed['text'] ?? '') === 1;
        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => ! $fact->weak && in_array($fact->kind, ['amount', 'number', 'percent', 'time', 'prayer', ...self::DAYS], true)
            && $sentence->holds($fact->start, $fact->end) && ! $isInText($fact) && ! array_any($others, static fn (Span $place): bool => $place->line === $line && $place->touches($fact->start, $fact->end))));
        $number = static fn (string $part): ?float => ($typed[$part] ?? '') === '' ? null : (float) str_replace(',', '', $typed[$part]);
        [$money, $percent] = [$number('money'), $number('percent')];
        $has = static fn (Fact $fact): bool => match ($fact->kind) {
            'percent' => $percent !== null && (float) $fact->value === $percent,
            'amount' => $money !== null && in_array($money, [(float) $fact->value, (float) $fact->value * 1000], true),
            'number' => ($money !== null && in_array($money, [(float) $fact->value, (float) $fact->value * 1000], true)) || ($percent !== null && (float) $fact->value === $percent),
            'time' => in_array($typed['time'] ?? '', self::hours($fact)[0], true),
            default => false,
        };
        $days = array_values(array_filter($facts, static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true)));
        if ($days !== []) {
            $words = (new Span($line, $days[0]->start, $days[count($days) - 1]->end))->text();
            [$read, , $isPlain] = self::daysOf($words, $line, $typed['date'] ?? '', $today);
            if (! $isPlain || ! in_array($typed['date'] ?? '', $read, true)) {
                return false;
            }
        }

        return array_all($facts, static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true) || $has($fact));
    }

    /** @return list<string> the kinds of facts that can be [$part] */
    public static function kinds(string $part): array
    {
        return ['money' => self::MONEY, 'percent' => ['percent', 'number'], 'date' => self::DAYS, 'time' => ['time', 'prayer']][$part];
    }

    /**
     * The amounts or percents that one of them heard.
     *
     * @param  list<Fact>  $said
     * @param  array<Fact>  $beside
     * @param  callable(int|float|string): string  $write
     * @return array{0: list<string>, 1: bool, 2: bool} the readings, whether they stand in the words of the line, and whether each is clear
     */
    private static function numbers(array $said, array $beside, string $old, callable $write): array
    {
        $each = [];
        $isClear = true;
        foreach ($said as $fact) {
            $also = array_values(array_filter($fact->also, static fn (array $also): bool => $also[0] === 'number' || $also[0] === 'amount'));
            $each[] = array_values(array_unique([$write($fact->value), ...array_map(static fn (array $one): string => $write($one[1]), $also)]));
            $isClear = $isClear && $fact->also === [] && ! $fact->odd && ! $fact->weak && ! $fact->maybe && ! $fact->bare && $fact->withOne === null;
        }
        $new = array_find($each, static fn (array $one): bool => $one !== [$old]);
        // "4,500. No, wait, 4,800."
        foreach ($new === null ? [] : $beside as $fact) {
            if ($fact->kind !== 'number' || self::isNear((float) $fact->value, (float) $new[0])) {
                $each[] = [$write($fact->value)];
                $isClear = false;
            }
        }

        return [array_values(array_unique(array_merge([], ...$each))), true, $isClear];
    }

    /**
     * The days that [$words] can mean, whether that is one day, and whether nothing keeps it open.
     *
     * @return array{0: list<string>, 1: bool, 2: bool}
     */
    private static function daysOf(string $words, Line $line, string $old, string $today): array
    {
        $when = SaidDay::when($words, $line->lang(), $today, null);
        $isYearSaid = preg_match('/\p{Nd}{4}/u', $words) === 1;
        $days = [];
        foreach ($when->days() as [$from, $to]) {
            $before = $isYearSaid ? [] : array_filter([$old, $today], static fn (string $day): bool => $day !== '' && substr($day, 4) === substr($from, 4) && (int) $from === (int) $day + 1);
            $days = [...$days, ...($from === $to ? [...$before, $from] : [])];
        }

        return [array_values(array_unique($days)), $when->kind() === 'day', ! $when->past && ! $when->open && ! $when->expected];
    }

    /**
     * The days that one of them heard. "5 January", said on that day or about that day of the page, can be this one or the one a
     * year later.
     *
     * @param  list<Span>  $places
     * @param  list<Fact>  $free
     * @return array{0: list<string>, 1: bool, 2: bool}
     */
    private static function days(Line $line, array $places, array $free, string $old, string $today): array
    {
        $isClear = true;
        $read = static function (string $words) use ($line, $old, $today, &$isClear): array {
            [$days, $isOne, $isPlain] = self::daysOf($words, $line, $old, $today);
            $isClear = $isClear && $isOne && $isPlain;

            return $days;
        };
        $said = array_filter($places, static fn (Span $place): bool => self::factsAt($line, [$place], [...self::DAYS, 'duration', 'number']) !== []);
        $each = array_map(static fn (Span $place): array => $read($place->text()), array_values($said));
        $free = array_values(array_filter($free, static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true)));
        $isInside = array_filter($each) !== [] || self::factsAt($line, $places, [...self::DAYS, 'duration']) !== [];
        [$alone, $pairs] = $isInside ? self::apart($line, $free) : [self::together($line, $free), []];

        $each = array_values(array_filter([...$each, ...array_map($read, [...$alone, ...$pairs])]));

        return [array_values(array_unique(array_merge([], ...$each))), $isInside, $isClear];
    }

    /**
     * @param  list<Span>  $places
     * @param  list<Fact>  $free
     * @return array{0: list<string>, 1: bool, 2: bool}
     */
    private static function times(Line $line, array $places, array $free, string $old): array
    {
        $said = self::factsAt($line, $places, ['time']);
        $each = [];
        $isClear = true;
        foreach ([...$said, ...array_filter($free, static fn (Fact $fact): bool => $fact->kind === 'time' && $said !== [])] as $fact) {
            [$each[], $isOne] = self::hours($fact);
            $isClear = $isClear && $isOne && $fact->also === [];
        }

        return [array_values(array_unique(array_merge([], ...$each))), true, $isClear];
    }

    /**
     * "Four and a half" for a price of 5,000: the thousand was left out.
     *
     * @param  list<string>  $readings
     * @return list<string>
     */
    private static function withThousand(array $readings, float $old): array
    {
        $long = (float) ($readings[0] ?? 0) * 1000;

        return $long > 0 && $long < 1000 * 1000 && self::isNear($long, $old) && ! self::isNear($long / 1000, $old, self::LEAP) ? array_values(array_unique([(string) (int) round($long), ...$readings])) : $readings;
    }

    /**
     * The words of days that stand together: "Monday the 18th" is one day, and not two.
     *
     * @param  list<Fact>  $days
     * @return list<string>
     */
    private static function together(Line $line, array $days): array
    {
        $words = [];
        foreach (BothEars::sentences($line) as $sentence) {
            $in = array_values(array_filter($days, static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end)));
            if ($in !== []) {
                $words[] = (new Span($line, $in[0]->start, $in[count($in) - 1]->end))->text();
            }
        }

        return $words;
    }

    /**
     * Whether a weekday with its date, which nobody claims, is another day than the one in the words of the line.
     *
     * @param  list<Span>  $places
     * @param  list<Fact>  $free
     */
    private static function isMoved(Line $line, array $places, array $free, string $old, string $today): bool
    {
        [$said, $isInside] = self::days($line, $places, [], $old, $today);
        $pairs = self::apart($line, array_values(array_filter($free, static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true))))[1];

        return $isInside && array_any($pairs, static fn (string $words): bool => array_diff(self::daysOf($words, $line, $old, $today)[0] ?: [''], $said) !== []);
    }

    /**
     * The words of each day, and apart from them those of a weekday with its date: "Friday the 18th" is one day, and none when
     * the 18th is a Monday.
     *
     * @param  list<Fact>  $days
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function apart(Line $line, array $days): array
    {
        $alone = $pairs = [];
        for ($n = 0; $n < count($days); $n++) {
            [$one, $next] = [$days[$n], $days[$n + 1] ?? null];
            $between = $next === null ? '' : mb_substr($line->text, $one->end, max(0, $next->start - $one->end), 'UTF-8');
            if ($next !== null && ($one->kind === 'weekday') !== ($next->kind === 'weekday') && preg_match('/^[\s,،]*(\p{L}+[\s,،]+)?$/u', $between) === 1) {
                $pairs[] = (new Span($line, $one->start, $next->end))->text();
                $n++;
            } else {
                $alone[] = $one->text;
            }
        }

        return [$alone, $pairs];
    }

    /** @return array{0: list<string>, 1: bool} "five" is five in the morning or in the afternoon, "five in the afternoon" is one of them */
    private static function hours(Fact $fact): array
    {
        $minutes = (int) $fact->value;
        $write = static fn (int $at): string => sprintf('%02d:%02d', intdiv($at, 60) % 24, $at % 60);

        return match (true) {
            $fact->unit === 'pm' => [[$write($minutes % 720 + 720)], true],
            $fact->unit === 'am' => [[$write($minutes % 720)], true],
            $minutes >= 780 || $minutes < 60 => [[$write($minutes)], true],
            default => [[$write($minutes % 720 + 720), $write($minutes % 720)], false],
        };
    }

    /**
     * "At five" is an hour, and five percent only for a machine.
     *
     * @param  list<Span>  $places
     * @return list<Fact>
     */
    private static function percents(Line $line, array $places, bool $bareIsMoney): array
    {
        return array_values(array_filter(self::factsAt($line, $places, $bareIsMoney ? ['percent'] : ['percent', 'number']), static fn (Fact $fact): bool => ! in_array('time', array_column($fact->also, 0), true)));
    }

    private static function amount(float|int $number, string $unit): string
    {
        return rtrim(rtrim(number_format($number, PageMoney::places($unit), '.', ''), '0'), '.');
    }

    /**
     * @param  list<Span>  $places
     * @param  list<string>  $kinds
     * @return list<Fact>
     */
    public static function factsIn(BothEars $ears, array $places, array $kinds): array
    {
        return self::factsAt($ears->line, $places, $kinds);
    }

    /**
     * @param  list<Span>  $places
     * @param  list<string>  $kinds
     * @return list<Fact>
     */
    private static function factsAt(Line $line, array $places, array $kinds): array
    {
        return array_values(array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && array_any($places, static fn (Span $place): bool => $place->touches($fact->start, $fact->end))));
    }

    private static function isNear(float $one, float $other, int $factor = self::FACTOR): bool
    {
        return $one > 0 && $other > 0 && max($one, $other) / min($one, $other) < $factor;
    }
}
