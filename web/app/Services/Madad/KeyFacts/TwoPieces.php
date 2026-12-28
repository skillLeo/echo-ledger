<?php

namespace App\Services\Madad\KeyFacts;

/**
 * A number that an engine wrote in two pieces: "1000 و200 درهم" is 1,200, or two prices. After the call both pieces are never clear, as somebody has to
 * say something about them during the call. The same rules in the same order as `pieces` in services/madad-core/src/key_facts.rs; which number the two
 * make together is only of use while the other ear is compared, so it is not kept here.
 */
trait TwoPieces
{
    /**
     * @param  list<Fact>  $facts
     * @param  list<Fact>  $weak
     */
    private function twoPieces(array $facts, array $weak): void
    {
        foreach ($facts as $n => $b) {
            // the first one may be a weak word: واحد ثلاثين ألف
            $before = $n > 0 ? $facts[$n - 1] : null;
            foreach ($weak as $w) {
                $before = $w->start < $b->start && ($before === null || $w->start >= $before->start) ? $w : $before;
            }
            if ($before !== null && $this->isAskedAsOne($before, $b)) {
                $before->odd = $b->odd = true;
            }
        }
    }

    private function isAskedAsOne(Fact $a, Fact $b): bool
    {
        [$last, $first, $end] = [$this->tokenAt($a->end - 1), $this->tokenAt($b->start), $this->tokenAt($b->end - 1)];
        $counts = static fn (Fact $f): bool => in_array($f->kind, ['number', 'amount', 'percent'], true);
        if (! $counts($a) || ! $counts($b) || $last === null || $first === null || $end === null || $first <= $last) {
            return false;
        }

        return $this->isLikeARange($a, $b, $last, $first, $end) ?? $this->isOnesApart($a, $b, $last, $first) ?? $this->isTwoOrOne($a, $b, $last, $first, $end);
    }

    private function gapAt(int $n): string
    {
        return isset($this->toks[$n]) ? Text::strip($this->toks[$n]->gap) : '';
    }

    /**
     * The thousand of a number that begins with word [$n]: 1,000 in "7,000", and in "7 thousand" the word behind it. Its second value says whether
     * the digits hold it.
     *
     * @return array{0: int|float, 1: bool}
     */
    private function thousandOf(int $n, int|float $v): array
    {
        $digits = array_find([1_000_000_000, 1_000_000, 1000], static fn (int $s): bool => $v >= $s);
        if ($digits !== null) {
            return [$digits, true];
        }
        $k = $this->joined($n + 1) ? $this->look($n + 1) : null;
        if ($k !== null) {
            return $k[0] === 'scale' ? [$k[1], false] : [1, true];
        }

        return $this->word($n + 1) === 'k' ? [1000, false] : [1, true];
    }

    /**
     * "9 to 7,000" and "9-7 thousand" are 97,000, and "60 6,000" is 66,000. "6 to 7,000" may be 67,000 as well, but people say it as a range: during the
     * call it is a question, and after the call a price in a range is agreed by nobody (Refusal::Range).
     */
    private function isLikeARange(Fact $a, Fact $b, int $last, int $first, int $end): ?bool
    {
        $gap = $this->gapAt($first);
        $to = $first === $last + 2 && $this->word($last + 1) === 'to' && $this->lang !== 'ur-Latn' && $this->joined($last + 1) && $this->joined($first);
        $hyphen = $this->lang === 'en' && $first === $last + 1 && ($gap === '-' || $gap === '–');
        $space = $this->lang === 'en' && $first === $last + 1 && $gap === '';
        $begin = $this->tokenAt($a->start);
        // one word, or a coin and one word: "$9"
        $isOne = $begin !== null && ($begin === $last || $begin + ($this->at('currency', $begin)[1] ?? 0) === $last);
        if ((! $to && ! $hyphen && ! $space) || ! $isOne || $this->b->has('range_from', $this->word($begin - 1)) || $this->b->has('range_from', $this->word($begin - 2))) {
            return null;
        }
        [$x, $y] = [$this->oneNumber($last), $this->oneNumber($first)];
        if ($x === null || $y === null) {
            return null;
        }
        [$size, $inDigits] = $this->thousandOf($first, $y);
        $ones = $inDigits ? floor($y / $size) : $y;
        $own = $x >= 1000 && $inDigits ? $x / $size : $x;
        $value = Text::number($b->value);
        if ($value === null || $value < $ones * $size || $value >= ($ones + 1) * $size || $ones < 1 || $ones >= 10 || ($size == 1 && $b->kind === 'number' && ! $this->thingAfter($end))) {
            return null;
        }
        $tens = $own >= 20 && $own <= 90 && Text::mod($own, 10) == 0;
        $notes = $b->kind === 'amount' && $this->thingAfter($end); // "20 5,000 rupee notes"
        if ($tens && $x == $own && ($hyphen || $space) && ! $notes) {
            return true;
        }
        if ($own < 2 || $own >= 10 || ! Text::isWhole($own) || $space) {
            return null;
        }

        if ($own >= $ones) {
            return true;
        }

        return $size > 1 && ! in_array($own, [2, 3, 5]) ? false : null;
    }

    /** "8، و60,000" and "8 40,000" are 68,000 and 48,000 in Arabic, and "35. ألف" is 35,000: a comma, a full stop or a lost و inside of one number. */
    private function isOnesApart(Fact $a, Fact $b, int $last, int $first): ?bool
    {
        if ($this->lang !== 'ar' || $a->start !== $this->toks[$last]->start || $this->hasOwnNumber($last)) {
            return null;
        }
        $cut = fn (int $n): bool => in_array($this->gapAt($n), [',', '،', '.'], true);
        [$x, $k, $value] = [$this->oneNumber($last), $this->look($first), Text::number($b->value)];
        if ($x === null || $k === null || $value === null) {
            return null;
        }
        $and = $first === $last + 2 && ($this->look($last + 1)[0] ?? '') === 'and';
        if ($k[0] === 'scale' && ! $k[2] && $b->bare && $first === $last + 1 && $cut($first) && $x >= 2 && $x < 1000) {
            return true;
        }
        // not behind بـ, which is "on" as well
        $behindPrice = $last > 0 && mb_strlen($this->word($last - 1), 'UTF-8') > 2 && $this->b->has('price_before', $this->word($last - 1));
        $isPrice = $and && $behindPrice && $this->gapAt($last + 1) === '' && $this->gapAt($last) === '';
        $isApart = $and ? ($cut($last + 1) || $isPrice) && $this->gapAt($first) === ''
            : $first === $last + 1 && ($k[2] ? $cut($first) : $this->gapAt($first) === '');
        $y = $isApart && $x >= 1 && $x < 10 ? $this->oneNumber($first) : null;
        if ($y === null) {
            return null;
        }
        [$size, $inDigits] = $this->thousandOf($first, $y);
        $tens = $inDigits ? floor($y / $size) : $y;
        $isTens = $tens >= 20 && $tens <= 90 && Text::mod($tens, 10) == 0;
        if (! $isTens || $value < $tens * $size || $value >= ($tens + 1) * $size || ($size == 1 && $b->kind === 'number')) {
            return null;
        }

        return ! $isPrice;
    }

    /** The word before this number has a number of its own: room 5, package 8, the 3rd of a month, 7 o'clock. */
    private function hasOwnNumber(int $n): bool
    {
        if ($n < 1 || ! $this->joined($n)) {
            return false;
        }
        $word = $this->word($n - 1);
        $named = fn (string $word): bool => $this->b->has('own_number', $word);
        $when = fn (int $k): bool => $n >= $k && array_any(['weekday', 'month', 'day', 'prayer', 'am', 'pm', 'night'], fn (string $list): bool => ($this->at($list, $n - $k)[1] ?? 0) === $k);

        return $named($word) || array_any(Text::arabicPrefixes($word), static fn (array $cut): bool => $named($cut[1]))
            || $this->at('clock_before', $n - 1) !== null || isset(Lists::all()->between[$word]) || array_any([1, 2, 3], $when);
    }

    /** "200 and 50 dirhams", "7,000, 200 rupees". Not between two ends. */
    private function isTwoOrOne(Fact $a, Fact $b, int $last, int $first, int $end): bool
    {
        $digits = function (int $n): int|float|null {
            $word = $this->word($n);
            $v = Text::startsWithDigit($word) && ! str_starts_with($word, '0') ? self::readDigits($word)[0] ?? null : null;

            return $v !== null && Text::isWhole($v) ? $v : null;
        };
        // ميتين و50,000: Arabic has a word for two hundred
        $k = $this->lang === 'ar' ? $this->look($last) : null;
        $x = $digits($last) ?? (in_array($k[0] ?? '', ['hundred', 'hundreds'], true) ? $k[1] : null);
        [$y, $value] = [$digits($first), Text::number($b->value)];
        if ($x === null || $y === null || $y == 0 || $value === null || $a->kind !== 'number' || Text::number($a->value) != $x || $a->start !== $this->toks[$last]->start) {
            return false;
        }
        $times = $value / $y; // 200 and 50 thousand
        $hundreds = Text::mod($x, 100) == 0;
        // Everybody says "and" inside "two hundred and fifty", only Arabic also inside "two thousand and five hundred".
        if ((Text::mod($x, 1000) == 0 && $y < 1000 && $times == 1) || ($hundreds && $y < 100 && ($times == 1 || ($x < 1000 && $times >= 1000)))) {
            $usual = $y < 100 || $this->lang === 'ar';
        } elseif ($hundreds && $x < 1000 && Text::mod($y, 1000) == 0 && $y < 100_000 && $times == 1) {
            $usual = $y >= 10_000; // "500 and 2,000 dirhams" are two prices more often than 502,000
        } else {
            return false;
        }
        $coin = $this->hasLateCoin($b, $end);
        $and = $first === $last + 2 && ($this->look($last + 1)[0] ?? '') === 'and';
        $behind = $end + ($coin ? 2 : 1);
        $between = fn (int $n): bool => isset(Lists::all()->between[$this->word($n)]);
        if ((! $and && $first !== $last + 1) || ($last > 0 && $between($last - 1)) || $between($behind) || $between($behind + 1) || ($b->kind !== 'amount' && ! $coin)) {
            return false;
        }
        // Urdu has no "and" inside a number.
        if ($and && $usual && $this->gapAt($last + 1) === '' && $this->gapAt($first) === '' && ($this->lang !== 'ur' || $this->toks[$last + 1]->latin)) {
            return true;
        }
        $gap = $this->gapAt($first);
        $ends = $this->endsPart($behind) || ($gap !== '.' && ($this->at('per', $behind) !== null || $this->b->has('whole_price', $this->word($behind)) || $this->b->has('limit_clause', $this->word($behind))));
        $listed = $last > 0 && $digits($last - 1) !== null && $this->gapAt($last) !== '';

        return $first === $last + 1 && ($gap === '' || ($x >= 1000 && in_array($gap, [',', '،', '.'], true))) && ! $listed && $ends;
    }

    /** "500 reels": a round number before a word that engines write for a coin. */
    private function hasLateCoin(Fact $f, int $end): bool
    {
        $words = $this->b->lateMoney['words'];
        if ($f->kind === 'amount') {
            return isset($words[$this->word($end)]) && $words[$this->word($end)] === $f->unit;
        }
        [$from, $by] = $this->b->lateMoney['round'];
        $v = Text::number($f->value) ?? 0;
        $then = $this->b->lateMoney['only_before'][$this->word($end + 1)] ?? null;

        return $f->kind === 'number' && $v >= $from && Text::mod($v, $by) == 0 && isset($words[$this->word($end + 1)]) && $this->joined($end + 1)
            && ($then === null || ! isset($this->toks[$end + 2]) || ! $this->joined($end + 2) || isset($then[$this->word($end + 2)]));
    }
}
