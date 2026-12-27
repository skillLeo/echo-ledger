<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\KeyFacts\Text;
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

    /** @var list<string> as a field of the page takes them, the best reading first */
    public array $readings = [];

    public bool $isSure = false;

    /** They named another money than the line has. */
    public bool $isOther = false;

    /** They said what stands there already. */
    public bool $isNow = false;

    /** Not said for this line: it stands in another sentence, and nobody claims it. */
    public bool $isBeside = false;

    private function __construct() {}

    /**
     * @param  'money'|'percent'|'date'|'time'  $part
     * @param  list<Span>  $places  the words that were said for this line
     * @param  list<Fact>  $free  what he said and nobody claims, outside of these words
     * @param  array<string, int|string>  $now  the value of the line
     * @param  bool  $bareIsMoney  a number without a word beside it is an amount here
     */
    public static function read(string $part, BothEars $ears, array $places, array $free, array $now, string $today, bool $bareIsMoney): self
    {
        $value = new self;
        match ($part) {
            'money' => $value->money($ears, $places, $free, $now),
            'percent' => $value->percent($ears, $places, $free, $now, $bareIsMoney),
            'date' => $value->day($ears, $places, $free, $now, $today),
            'time' => $value->time($ears, $places, $free, $now),
        };
        $value->readings = array_values(array_unique($value->readings));
        $value->isSure = $value->isSure && count($value->readings) === 1;

        return $value;
    }

    /** @return list<string> the kinds of facts that can be [$part] */
    public static function kinds(string $part): array
    {
        return ['money' => self::MONEY, 'percent' => ['percent', 'number'], 'date' => self::DAYS, 'time' => ['time', 'prayer']][$part];
    }

    /**
     * @param  list<Span>  $places
     * @param  list<Fact>  $free
     * @param  array<string, int|string>  $now
     */
    private function money(BothEars $ears, array $places, array $free, array $now): void
    {
        $unit = (string) ($now['unit'] ?? '');
        $old = isset($now['money']) ? $now['money'] / 10 ** PageMoney::places($unit) : null;
        $isOld = static fn (Fact $fact): bool => $old !== null && Text::same($fact->value, $old);
        $all = self::factsIn($ears, $places, self::MONEY);
        $this->isOther = array_any([...$all, ...$ears->factsBeside($places, self::MONEY)], static fn (Fact $fact): bool => $fact->unit !== null && $unit !== '' && ! Lists::all()->sameMoney($fact->unit, $unit));
        $said = array_values(array_filter($all, static fn (Fact $fact): bool => ! $isOld($fact) || self::isInDoubt($ears, $fact, self::MONEY)));
        $this->isNow = $all !== [] && $said === [] && ! $this->isOther;
        if ($this->isOther || $said === []) {
            return;
        }
        $beside = array_filter($free, static fn (Fact $fact): bool => $fact->kind === 'amount' || ($fact->kind === 'number' && self::isNear((float) $fact->value, (float) $said[0]->value)));
        $this->numbers($ears, $said, $beside, $isOld, static fn (int|float|string $number): string => rtrim(rtrim(number_format((float) $number, PageMoney::places($unit), '.', ''), '0'), '.'), self::MONEY);
        if ($old !== null && $old > 0 && ! self::isNear((float) $this->readings[0], (float) $old, self::LEAP)) {
            $this->isSure = false;
            $long = (float) $this->readings[0] * 1000;
            if ($this->readings[0] < 1000 && self::isNear($long, (float) $old)) {
                array_unshift($this->readings, (string) (int) round($long)); // "four and a half": the thousand was left out
            }
        }
    }

    /**
     * @param  list<Span>  $places
     * @param  list<Fact>  $free
     * @param  array<string, int|string>  $now
     */
    private function percent(BothEars $ears, array $places, array $free, array $now, bool $bareIsMoney): void
    {
        $isOld = static fn (Fact $fact): bool => Text::same($fact->value, $now['percent'] ?? -1);
        // "At five" is an hour, and five percent only for a machine.
        $all = array_filter(self::factsIn($ears, $places, $bareIsMoney ? ['percent'] : ['percent', 'number']), static fn (Fact $fact): bool => ! in_array('time', array_column($fact->also, 0), true));
        $said = array_values(array_filter($all, static fn (Fact $fact): bool => ! $isOld($fact) || self::isInDoubt($ears, $fact, ['percent', 'number'])));
        $this->isNow = $all !== [] && $said === [];
        if ($said !== []) {
            $this->numbers($ears, $said, array_filter($free, static fn (Fact $fact): bool => $fact->kind === 'percent'), $isOld, static fn (int|float|string $number): string => (string) $number, ['percent', 'number']);
            $this->isSure = $this->isSure && $said[0]->kind === 'percent';
        }
    }

    /**
     * Whether the second one heard another number in the place of [$fact].
     *
     * @param  list<string>  $kinds
     */
    private static function isInDoubt(BothEars $ears, Fact $fact, array $kinds): bool
    {
        return array_any($ears->doubtsAt(new Span($ears->line, $fact->start, $fact->end)), static fn (Doubt $doubt): bool => $doubt->second !== null && in_array($doubt->second->kind, $kinds, true));
    }

    /**
     * What an amount and a percent have in common. [$said] is not empty.
     *
     * @param  non-empty-list<Fact>  $said
     * @param  array<Fact>  $beside
     * @param  callable(Fact): bool  $isOld
     * @param  callable(int|float|string): string  $write
     * @param  list<string>  $kinds  what the second one can have heard in its place
     */
    private function numbers(BothEars $ears, array $said, array $beside, callable $isOld, callable $write, array $kinds): void
    {
        $this->isSure = true;
        foreach ($said as $fact) {
            $this->readings[] = $write($fact->value);
            foreach ($fact->also as [$kind, $also]) {
                $this->readings = [...$this->readings, ...($kind === 'number' || $kind === 'amount' ? [$write($also)] : [])];
                $this->isSure = false;
            }
            $this->isSure = $this->isSure && ! $fact->odd && ! $fact->weak && ! $fact->maybe && ! $fact->bare && $fact->withOne === null;
            foreach ($ears->doubtsAt(new Span($ears->line, $fact->start, $fact->end)) as $doubt) {
                $this->isSure = false;
                if ($doubt->second !== null && in_array($doubt->second->kind, $kinds, true)) { // also when the page has that one: he shall see both
                    $this->readings[] = $write($doubt->second->value);
                }
            }
        }
        foreach ($beside as $fact) {
            if (! $isOld($fact)) {
                $this->readings[] = $write($fact->value); // "4,500. No, wait, 4,800."
                $this->isSure = false;
            }
        }
    }

    /**
     * @param  list<Span>  $places
     * @param  list<Fact>  $free
     * @param  array<string, int|string>  $now
     */
    private function day(BothEars $ears, array $places, array $free, array $now, string $today): void
    {
        $lang = $ears->line->lang();
        $old = (string) ($now['date'] ?? '');
        $said = array_filter($places, static fn (Span $place): bool => self::factsIn($ears, [$place], [...self::DAYS, 'duration', 'number']) !== []);
        $isSure = true;
        $isInDoubt = false;
        foreach ($said as $place) {
            $isSure = $this->take($place->text(), $lang, $today, $old) && $isSure;
            foreach ($ears->doubtsAt($place) as $doubt) {
                $isSure = false;
                $before = count($this->readings);
                $this->take(self::asSecond($place, $doubt), $lang, $today, $old);
                $isInDoubt = $isInDoubt || count($this->readings) > $before;
            }
        }
        $free = array_values(array_filter($free, static fn (Fact $fact): bool => in_array($fact->kind, self::DAYS, true)));
        $this->isBeside = $this->readings === [] && self::factsIn($ears, $places, [...self::DAYS, 'duration']) === [];
        if ($this->isBeside) {
            foreach (self::together($ears, $free) as $words) {
                $this->take($words, $lang, $today, $old);
            }
            $this->readings = array_values(array_unique($this->readings));

            return;
        }
        foreach ($free as $fact) {
            $isSure = $this->take($fact->text, $lang, $today, $old, true) && $isSure;
        }
        // Where the two heard two days he sees both, also when one of them is the day of the page.
        $isTwo = $isInDoubt && count(array_unique($this->readings)) > 1;
        $days = array_values(array_filter($this->readings, static fn (string $day): bool => $isTwo || $day !== $old));
        [$this->isNow, $this->isSure] = [$this->readings !== [] && $days === [], $said !== [] && $isSure];
        $this->readings = $days;
    }

    /**
     * The words of days that stand together: "Monday the 18th" is one day, and not two.
     *
     * @param  list<Fact>  $days
     * @return list<string>
     */
    private static function together(BothEars $ears, array $days): array
    {
        $words = [];
        foreach (BothEars::sentences($ears->line) as $sentence) {
            $in = array_values(array_filter($days, static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end)));
            if ($in !== []) {
                $words[] = (new Span($ears->line, $in[0]->start, $in[count($in) - 1]->end))->text();
            }
        }

        return $words;
    }

    /**
     * Whether these words are one day that is still to come. Two readings are both taken.
     *
     * @param  string  $old  the day of the page
     * @param  bool  $isOldFine  the day of the page is no other day
     */
    private function take(string $words, string $lang, string $today, string $old, bool $isOldFine = false): bool
    {
        $when = SaidDay::when($words, $lang, $today, null);
        foreach ($when->days() as [$from, $to]) {
            if ($from === $to) {
                $this->readings[] = self::nearest($from, $words, [$old, $today]);
            }
        }
        if ($isOldFine && $old !== '') {
            return $when->kind() === 'day' && self::nearest($when->days()[0][0], $words, [$old, $today]) === $old;
        }

        return $when->kind() === 'day' && ! $when->past && ! $when->open && ! $when->expected;
    }

    /**
     * "5 January", said on that day or about that day of the page, is this one and not the one a year later.
     *
     * @param  list<string>  $days
     */
    private static function nearest(string $day, string $words, array $days): string
    {
        $isYearSaid = preg_match('/\p{Nd}{4}/u', $words) === 1;

        return array_find($days, static fn (string $one): bool => ! $isYearSaid && $one !== '' && substr($one, 4) === substr($day, 4) && (int) $day === (int) $one + 1) ?? $day;
    }

    /** The words of [$place] with what the second ear heard in the place of what the first one did. */
    private static function asSecond(Span $place, Doubt $doubt): string
    {
        [$first, $second] = [$doubt->first, $doubt->second];
        if ($first === null || $second === null || ! $place->holds($first->start, $first->end)) {
            return '';
        }

        return mb_substr($place->text(), 0, $first->start - $place->from, 'UTF-8').$second->text.mb_substr($place->text(), $first->end - $place->from, null, 'UTF-8');
    }

    /**
     * @param  list<Span>  $places
     * @param  list<Fact>  $free
     * @param  array<string, int|string>  $now
     */
    private function time(BothEars $ears, array $places, array $free, array $now): void
    {
        $said = self::factsIn($ears, $places, ['time']);
        $this->isSure = $said !== [];
        foreach ([...$said, ...array_filter($free, static fn (Fact $fact): bool => $fact->kind === 'time' && $said !== [])] as $fact) {
            [$readings, $isClear] = self::hours($fact);
            $doubts = $ears->doubtsAt(new Span($ears->line, $fact->start, $fact->end));
            foreach ($doubts as $doubt) {
                $readings = [...$readings, ...($doubt->second?->kind === 'time' ? self::hours($doubt->second)[0] : [])];
            }
            $this->readings = [...$this->readings, ...$readings];
            $this->isSure = $this->isSure && $isClear && $doubts === [] && $fact->also === [];
        }
        $times = array_filter($this->readings, static fn (string $time): bool => $time !== ($now['time'] ?? null));
        $this->isNow = $this->isSure && $times === [];
        $this->readings = array_values($times);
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
     * @param  list<Span>  $places
     * @param  list<string>  $kinds
     * @return list<Fact>
     */
    public static function factsIn(BothEars $ears, array $places, array $kinds): array
    {
        return array_values(array_filter($ears->line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && array_any($places, static fn (Span $place): bool => $place->touches($fact->start, $fact->end))));
    }

    private static function isNear(float $one, float $other, int $factor = self::FACTOR): bool
    {
        return $one > 0 && $other > 0 && max($one, $other) / min($one, $other) < $factor;
    }
}
