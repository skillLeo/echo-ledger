<?php

namespace App\Services\Madad\KeyFacts;

/**
 * Numbers that people say in one breath and that the reader takes for two, or for another one: "8 dollars and a half", "1 hundred 20",
 * "seven thirty on Tuesday", ثمن مية درهم. Nothing is read here: what stands there is never clear. The same rules in the same order as
 * services/madad-core/src/key_facts/one_breath.rs; every kind of it stands in number_forms.json.
 */
trait OneBreath
{
    /** Two numbers side by side that people say for "from ... to": 5 10, 10 15, 7 8, 10 12. */
    private static function isUsualRange(int|float $a, int|float $b): bool
    {
        return $b == $a + 1 || (Text::mod($a, 5) == 0 && Text::mod($b, 5) == 0 && self::isRange($a, $b)) || ($a == 10 && $b == 12);
    }

    /**
     * "Seven thirty" as 730: its first and its second number.
     *
     * @return array{0: int|float, 1: int|float}|null
     */
    private static function pairOf(Fact $f): ?array
    {
        $v = Text::number($f->value);
        if ($v === null || ! Text::isWhole($v) || $v < 100 || $v >= 10000) {
            return null;
        }
        $pair = array_any($f->also, static fn (array $a): bool => $a[0] === 'number' && Text::same($a[1], Text::tidy($v / 100)));

        return $pair ? [Text::floorDiv($v, 100), Text::mod($v, 100)] : null;
    }

    private function isAnd(int $n): bool
    {
        return isset($this->toks[$n]) && (($this->look($n)[0] ?? '') === 'and' || isset($this->lists($n)[0]->englishAnd[$this->word($n)]));
    }

    /** "Half" and "quarter" as the hour has them, also in other letters. */
    private function isPartOfHour(int $n): bool
    {
        return array_any(['part_of_hour_half', 'part_of_hour_quarter', 'perhaps_half'], fn (string $list): bool => $this->b->has($list, $this->word($n)));
    }

    /** An Arabic "and a half" at [$n] that belongs to what stands before it: 5 دراهم ونص. In ونص المبلغ مقدم it is the half of the amount. */
    private function partAnd(int $n): int|float|null
    {
        $k = $this->look($n);
        $paid = fn (int $n): bool => $this->joined($n) && $this->at('payment', $n) !== null;

        return $k !== null && $k[0] === 'part' && $k[2] && ! ($this->isHalfOfWhole($n) && ($paid($n + 2) || ($this->joined($n + 2) && $paid($n + 3)))) ? $k[1] : null;
    }

    /** ونص المبلغ, "half of the price": what is halved stands right behind word [$n]. */
    private function isHalfOfWhole(int $n): bool
    {
        return $this->joined($n + 1) && ($this->b->has('breath_whole', $this->word($n + 1)) || $this->word($n + 1) === 'of');
    }

    /** The number that word [$n] is, also as an English word in other letters. */
    private function anyNumber(int $n): int|float|null
    {
        $one = $this->oneNumber($n);
        if ($one !== null || ! $this->isEnglishNumber($n)) {
            return $one;
        }
        $word = $this->word($n);
        $l = array_find($this->lists($n), static fn (Words $l): bool => isset($l->value[$word]) || isset($l->englishBeside[$word]));

        return $l === null ? null : $l->value[$word] ?? $l->englishBeside[$word];
    }

    /** "And a half", "and three quarters", ونص, و نص behind a coin, a time or a percent: where its half stands. */
    private function halfBehind(int $n): ?int
    {
        if (! $this->joined($n)) {
            return null;
        }
        $part = fn (int $k): bool => in_array($this->look($k)[0] ?? '', ['half', 'quarter', 'part'], true);
        if ($part($n) && $this->look($n)[2]) {
            return $n;
        }
        $at = self::small($this->word($n + 1)) ? $n + 2 : $n + 1;
        $at += $this->oneNumber($at) == 3 ? 1 : 0;

        return $this->isAnd($n) && array_all(range($n + 1, $at), fn (int $k): bool => $this->joined($k)) && $part($at) ? $at : null;
    }

    /** A word about a price or paying stands up to four words before word [$n], in the same part of the line. */
    private function isPriceBefore(int $n): bool
    {
        for ($k = $n - 1; $k >= max(0, $n - 4) && ! $this->beginsPart($k + 1); $k--) {
            if ($this->b->has('price_before', $this->word($k))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A part of a payment was read before word [$n] in its part of the line: نص مقدم ... ونص.
     *
     * @param  list<Fact>  $facts
     */
    private function hasPaidPart(array $facts, int $n): bool
    {
        $from = $n;
        while ($from > 0 && ! $this->beginsPart($from)) {
            $from--;
        }

        return array_any($facts, function (Fact $f) use ($from, $n): bool {
            $k = $f->kind === 'percent' ? $this->tokenAt($f->start) : null;

            return $k !== null && $k >= $from && $k < $n && ($this->at('payment_part', $k) !== null || $this->at('payment_part', $k, $this->lang === 'ar') !== null);
        });
    }

    /** The first half of a payment may end at word [$k]: "cash", "today", "the booking". Not at متر: a metre and a half. */
    private function endsAPayment(int $k): bool
    {
        return $this->b->has('breath_paid_with', $this->word($k)) || str_starts_with($this->word($k), 'ال');
    }

    /** @param  list<Fact>  $facts */
    private function oneBreath(array $facts): void
    {
        // the fact over each word, and the words of each fact
        $over = $spans = $odd = [];
        foreach ($facts as $n => $f) {
            $words = $this->wordsOf($f);
            foreach ($words as $k) {
                $over[$k] = $n;
            }
            $spans[$n] = $words === [] ? null : [$words[0], $words[count($words) - 1]];
        }
        foreach ($facts as $n => $f) {
            if ($spans[$n] !== null) {
                array_push($odd, ...$this->breathOfFact($facts, $over, $n, $f, ...$spans[$n]));
            }
        }
        for ($k = 1; $k < $this->n; $k++) {
            foreach ($this->breathOfWord($facts, $over, $k) as $word) {
                $odd[] = $over[$word] ?? null;
            }
        }
        foreach ($odd as $n) {
            if ($n !== null) {
                $facts[$n]->odd = true;
            }
        }
    }

    /**
     * What stands right behind or before a fact and makes another number of it: the facts that are never clear.
     *
     * @param  list<Fact>  $facts
     * @param  array<int, int>  $over
     * @return list<int|null>
     */
    private function breathOfFact(array $facts, array $over, int $n, Fact $f, int $from, int $to): array
    {
        $odd = [];
        $v = Text::number($f->value) ?? 0;
        $counts = in_array($f->kind, self::COUNTED, true);
        $unit = in_array($f->kind, ['amount', 'duration'], true);
        // eight dollars and a half, two hours and a half, 3 دراهم و نص, ثلاثة بالمية ونص; not "8 dollars and half an hour"
        // "five percent and a half off": no half of the price
        $k = $unit || $f->kind === 'percent' ? $this->halfBehind($to + 1) : null;
        if ($k !== null && (! isset($over[$k]) || ($f->kind === 'percent' && $facts[$over[$k]]->kind === 'percent' && ! $this->isHalfOfWhole($k)))) {
            array_push($odd, $n, $over[$k] ?? null);
        }
        // المدة شهر ونص السعر مية is a month and a half, or one month and half of the price; 5,000 درهم ونصف المبلغ مقدم only the second
        $andHalf = fn (int $k): bool => ($this->look($k)[0] ?? '') === 'part' && $this->look($k)[2];
        $andPart = fn (int $k): bool => $andHalf($k) && $this->isHalfOfWhole($k);
        if ($counts && $to > $from && $andPart($to)) {
            $odd[] = $n;
        } elseif ($unit && $this->joined($to + 1) && $andPart($to + 1) && ! ($f->kind === 'amount' && $v >= 100 && ($f->size ?? 1) <= 1)) {
            array_push($odd, $n, $over[$to + 1] ?? null);
        }
        // two and three quarters dollars
        if ($counts && $v > 0 && $v < 1 && $from > 1 && $this->joined($from) && $this->isAnd($from - 1) && $this->joined($from - 1)
            && (Text::startsWithDigit($this->word($from - 2)) || ! in_array($this->look($from - 2)[0] ?? 'and', ['and', 'small'], true))) {
            array_push($odd, $n, $over[$from - 2] ?? null);
        }
        // the next number, right behind this one or behind an "and"
        $next = $this->joined($to + 1) && $this->isAnd($to + 1) ? $to + 2 : $to + 1;
        $m = $over[$next] ?? null;
        $g = $m !== null && $this->joined($next) && $this->tokenAt($facts[$m]->start) === $next ? $facts[$m] : null;
        $andBehind = $next === $to + 2 || ($this->look($next)[2] ?? false);
        if ($g !== null && in_array($g->kind, self::COUNTED, true)) {
            $y = Text::number($g->value) ?? 0;
            $last = $this->tokenAt($g->end - 1) ?? $next;
            // 1 hundred 20 dollars, 3 سو 50, 5 مية و50
            $hundred = $f->kind === 'number' && Text::startsWithDigit($this->word($from)) && ($this->look($to)[0] ?? '') === 'hundred';
            $rest = $y / ($g->size ?? 1);
            if ($hundred && $rest >= 1 && $rest < 100) {
                array_push($odd, $n, $m);
            }
            // five dollars fifty, خمسة دراهم وخمسين; not "5 dollars, 20 boxes"
            $small = Text::isWhole($v) && $v < ($this->lang === 'en' ? 1000 : 100) && Text::isWhole($y) && $y >= 10 && $y < 100;
            // ألف درهم وخمسمية is 1,500, or two prices
            $hundreds = $this->lang === 'ar' && $andBehind && $v >= 1000 && Text::mod($v, 1000) == 0 && $y >= 100 && $y < 1000 && Text::mod($y, 100) == 0;
            $alone = $f->kind === 'amount' && $g->kind === 'number' && ! $this->thingAfter($last) && ! $g->weak;
            if ($alone && ($small || ($hundreds && ! $this->isKnownThing($last + 1)))) {
                array_push($odd, $n, $m);
            }
            // one fifteen, 7 30, تین پندرہ: an hour and its minutes. "10 15" alone is a range as well
            $hour = $f->kind === 'time' || ($f->kind === 'number' && $from === $to) ? $this->oneNumber($to) : null;
            if ($hour !== null && $hour >= 1 && $hour <= 12 && $next === $to + 1 && ! $andBehind && $this->isHourAndMinutes($hour, $to, $next, $g, $last)) {
                array_push($odd, $n, $m);
            }
        }
        // the same behind a "one" that is no fact
        $one = $from > 0 && ! isset($over[$from - 1]) && $this->joined($from) ? $this->oneNumber($from - 1) : null;
        if ($one !== null && $one >= 1 && $one <= 12 && ! ($this->look($from)[2] ?? false) && $this->isHourAndMinutes($one, $from - 1, $from, $f, $to)) {
            $odd[] = $n;
        }
        $pair = self::pairOf($f);
        if ($pair !== null) {
            [$a, $rest] = $pair;
            // "five ten days" are five to ten; "seven thirty" is half past seven or 730, "the price is seven thirty" 730
            // "twenty five fifty dollars" is 2,550
            $range = (in_array($f->kind, ['duration', 'percent'], true) && $a < $rest) || (self::isUsualRange($a, $rest) && $rest - $a <= 10);
            $time = $f->kind === 'number' && $a >= 1 && $a <= 12 && $rest < 60 && ! $this->thingAfter($to) && ! $this->isPriceBefore($from) && $this->at('per', $to + 1) === null;
            if ($range || $time || $this->at('clock_after', $to + 1) !== null) {
                $odd[] = $n;
            }
        }
        // "come at 7.15 please" is an hour, "the euro is at 4.10" none
        if ($f->kind === 'number' && $from === $to && $this->word($from - 1) === 'at' && ! $this->isRate($from - 1) && ($this->hourWithDot($from) ?? $v) != $v) {
            $odd[] = $n;
        }
        // half pass 6 people
        $past = fn (int $k): bool => $this->b->has('part_of_hour_past', $this->word($k)) || $this->b->has('perhaps_past', $this->word($k));
        if ($counts && $from > 1 && $this->joined($from) && $this->joined($from - 1) && $past($from - 1) && $this->isPartOfHour($from - 2)) {
            $odd[] = $n;
        }
        // ثمن مية درهم is 800, or a price of 100
        if ($counts && $from > 0 && $this->joined($from) && $this->b->has('breath_eight', $this->word($from - 1))
            && (in_array($this->look($from)[0] ?? '', ['hundred', 'scale'], true) || $andHalf($from))) {
            $odd[] = $n;
        }
        // الواحد والعشرين من يناير: the 21st, and not the 20th
        if ($f->kind === 'date' && $from > 0 && $this->joined($from) && str_starts_with($this->word($from), 'و') && $this->b->has('breath_the_one', $this->word($from - 1))) {
            $odd[] = $n;
        }
        // تسع عشر أيام: nine or ten
        if ($this->lang === 'ar' && $to > $from + 1 && $this->b->has('breath_few', $this->word($to)) && in_array($this->word($to - 1), ['عشر', 'عشره'], true)) {
            $odd[] = $n;
        }
        // ون هندرد ون درهم, ون ہنڈرڈ اینڈ ون روپے: the "one" behind the hundred was not read
        $unread = fn (int $k): bool => $this->joined($k) && ! isset($over[$k]) && $this->anyNumber($k) !== null;
        if ($f->kind === 'number' && $unread($next) && $this->isEnglishNumber($next) && $this->at('currency', $next + 1) !== null) {
            $odd[] = $n;
        }
        // panch tees par: half past five, and "tees" is a word of many meanings
        if ($f->kind === 'number' && $from === $to && $v >= 1 && $v <= 12 && $unread($to + 1) && in_array($this->anyNumber($to + 1), [15, 30, 45]) && ! $this->thingAfter($to + 1)) {
            $odd[] = $n;
        }
        // "one five dollars" is said digit by digit; "this one five dollars" is not
        $one = $from > 0 && $this->joined($from) && $this->toks[$from - 1]->latin && $unread($from - 1) && $this->anyNumber($from - 1) == 1 && ! $this->namesAThing($from - 1);
        if ($one && in_array($f->kind, ['amount', 'percent'], true) && $v >= 1 && $v < 10 && $this->toks[$from]->latin) {
            $odd[] = $n;
        }
        // الساعة ten past three; not "from ten to eleven"
        $past = $this->word($to + 1);
        $ofHour = $this->b->has('part_of_hour_past', $past) || (($this->b->has('past', $past) || $this->b->has('to', $past)) && ! $this->b->has('range_from', $this->word($from - 1)));
        if ($f->kind === 'time' && $this->joined($to + 1) && $this->toks[$to + 1]->latin && $ofHour && Text::mod($this->oneNumber($to) ?? 1, 5) == 0 && $this->joined($to + 2)) {
            $hour = $this->oneNumber($to + 2);
            if ($hour !== null && $hour >= 1 && $hour <= 12) {
                array_push($odd, $n, $over[$to + 2] ?? null);
            }
        }
        // 5½ dollars, 5 1/2 dollars
        $sign = $counts && preg_match('/^[½¼¾⅓⅔]/u', Text::strip($this->slice($f->end, $f->end + 3))) === 1;
        $slash = $counts && $this->joined($to + 1) && (in_array($this->word($to + 1), ['1/2', '1/4', '3/4', '1/3', '2/3'], true)
            || (in_array($this->word($to + 1), ['1', '3'], true) && isset($this->toks[$to + 2]) && $this->toks[$to + 2]->gap === '/' && in_array($this->word($to + 2), ['2', '3', '4'], true)));
        if ($sign || $slash) {
            array_push($odd, $n, ...($slash ? [$over[$to + 1] ?? null, $over[$to + 2] ?? null] : []));
        }
        // 5,000 درهم ونص مقدم, نص بعد شهر ونص عند التسليم: the half belongs to the coin or the month, or it is the half that is paid then
        if ($andHalf($to) && $this->at('payment', $to + 1) !== null && (($f->kind === 'amount' && $v >= 100) || ($f->kind === 'duration' && $this->hasPaidPart($facts, $from)))) {
            $odd[] = $n;
        }

        return $odd;
    }

    /**
     * Words that no number holds, and that make another one of the two beside them: the words whose facts are never clear.
     *
     * @param  list<Fact>  $facts
     * @param  array<int, int>  $over
     * @return list<int>
     */
    private function breathOfWord(array $facts, array $over, int $k): array
    {
        $isKind = static fn (int $k, array $kinds): bool => isset($over[$k]) && in_array($facts[$over[$k]]->kind, $kinds, true);
        if (! $this->joined($k) || $isKind($k, ['code'])) {
            return [];
        }
        $odd = [];
        $word = $this->word($k);
        // ثلاثة دراهم إلا ربع, ساعة إلا ربع, مليون إلا ربع: a quarter less, and no "not"
        $counted = [...self::COUNTED, 'time'];
        if (($this->look($k)[0] ?? '') === 'less' && ! $isKind($k, $counted) && $this->joined($k + 1)) {
            $part = ($this->look($k + 1)[0] ?? '') === 'part';
            if (($part && ($isKind($k - 1, $counted) || $this->unitAt($k - 1))) || ($isKind($k - 1, $counted) && $this->oneNumber($k + 1) !== null)) {
                array_push($odd, $k - 1, $k, $k + 1);
            }
        }
        // من ثمان لست: to six
        if ($this->b->has('breath_to_six', $word) && $isKind($k, ['not']) && ($isKind($k - 1, ['number', 'time']) || $this->oneNumber($k - 1) !== null)) {
            array_push($odd, $k - 1, $k);
        }
        // two oh five; ثلاث أو أربع is "three or four"
        $digit = function (int $k, int $high): bool {
            $v = $this->toks[$k]->latin || $this->isEnglishNumber($k) ? $this->anyNumber($k) : null;

            return $v !== null && $v >= 1 && $v <= $high;
        };
        if ($this->b->has('breath_oh', $word) && ! isset($over[$k]) && $this->joined($k + 1) && $digit($k - 1, 12) && $digit($k + 1, 9)) {
            array_push($odd, $k - 1, $k + 1);
        }
        // کوارٹر ٹو ٹین is "quarter to ten" and no 210, تن تو فيفتين "ten to fifteen" and no 215
        // In Urdu تو is also "then": پانچ تو دس
        $small = fn (int $k): bool => ($this->anyNumber($k) ?? 100) < 100;
        if (! $this->toks[$k]->latin && $this->b->has('perhaps_to', $word) && $this->joined($k + 1) && $small($k + 1)
            && ($this->b->has('part_of_hour_quarter', $this->word($k - 1)) || ($small($k - 1) && ($word !== 'تو' || $this->lang !== 'ur' || $this->isEnglishNumber($k - 1))))) {
            array_push($odd, $k - 1, $k, $k + 1);
        }
        // ون تو ثري فور: said digit by digit in other letters, and only some of it was read
        $said = fn (int $k): bool => $this->b->has('breath_zero', $this->word($k)) || ($this->isEnglishNumber($k) && ($this->anyNumber($k) ?? 10) < 10);
        if ($this->joined($k + 1) && $said($k) && $said($k - 1) && $said($k + 1)) {
            array_push($odd, $k - 1, $k, $k + 1);
        }

        return $odd;
    }

    /** What is counted or paid for stands at word [$n]: خمسة آلاف ريال وخمسمية توصيل are two prices. */
    private function isKnownThing(int $n): bool
    {
        return $this->joined($n) && ! $this->endsPart($n) && ! $this->b->has('whole_price', $this->word($n)) && mb_strlen($this->word($n)) > 3;
    }

    /**
     * [$h] at the first of two words, and the number [$g] from the second one to [$last]: seven thirty, 7 30, سات تیس. Not what is counted ("5 20
     * boxes"), and a usual range ("5 10", "ten fifteen") only behind a word that says an hour, or alone in English.
     */
    private function isHourAndMinutes(int|float $h, int $at, int $next, Fact $g, int $last): bool
    {
        $m = $g->kind === 'number' ? Text::number($g->value) : null;
        $row = $at > 0 && $this->joined($at) && $this->oneNumber($at - 1) !== null;
        if ($m === null || ! Text::isWhole($m) || $m < 10 || $m >= 60 || Text::mod($m, 5) != 0 || $row || $this->thingAfter($last) || $this->footLong($next)) {
            return false;
        }

        return ! self::isUsualRange($h, $m) || ($this->toks[$next]->latin && ! Text::startsWithDigit($this->word($next)))
            || array_any([1, 2, 3], fn (int $n): bool => $at >= $n && ($this->b->has('time_near', $this->word($at - $n)) || $this->at('clock_before', $at - $n) !== null));
    }
}
