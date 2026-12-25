<?php

namespace App\Services\Madad\KeyFacts;

/**
 * Two readings of one place that sound alike: 7,000 and 9,000, fifteen and fifty, Tuesday and Thursday. 7,000 and 12,000 do
 * not, and neither do 9,000 and 9,500: there a word is missing. Two names always do. For a language without a list of its
 * own everything may.
 */
final class SoundAlike
{
    /** @param  list<list<int|float>>  $pairs  the numbers of the language that sound alike */
    private function __construct(private readonly array $pairs, private readonly string $lang) {}

    public static function are(Fact $a, Fact $b, string $lang): bool
    {
        $lang = Book::language($lang);
        $pairs = Lists::all()->alike($lang);

        return $pairs === null || (new self($pairs, $lang))->facts($a, $b);
    }

    private function facts(Fact $a, Fact $b): bool
    {
        [$x, $y] = [Text::str($a->value), Text::str($b->value)];
        $kind = $a->kind === $b->kind ? $a->kind : '';
        if ($a->kind === 'name' || $b->kind === 'name') {
            return true;
        }
        if ($x === $y) {
            return false; // riyals and dirhams, am and pm, 15 and 15%
        }
        [$v, $w] = [Text::number($a->value), Text::number($b->value)];

        return match ($kind) {
            'weekday', 'month' => Lists::all()->namesAlike($kind, $this->lang, $x, $y),
            'date' => $this->dates(explode('-', $x), explode('-', $y)),
            'code' => $this->codes($x, $y),
            'time' => $v !== null && $w !== null && $this->near(self::hour($v), self::hour($w)) && $this->near(Text::mod($v, 60), Text::mod($w, 60)),
            default => $v !== null && $w !== null && $this->near($v, $w),
        };
    }

    private static function hour(int|float $minutes): int|float
    {
        return Text::mod(floor($minutes / 60) + 11, 12) + 1;
    }

    /**
     * @param  list<string>  $x  the day, the month and the year
     * @param  list<string>  $y
     */
    private function dates(array $x, array $y): bool
    {
        $month = ! isset($x[1], $y[1]) || $x[1] === $y[1] || Lists::all()->namesAlike('month', $this->lang, $x[1], $y[1]);

        return $month && is_numeric($x[0]) && is_numeric($y[0]) && $this->near((float) $x[0], (float) $y[0]);
    }

    /** Digit for digit. */
    private function codes(string $x, string $y): bool
    {
        [$x, $y] = [mb_str_split($x), mb_str_split($y)];

        return count($x) === count($y) && array_all($x, fn (string $c, int $n): bool => $c === $y[$n]
            || (ctype_digit($c) && ctype_digit($y[$n]) && $this->pair((int) $c, (int) $y[$n])));
    }

    private function pair(int|float $x, int|float $y): bool
    {
        $has = static fn (array $pair, int|float $v): bool => array_any($pair, static fn (int|float $p): bool => $p == $v);

        return array_any($this->pairs, static fn (array $pair): bool => $has($pair, $x) && $has($pair, $y));
    }

    private function near(int|float $x, int|float $y): bool
    {
        return $x == $y || $this->numbers(abs($x), abs($y));
    }

    /** Two different numbers whose words sound alike, each at its place: thousands beside thousands, tens beside tens. */
    private function numbers(int|float $x, int|float $y): bool
    {
        if ($this->pair($x, $y)) {
            return true;
        }
        $again = fn (int|float $x, int|float $y): bool => $x == $y || ($x > 0 && $y > 0 && $this->numbers($x, $y));
        $urdu = str_starts_with($this->lang, 'ur');
        $scale = static fn (int|float $v): ?float => array_find($urdu ? [1e9, 1e7, 1e5, 1e3, 1e2] : [1e9, 1e6, 1e3, 1e2], static fn (float $s): bool => $v >= $s);
        [$s, $t] = [$scale($x), $scale($y)];
        if ($s !== null && $t !== null) {
            if ($s !== $t) { // five lakh and five crore, one million and one billion
                return $x / $s == $y / $t && $this->pair($s, $t);
            }
            [$many, $more] = [floor($x / $s), floor($y / $s)];

            return $this->pair($x / $s, $y / $s) // ڈیڑھ لاکھ, ڈھائی لاکھ
                || ($again(Text::mod($x, $s), Text::mod($y, $s)) && ($again($many, $more) || $this->pair($many * $s, $more * $s)));
        }
        if ($s !== null || $t !== null || $urdu || $x <= 20 || $y <= 20 || ! Text::isWhole($x) || ! Text::isWhole($y)) {
            return false;
        }
        [$i, $j] = [Text::mod($x, 10), Text::mod($y, 10)];
        $alike = fn (int|float $x, int|float $y): bool => $x == $y || ($x > 0 && $y > 0 && $this->pair($x, $y)); // the tens of 50 are 50 again

        return $alike($i, $j) && $alike($x - $i, $y - $j);
    }
}
