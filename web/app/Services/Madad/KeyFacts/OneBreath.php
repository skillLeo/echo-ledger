<?php

namespace App\Services\Madad\KeyFacts;

/**
 * Numbers that people say in one breath and that the reader takes for two, or for another one: "8 dollars and a half", "1 hundred 20",
 * "seven thirty on Tuesday", ثمن مية درهم. Nothing is read here: what stands there is never clear. The same rules in the same order as
 * services/madad-core/src/key_facts/one_breath.rs; every kind of it stands in number_forms.json.
 */
trait OneBreath
{
    /** The first of the twenties, the thirties and so on that is no number word and no ordinal alone: الإحدى والعشرين, الأولى والعشرين. */
    private const FIRST_OF_TENS = ['احدي', 'اولي'];

    /** The word "day" in front of the number of a day: "5000 day 25". */
    private const A_DAY = ['يوم', 'day', 'days', 'دن', 'din'];

    /** A number before the word "day" is a price behind one of these, and a length of time behind the other ones; the last ones only right before the number. */
    private const PAYS = ['دفع', 'سعر', 'مبلغ', 'قسط', 'عطيك', 'نحول', 'احول', 'تحويل', 'سدد', 'قيمت', 'رقم', 'اداييگي', 'pay', 'paid', 'price', 'cost', 'transfer', 'instal'];

    private const LASTS = ['ايام', 'تنفيذ', 'مده', 'فتره', 'مهله', 'ضمان', 'ضمانت', 'مدت', 'وارنٹي', 'گارنٹي', 'period', 'duration', 'warranty', 'guarantee'];

    private const LASTS_BESIDE = ['عن', 'علي', 'في', 'كل', 'خلال', 'بعد', 'قبل', 'باقي', 'for', 'in', 'after', 'within', 'every', 'each'];

    /** Small words between في اليوم and its number: حوالي 80. */
    private const ABOUT = ['حوالي', 'تقريبا', 'بحدود', 'حدود', 'نحو', 'قرابه', 'من', 'ب', 'بس'];

    /** The coins that people write in front of a price. */
    private const CODES = ['sar', 'aed', 'usd', 'eur', 'gbp', 'pkr', 'qar', 'kwd', 'bhd', 'omr', 'inr', 'rs'];

    /** "Of them" behind the small number: 1000 يوم 20 منها إجازة. */
    private const OF_THEM = ['منها', 'منهم', 'منه', 'of'];

    /** Words in front of a price that say nothing about it. */
    private const WELL = ['طيب', 'تمام', 'نعم', 'ايوه', 'اوكي', 'خلاص', 'يعني', 'و', 'هان', 'جي', 'اچها', 'ok', 'okay', 'yes', 'so', 'and'];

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

    /** Nothing stands at word [$n], or a comma or a stop before it. What was said before is closed there. */
    private function lineEnds(int $n): bool
    {
        return ! isset($this->toks[$n]) || preg_match('/[.,;:!?،؛؟۔…]/u', $this->toks[$n]->gap) === 1;
    }

    /**
     * Behind "a month and a quarter" stands at word [$n] nothing, a stop, or a word of a short list, and no word about paying. Then the quarter
     * is the month's. Before every other word nobody knows whose it is: "a month and a quarter deposit", بدرهم وربع مليون.
     */
    private function partEnds(int $n): bool
    {
        if ($this->lineEnds($n)) {
            return true;
        }
        if (! $this->joined($n) || ! $this->b->has('breath_behind_part', $this->word($n))) {
            return false;
        }
        for ($k = $n; $k < $n + 4 && $this->joined($k); $k++) {
            if ($this->at('payment', $k) !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The word behind "a dollar and a quarter" has the quarter for sure: "of the rest", "million", "pound", "percent". Before another word the
     * one and a quarter stays, and asks: without it nothing of the price would be left.
     */
    private function ownsThePart(int $n): bool
    {
        return $this->word($n) === 'of' || in_array($this->look($n)[0] ?? '', ['hundred', 'scale'], true)
            || array_any(['percent', 'currency', 'duration'], fn (string $table): bool => $this->at($table, $n) !== null);
    }

    /** Where the unit of a fact stands before the part at its end [$to]: درهم ونص, "a month and three quarters". Null in "one and a half". */
    private function isPartOfUnit(int $from, int $to): bool
    {
        $k = $to - 1;
        if (! ($this->look($to)[2] ?? false)) {
            while ($k > $from && (self::small($this->word($k)) || $this->isAnd($k) || $this->oneNumber($k) == 3)) {
                $k--;
            }
        }

        return in_array($this->look($to)[0] ?? '', ['half', 'quarter', 'part'], true) && $k >= $from && $this->look($k) === null;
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

    /** What is counted stands right behind word [$n]: "7 30 boxes", and not "seven thirty works for me". */
    private function countedAfter(int $n): bool
    {
        return $this->thingAfter($n) && ! $this->b->has('breath_verb', $this->word($n + 1));
    }

    /** "at nineteen thirty": word [$n] begins an hour of the day. */
    private function isHourOfDay(int $n): bool
    {
        return $n > 0 && $this->joined($n) && $this->b->has('breath_hour_behind', $this->word($n - 1));
    }

    /** "Half", "a third", وثلث as a part of a payment. */
    private function isPaidPart(int $n): bool
    {
        return $this->at('payment_part', $n) !== null || $this->at('payment_part', $n, $this->lang === 'ar') !== null;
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

            return $k !== null && $k >= $from && $k < $n && $this->isPaidPart($k);
        });
    }

    /** The first half of a payment may end at word [$k]: "cash", "today", "the booking". Not at متر: a metre and a half. */
    private function endsAPayment(int $k): bool
    {
        return $this->b->has('breath_paid_with', $this->word($k));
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
        $this->hoursWithAPart($facts, $spans);
        foreach ($facts as $n => $f) {
            if ($spans[$n] !== null) {
                array_push($odd, ...$this->breathOfFact($facts, $over, $n, $f, ...$spans[$n]), ...$this->breathOfSize($facts, $over, $n, $f, ...$spans[$n]));
                if ($this->soundsLikeAPart($f, ...$spans[$n])) {
                    $odd[] = $n;
                }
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
     * "From 5 and a quarter to 7 pm", من خمسة ونص إلى سبعة مساء, "from 9 am to 5 and a half": beside an hour the other one is an hour too. Only
     * a half or a quarter that somebody said: "from 7.25 to 9 pm" is 7:25 or a quarter past, so its 7.25 stays as it stands and asks.
     *
     * @param  list<Fact>  $facts
     * @param  array<int, array{int, int}|null>  $spans
     */
    private function hoursWithAPart(array $facts, array $spans): void
    {
        for ($m = 1; $m < count($facts); $m++) {
            if ($spans[$m - 1] === null || $spans[$m] === null) {
                continue;
            }
            [$to, $start] = [$spans[$m - 1][1], $spans[$m][0]];
            [$one, $two] = [$facts[$m - 1], $facts[$m]];
            $dot = $two->kind === 'time' && $this->isWithPoint($one) ? $one : ($one->kind === 'time' && $this->isWithPoint($two) ? $two : null);
            $part = $two->kind === 'time' && self::isHourWithAPart($one) ? $one : ($one->kind === 'time' && self::isHourWithAPart($two) ? $two : null);
            if (($part === null && $dot === null) || ! $this->joined($start)) {
                continue;
            }
            $word = $start === $to + 2 && $this->joined($to + 1) && $this->b->has('range', $this->word($to + 1));
            if (! $word && ! ($this->lang === 'ar' && $start === $to + 1 && array_any(Text::arabicPrefixes($this->word($start)), static fn (array $form): bool => str_ends_with($form[0], 'ل')))) {
                continue;
            }
            if ($dot !== null) {
                $dot->odd = true;
            } elseif (! $this->countedAfter($part === $two ? $spans[$m][1] : $to)) {
                [$part->kind, $part->value, $part->also] = ['time', Text::tidy((Text::number($part->value) ?? 0) * 60), []];
            }
        }
    }

    /** "7.25" in digits, where an hour may stand. */
    private function isWithPoint(Fact $f): bool
    {
        $x = $f->kind === 'number' ? Text::number($f->value) : null;

        return $x !== null && $x >= 1 && $x < 25 && ! Text::isWhole($x)
            && ! array_any($this->wordsOf($f), fn (int $k): bool => in_array($this->look($k)[0] ?? '', ['part', 'half', 'quarter', 'before_part'], true));
    }

    /** 5.5 or 7.25, where an hour may stand. */
    private static function isHourWithAPart(Fact $f): bool
    {
        $x = $f->kind === 'number' ? Text::number($f->value) : null;

        return $x !== null && $x >= 1 && $x < 13 && in_array(fmod($x, 1), [0.25, 0.5, 0.75], true);
    }

    /** "A million two", "two million five hundred": a small number right behind the million, with no "and". "One lakh seventy" is only 170,000. */
    private function isMillionAndRest(int $from, int $to): bool
    {
        for ($at = $to - 1; $at >= $from; $at--) {
            $k = $this->look($at);
            if ($k !== null && $k[0] === 'scale' && $k[1] >= 1_000_000 && $k[1] != 10_000_000 && $this->lists($at)[0]->lang === 'en') {
                $plain = function (int $n): bool {
                    $k = $this->joined($n) && ! Text::startsWithDigit($this->word($n)) ? $this->look($n) : null;

                    return $k !== null && ! $k[2] && in_array($k[0], ['value', 'teen', 'hundred'], true);
                };
                for ($n = $at + 1; $n <= $to && $this->at('currency', $n) === null; $n++) {
                    if (! $plain($n)) {
                        return false;
                    }
                }

                return $plain($at + 1);
            }
        }

        return false;
    }

    /** A number that sounds like one with a half or a quarter, or the other way round. */
    private function soundsLikeAPart(Fact $f, int $from, int $to): bool
    {
        $v = in_array($f->kind, self::COUNTED, true) ? Text::number($f->value) : null;
        if ($v === null || $v <= 0) {
            return false;
        }

        return $this->lang === 'ar' ? $this->soundsLikeArabicPart($f, $v, $from, $to) : str_starts_with($this->lang, 'ur') && $this->soundsLikeUrduPart($v, $from, $to);
    }

    /**
     * صبح تین لاکھ, ڈبے کے سوا سو روپے, صبح 300,000: "subah" or "sawa", which is a quarter more. سالے سات سو is 700, or ساڑھے, 750. سو لاکھ is a hundred
     * lakh, or سوا لاکھ.
     */
    private function soundsLikeUrduPart(int|float $v, int $from, int $to): bool
    {
        // سو لاکھ, سو تین لاکھ
        if ($this->b->has('breath_sau', $this->word($from)) && array_any([1000, 100_000, 1_000_000, 10_000_000, 1_000_000_000], static fn (int $s): bool => Text::mod($v, $s) == 0 && $v / $s >= 100 && $v / $s < 200)) {
            return true;
        }
        $scale = fn (int $k): bool => in_array($this->look($k)[0] ?? '', ['hundred', 'hundreds', 'scale'], true);
        if ($from < 1 || ! $this->joined($from)
            || ($v < 100_000 && ! array_any(range($from, $to), $scale) && ! (Text::startsWithDigit($this->word($from)) && $v >= 100 && Text::mod($v, 100) == 0))) {
            return false;
        }
        $word = $this->word($from - 1);
        // ساڑھے تین لاکھ, ڈیڑھ لاکھ, 125,000: nobody says one quarter more of these
        $size = array_find([1_000_000_000, 10_000_000, 100_000, 1000, 100], static fn (int $s): bool => $v >= $s);
        // صبح دو ملین is سوا دو ملین as well, and دو سو ملین a quarter of a hundred million more
        $last = array_find(array_reverse(range($from, $to)), fn (int $k): bool => ($this->look($k)[0] ?? '') === 'scale');
        $said = $last === null ? 0 : $this->look($last)[1] ?? 0;
        if ($said == 1_000_000 || $said == 1_000_000_000) {
            $size = $v / $said < 100 ? $said : 100 * $said;
        }
        $more = $size !== null && $v < 100 * $size && Text::mod($v, $size) == 0;

        return ($more && ($this->b->has('breath_near_quarter', $word) || $this->b->has('breath_near_half', $word) || ($this->b->has('breath_near_dedh', $word) && $scale($from)))) // ڈیل ہزار is ڈیڑھ ہزار
            || (($this->b->has('breath_near_quarter', $this->word($from)) || str_starts_with($this->word($from), 'سوا')) && $this->b->has('breath_ke', $word)); // ڈبے کے سوا لاکھ روپے: apart from the box a lakh
    }

    /**
     * مية ونص درهم is 100.50 or 150, 3000 ونص دولار 3,000.50 or 3,500; but مية درهم ونص is a hundred and a half dirham. Engines write وربع as وأربعة,
     * so 2,004 may be 2,250, and 1,000.5 is ألف ونص.
     */
    private function soundsLikeArabicPart(Fact $f, int|float $v, int $from, int $to): bool
    {
        // a round hundred, thousand or million stands before [$rest]; nobody says "and a quarter" of 2,500 and means 2,525
        $of = static function (int|float $rest) use ($v): bool {
            $whole = round($v - $rest);

            return abs($whole - ($v - $rest)) < 1e-6 && $whole >= 100 && $whole < 1e9 && Text::mod($whole, $whole < 1000 ? 100 : ($whole < 1e6 ? 1000 : 1e6)) == 0;
        };
        if (! Text::isWhole($v)) {
            $k = array_find($to > $from ? range($from + 1, $to) : [], fn (int $k): bool => ($this->look($k)[0] ?? '') === 'part');
            if ($k !== null) {
                $round = static fn (int|float $x): bool => $x >= 100 && Text::mod($x, 100) == 0;
                $behindCoin = $this->at('currency', $k - 1) !== null || ($k > 1 && $this->at('currency', $k - 2) !== null);

                return ! $behindCoin && ($round(floor($v)) || $round(ceil($v)));
            }
        }
        // مليونين وخمسمية, 3 مليون و500: two and a half million, or five hundred more
        $rest = $v >= 1_000_000_000 && Text::mod($v, 1_000_000_000) < 1000 ? Text::mod($v, 1_000_000_000) : Text::mod($v, 1_000_000);
        if ($v >= 1_000_000 && $rest >= 100 && $rest < 1000 && Text::mod($rest, 100) == 0 && $to > $from) {
            return true;
        }
        $last = $f->kind === 'amount' ? array_find(range($to, $from), fn (int $k): bool => $this->look($k) !== null) : null;
        if ($last === null) {
            return false;
        }
        $word = $this->word($last);
        $digits = Text::startsWithDigit($word);
        if (Text::isWhole($v)) {
            // "3,000 و5 دولار" is ثلاثة آلاف ونص
            return (($digits || $word === 'واربع') && $of(4)) || ($v > 1000 && $of(5) && ($digits || preg_match('/^و[0-9]/u', $word) === 1));
        }

        // "100.50" is a price as people write it, "100.5" is مية ونص
        return $digits && ! ($v < 1000 && str_ends_with($word, '0')) && ($of(0.4) || $of(0.5) || $of(0.25) || ($v > 999 && $of(-0.25)));
    }

    /** Nothing but a space, a comma or a point stands before word [$k]. */
    private function hasSmallGap(int $k): bool
    {
        return isset($this->toks[$k]) && in_array(Text::strip($this->toks[$k]->gap), ['', ',', '،', '.'], true);
    }

    /** يوم 8 و40,000: the day has the 8. Nothing else in front of a number makes it sure: "the plot, 68 thousand" and "plot 8 and 60 thousand" sound the same. */
    private function isOwned(int $n): bool
    {
        return $n > 0 && $this->joined($n) && $this->b->has('breath_owner', $this->word($n - 1));
    }

    /** Word [$k] is no part of a number that nobody could read: ندفع ألف, السعر مية, in Urdu ہمیں سو روپے. */
    private function isKnown(int $k): bool
    {
        $word = $this->word($k);
        $latin = $this->toks[$k]->latin;
        $arabic = $this->lang === 'ar' && ! $latin;
        $long = mb_strlen($word, 'UTF-8');
        $rest = $arabic && preg_match('/^[وفبل](.*)$/us', $word, $found) === 1 ? $found[1] : null;

        return $this->b->has('breath_known', $word) || ($rest !== null && $this->b->has('breath_known', $rest)) || self::small($word) || $this->look($k) !== null
            || ($arabic && (str_starts_with($rest ?? $word, 'ال') || str_starts_with($word, 'لل')))
            // يطلبون, نعطي, سعرها, مواصلات: a verb, a thing with its owner, or many things. No number begins or ends like them
            || ($arabic && (($long > 4 && preg_match('/(?:ها|هم|كم|نا|وا|ون)$/u', $word) === 1) || ($long > 3 && preg_match('/^[ين]/u', $word) === 1) || ($long > 5 && str_ends_with($word, 'ات'))))
            // an English word in an Arabic or Urdu line is a thing: website مية
            || ($latin && ($this->lang === 'ar' || $this->lang === 'ur') && ! self::isLikeAPartWord($word))
            || $this->at('currency', $k) !== null || $this->at('duration', $k) !== null || $this->at('payment', $k) !== null;
    }

    /** Sawa, saarhe, paune, derh and dhai in Latin letters, in the many ways that engines and people write them: sowa, savaa, sarhay, dirh, dai. */
    private static function isLikeAPartWord(string $word): bool
    {
        if (preg_match('/^[\x00-\x7f]{3,8}$/D', $word) !== 1) {
            return false;
        }

        return match (preg_replace('/[aeiouyh]/', '', $word)) {
            'sw', 'sv', 'sww', 'svv' => preg_match('/[ah]$/D', $word) === 1,
            'sr', 'srr', 'sd', 'pn', 'pnn' => preg_match('/[eiyh]$/D', $word) === 1,
            'dr', 'drr', 'dd', 'drd' => str_ends_with($word, 'h'),
            'd' => preg_match('/[iey]$/D', $word) === 1,
            default => false,
        };
    }

    /**
     * Word [$k] ends a number [$v], and behind its "and" stand digits that are the rest of it: 8 و40, 8 و40,000, 3 و100,000, 100 و40,
     * 100 و3,000. Where the rest begins.
     */
    private function turnedAround(int|float $v, int $k): ?int
    {
        $at = $k + 2;
        if (! Text::isWhole($v) || ! $this->hasSmallGap($k + 1) || ! $this->hasSmallGap($at) || ($this->look($k + 1)[0] ?? '') !== 'and' || ! Text::startsWithDigit($this->word($at))) {
            return null;
        }
        $d = self::readDigits($this->word($at))[0] ?? null;
        if ($d === null) {
            return null;
        }
        $of = static fn (array $sizes, int $low, int $high, int $step): bool => array_any($sizes, static fn (int $s): bool => $d / $s >= $low && $d / $s < $high && Text::mod($d / $s, $step) == 0);
        $big = [1000, 1_000_000];
        if ($v >= 1 && $v < 10) {
            return $of([1, ...$big], 20, 100, 10) || $of($big, 100, 1000, 100) ? $at : null;
        }
        if ($v < 100 || $v >= 1000 || Text::mod($v, 100) != 0) {
            return null;
        }

        return $of([1, ...$big], 1, 100, 1) ? $at : null;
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
        // "five percent and a half off": no half of the price. "An hour and three quarters to ten dollars": no 0.75 dollars either
        $k = $unit || $f->kind === 'percent' ? $this->halfBehind($to + 1) : null;
        if ($k !== null && (! isset($over[$k]) || (($f->kind !== 'amount' || $v < 100) && ($facts[$over[$k]]->kind === 'percent' || ((Text::number($facts[$over[$k]]->value) ?? 1) < 1 && ($over[$k + 1] ?? null) !== $over[$k])) && ! $this->isHalfOfWhole($k)))) {
            array_push($odd, $n, $over[$k] ?? null);
        }
        // "8 و40,000" is ثمانية وأربعين ألف, 48,000, and "100 و3,000" 103,000: one number, and no two
        $rest = $this->lang === 'ar' && $f->kind === 'number' && $from === $to && ! $this->isOwned($from) ? $this->turnedAround($v, $to) : null;
        if ($rest !== null) {
            array_push($odd, $n, $over[$rest] ?? null);
        }
        // "a month, and a half", شهر، ونص, خمسة آلاف، وربع: the comma closes the number, so its half is a question
        $isPart = fn (int $k): bool => in_array($this->look($k)[0] ?? '', ['half', 'quarter', 'part'], true);
        for ($k = $from + 1; $k <= $to; $k++) {
            if ($this->lineEnds($k) && ($isPart($k) || ($this->isAnd($k) && $k < $to && array_any(range($k + 1, min($k + 3, $to)), $isPart)))) {
                $odd[] = $n;
            }
        }
        // "48. 000 درهم", "48 .000", قیمت 48۔ 000 and "1 .500": one number cut in two, and no 48 and no nothing
        $zeros = fn (int $k): bool => preg_match('/^000(?:[,.]000)*$/D', $this->word($k)) === 1;
        $isCut = ($zeros($to + 1) && preg_match('/[\p{L}\p{N}]/u', $this->toks[$to + 1]->gap) !== 1)
            || (preg_match('/^\s+\.$/D', $this->toks[$to + 1]->gap ?? '') === 1 && preg_match('/^\d{3}$/D', $this->word($to + 1)) === 1);
        // "48. thousand dollars", قیمت 48۔ ہزار روپے, السعر 48. ألف درهم
        $k = isset($this->toks[$to + 1]) && ! $this->joined($to + 1) ? $this->look($to + 1) : null;
        if ($counts && $v > 0 && $v < 1000 && $k !== null && ! $k[2] && ($k[0] === 'scale' || $k[0] === 'hundred')) {
            array_push($odd, $n, $over[$to + 1] ?? null);
        }
        if ($counts && $v == 0 && $zeros($from)) {
            $odd[] = $n;
        }
        if ($counts && Text::isWhole($v) && Text::startsWithDigit($this->word($to)) && $isCut) {
            // the fact of ".500" begins at its point, before its word
            $begins = $this->toks[$to + 1]->start;
            array_push($odd, $n, $over[$to + 1] ?? array_find_key($facts, static fn (Fact $g): bool => $g->start < $begins && $begins < $g->end));
        }
        // المدة شهر ونص السعر مية is a month and a half, or one month and half of the price; 5,000 درهم ونصف المبلغ مقدم only the second
        $andHalf = fn (int $k): bool => ($this->look($k)[0] ?? '') === 'part' && $this->look($k)[2];
        $andPart = fn (int $k): bool => $andHalf($k) && $this->isHalfOfWhole($k);
        if ($counts && $to > $from && $andPart($to)) {
            $odd[] = $n;
        } elseif ($unit && $this->joined($to + 1) && $andPart($to + 1) && ! ($f->kind === 'amount' && $v >= 100 && ($f->size ?? 1) <= 1)) {
            array_push($odd, $n, $over[$to + 1] ?? null);
        }
        // two and three quarters dollars, one and three quarter million
        $below = fn (): bool => array_any(range($from, $to), fn (int $k): bool => ($this->look($k)[0] ?? '') === 'scale' && $v < $this->look($k)[1]);
        if ($counts && $v > 0 && ($v < 1 || $below()) && $from > 1 && $this->joined($from) && $this->isAnd($from - 1) && $this->joined($from - 1)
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
            // 1 hundred 20 dollars, three hundred 50 people, two hundred 50,000 dollars, 3 سو 50, 5 مية و50; not "200 50 kilo bags"
            $digits = fn (int $k): bool => Text::startsWithDigit($this->word($k));
            // "two hundred 50,000 dollars": both have the coin that stands behind the second one
            $shares = $f->kind === 'amount' && $f->unit === $g->unit && in_array($this->look($to)[0] ?? '', ['hundred', 'hundreds'], true);
            $hundred = ($f->kind === 'number' || $shares) && ! $digits($to) && ($digits($from) || $digits($next)) && $v >= 100 && $v < 1000 && Text::mod($v, 100) == 0;
            $rest = $y >= 1000 && Text::mod($y, 1000) == 0 ? $y / 1000 : $y / ($g->size ?? 1);
            if ($hundred && $rest >= 1 && $rest < 100) {
                array_push($odd, $n, $m);
            }
            // "200 و4 درهم" is 204, or ميتين وربع; "3,000 و5 دولار" is 3,005, or ثلاثة آلاف ونص
            $written = $this->lang === 'ar' && $f->kind === 'number' && $g->kind === 'amount' && $digits($to) && $andBehind && preg_match('/^و?[45]$/u', $this->word($next)) === 1;
            if ($written && ($v >= 1000 ? Text::mod($v, 1000) == 0 : $y == 4 && $v >= 100 && Text::mod($v, 100) == 0)) {
                array_push($odd, $n, $m);
            }
            // five dollars fifty, خمسة دراهم وخمسين; not "5 dollars, 20 boxes"
            $small = Text::isWhole($v) && $v < ($this->lang === 'en' ? 1000 : 100) && Text::isWhole($y) && $y >= 10 && $y < 100;
            // ألف درهم وخمسمية is 1,500, or two prices
            $hundreds = $this->lang === 'ar' && $andBehind && $v >= 1000 && Text::mod($v, 1000) == 0 && $y >= 100 && $y < 1000 && Text::mod($y, 100) == 0;
            $alone = $f->kind === 'amount' && $g->kind === 'number' && ! $this->countedAfter($last) && ! $g->weak;
            if ($alone && ($small || ($hundreds && ! $this->isSecondPrice($last + 1)))) {
                array_push($odd, $n, $m);
            }
            // one fifteen, 7 30, تین پندرہ: an hour and its minutes. "10 15" alone is a range as well
            $hour = $f->kind === 'time' || ($f->kind === 'number' && $from === $to) ? $this->oneNumber($to) : null;
            $ofDay = $hour !== null && (($hour >= 1 && $hour <= 12) || ($hour > 12 && $hour < 24 && ($f->kind === 'time' || $this->isHourOfDay($from))));
            if ($ofDay && $next === $to + 1 && ! $andBehind && $this->isHourAndMinutes($hour, $to, $next, $g, $last)) {
                array_push($odd, $n, $m);
            }
        }
        if ($g !== null) {
            $y = Text::number($g->value) ?? 0;
            $last = $this->tokenAt($g->end - 1) ?? $next;
            // الساعة 8 و30: half past eight, or eight and thirty of something. Not و30 شخص
            $minutes = ($g->kind === 'duration' && $g->unit === 'minute') || ($g->kind === 'number' && ! $this->countedAfter($last));
            if ($f->kind === 'time' && Text::mod($v, 60) == 0 && $andBehind && Text::isWhole($y) && $y >= 1 && $y < 60 && Text::startsWithDigit($this->word($next)) && $minutes) {
                array_push($odd, $n, $m);
            }
            // "a hundred two fifty dollars" is 250, or 102 and 50
            $k = $to > $from ? $this->look($to) : null;
            $ones = $k !== null && $k[0] === 'value' && $k[1] < 10 && ($this->look($to - 1)[0] ?? '') === 'hundred';
            $tens = $y / ($g->size ?? 1) >= 10 && $y / ($g->size ?? 1) < 100;
            if ($f->kind === 'number' && in_array($g->kind, self::COUNTED, true) && $next === $to + 1 && ! $andBehind && $ones && $tens && ! Text::startsWithDigit($this->word($next))) {
                array_push($odd, $n, $m);
            }
        }
        // "open 10 to 6": from ten to six, or ten minutes before six
        $six = $over[$to + 2] ?? null;
        $isTo = $this->joined($to + 1) && $this->toks[$to + 1]->latin && $this->b->has('to', $this->word($to + 1)) && $this->joined($to + 2);
        if ($isTo && $six !== null && ($v == 5 || $v == 10) && ($f->kind === 'number' || $f->kind === 'duration')) {
            $h = Text::number($facts[$six]->value);
            $front = $this->word($from - 1);
            if ($h !== null && (($h < $v && $h >= 1) || $facts[$six]->kind === 'time') && ! $this->b->has('range_from', $front) && ! isset(Lists::all()->between[$front])) {
                array_push($odd, $n, $six);
            }
        }
        // read as ten minutes before six, it asks too. Marked only here at the end, so that what stands beside it is read as beside every hour
        $isMinutes = in_array($this->oneNumber($from), [5, 10]) && ($this->toks[$from + 1]->latin ?? false) && $this->b->has('to', $this->word($from + 1));
        if ($f->kind === 'time' && $isMinutes && $to > $from + 1 && $this->word($from - 1) !== 'at') {
            $odd[] = $n;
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
            // "in twenty twenty five" is a year
            $year = $a == 20 && $f->kind === 'number' && $from > 0 && $this->joined($from) && ($this->b->has('breath_year_behind', $this->word($from - 1)) || $this->at('month', $from - 1) !== null);
            $range = (in_array($f->kind, ['duration', 'percent'], true) && $a < $rest) || (self::isUsualRange($a, $rest) && $rest - $a <= 10 && ! $year);
            $ofDay = $a >= 1 && ($a <= 12 || ($a < 24 && $this->isHourOfDay($from)));
            $time = $f->kind === 'number' && $ofDay && $rest < 60 && ! $this->countedAfter($to) && ! $this->isPriceBefore($from) && $this->at('per', $to + 1) === null;
            // "the price is four ninety nine" is 4.99 in a shop, and 499; "in nineteen ninety five" is a year
            // "the dollar is at three seventy five", "three fifty a piece", "three fifty a kilo". Two-fifty a month is 250
            $each = ($this->at('per', $to + 1)[0] ?? null) === 'piece' || (in_array($this->word($to + 1), ['a', 'per'], true) && $this->joined($to + 2) && $this->b->has('breath_measure', $this->word($to + 2)));
            $rate = $f->kind === 'number' && $a < 10 && (($from > 0 && $this->isRate($from - 1)) || $each);
            $shop = $f->kind === 'number' && ($rest == 95 || $rest == 99) && ! $this->countedAfter($to) && ($a < 17 || $a > 20 || $this->isPriceBefore($from));
            if ($range || $time || $shop || $rate || $this->at('clock_after', $to + 1) !== null) {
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
        // quarter of six
        $ofHour = $f->kind === 'number' && $from === $to && Text::isWhole($v) && $v >= 1 && $v <= 12 && ! $this->countedAfter($to);
        if ($ofHour && $from > 1 && $this->joined($from) && $this->joined($from - 1) && $this->word($from - 1) === 'of' && $this->isPartOfHour($from - 2)) {
            array_push($odd, $n, $over[$from - 2] ?? null);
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
        if ($this->lang === 'ar' && $to > $from + 1 && $this->b->has('breath_few', $this->word($to)) && in_array($this->word($to - 1), ['عشر', 'عشره'], true) && ($this->look($to - 2)[0] ?? '') !== 'less') {
            $odd[] = $n;
        }
        // ون هندرد ون درهم, ون ہنڈرڈ اینڈ ون روپے: the "one" behind the hundred was not read
        $unread = fn (int $k): bool => $this->joined($k) && ! isset($over[$k]) && $this->anyNumber($k) !== null;
        if ($f->kind === 'number' && $unread($next) && $this->isEnglishNumber($next) && $this->at('currency', $next + 1) !== null) {
            $odd[] = $n;
        }
        // panch tees par: half past five, and "tees" is a word of many meanings
        if ($f->kind === 'number' && $from === $to && $v >= 1 && $v <= 12 && $unread($to + 1) && in_array($this->anyNumber($to + 1), [15, 30, 45]) && ! $this->countedAfter($to + 1)) {
            $odd[] = $n;
        }
        // "one five dollars" is said digit by digit; "this one five dollars" is not
        $one = $from > 0 && $this->joined($from) && $this->toks[$from - 1]->latin && ! isset($over[$from - 1]) && $this->anyNumber($from - 1) == 1
            && (! $this->namesAThing($from - 1) || ($from > 1 && $this->word($from - 2) === 'only'));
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
     * "Two kilos and a half", "an hour or two", "five, six hundred", پانچ پانچ سو: what a number is without the words beside it.
     *
     * @param  list<Fact>  $facts
     * @param  array<int, int>  $over
     * @return list<int|null>
     */
    private function breathOfSize(array $facts, array $over, int $n, Fact $f, int $from, int $to): array
    {
        $odd = [];
        $ar = $this->lang === 'ar';
        $v = Text::number($f->value) ?? 0;
        $counts = in_array($f->kind, self::COUNTED, true);
        $unit = in_array($f->kind, ['amount', 'duration'], true);
        $and = $this->look($from)[2] ?? false;
        $or = fn (int $k): bool => $this->joined($k) && $this->b->has('breath_or', $this->word($k));
        $kind = static fn (int $k): ?string => isset($over[$k]) ? $facts[$over[$k]]->kind : null;
        // an hour or two
        if ($unit && $v == 1 && $or($to + 1) && $this->joined($to + 2) && $kind($to + 2) === null) {
            $x = $this->anyNumber($to + 2);
            if ($x !== null && $x > 1 && $x <= 4) {
                $odd[] = $n;
            }
        }
        // two kilos and a half, خمسة كيلو ونص; not "5 boxes and half an hour", "ten men and half the team"
        if ($f->kind === 'number' && $this->joined($to + 1) && $kind($to + 1) === null && $this->oneNumber($to + 1) === null) {
            $k = $this->halfBehind($to + 2);
            if ($k !== null && ($kind($k) === null || ($kind($k) === 'percent' && $v < 100)) && ! $this->isHalfOfWhole($k)
                && ! ($this->joined($k + 1) && ($this->word($k + 1) === 'the' || str_starts_with($this->word($k + 1), 'ال')))) {
                array_push($odd, $n, $over[$k] ?? null);
            }
        }
        // the first half was not read: ندفع ثلث اليوم وثلث بكرة وثلث عند التسليم
        if ($f->kind === 'percent' && $this->isPaidPart($from) && ($and || ($from > 0 && $this->isAnd($from - 1)))) {
            for ($k = $from - 1; $k >= max(0, $from - 4) && ! $this->beginsPart($k + 1); $k--) {
                if ($kind($k) === null && $this->isPaidPart($k)) {
                    $odd[] = $n;
                    break;
                }
            }
        }
        // "a quarter past nine بعدين" is an hour, and no part of a price
        if ($f->kind === 'percent' && $this->toks[$to]->latin && $this->isPaidPart($from) && $this->joined($to + 1) && in_array($this->word($to + 1), ['past', 'to', 'of'], true) && $this->joined($to + 2)) {
            $hour = $this->oneNumber($to + 2);
            if ($hour !== null && $hour >= 1 && $hour <= 12 && ! $this->countedAfter($to + 2)) {
                array_push($odd, $n, $over[$to + 2] ?? null);
            }
        }
        // "a dirham and a quarter بعدين", "a dollar and a quarter pound burger": the coin before it was not read
        $a = $from > 0 && self::small($this->word($from - 1)) ? $from - 1 : $from;
        $ofPart = $f->kind === 'percent' || (in_array($f->kind, ['amount', 'number'], true) && $v < 1);
        if ($ofPart && $this->toks[$to]->latin && $this->isPaidPart($from) && $a > 1 && array_all(range($a - 1, $from), fn (int $k): bool => $this->joined($k)) && $this->isAnd($a - 1)
            && $kind($a - 2) === null && ($this->at('currency', $a - 2) !== null || $this->at('duration', $a - 2) !== null)) {
            $odd[] = $n;
        }
        // حوالي twelve and a half: twelve thirty, or twelve and a half of something. Behind الساعة it is the hour
        if ($ar && $f->kind === 'time' && $from > 0 && ! str_contains($this->word($from - 1), 'ساع') && in_array($this->look($to)[0] ?? '', ['half', 'quarter'], true)
            && array_any(range($from, $to), fn (int $k): bool => $this->toks[$k]->latin && $this->isAnd($k))) {
            $odd[] = $n;
        }
        // ثلاثة بخمسين درهم: three things for fifty dirhams, and no three dirhams
        if ($ar && $f->kind === 'amount' && $this->joined($from + 1) && str_starts_with($this->word($from + 1), 'ب') && $kind($from + 1) === 'amount' && $over[$from + 1] !== $n) {
            $odd[] = $n;
        }
        // "a month and a half deposit", درهم وربع مليون: the part stands in the fact behind its unit, and it may belong to the next word
        // an English quarter, and بدرهم ونص, are sure only where nothing at all follows: "after a month and a quarter at signing"
        $isNew = ($this->toks[$to]->latin && ($this->look($to)[1] ?? 0.5) != 0.5) || ($ar && str_starts_with($this->word($from), 'ب') && $this->at('currency', $from) === null);
        if ($unit && $this->isPartOfUnit($from, $to) && ! ($isNew ? $this->lineEnds($to + 1) : $this->partEnds($to + 1))) {
            array_push($odd, $n, in_array($this->look($to + 1)[0] ?? '', ['scale', 'hundred'], true) ? $over[$to + 1] ?? null : null);
        }
        // "pass the buck 5 times", "two quid pro quo deals": the word is a coin only behind "a" and in "ten quid"
        $noCoin = fn (int $k): bool => ($this->word($k) === 'buck' && ! ($k > 0 && (self::small($this->word($k - 1)) || $this->word($k - 1) === 'one')))
            || ($this->word($k) === 'quid' && $this->word($k + 1) === 'pro');
        // نلتقي الوحدة مساء is one o'clock, and in شفت الوحدة الصبح it is the flat
        $theUnit = fn (int $k): bool => str_ends_with($this->word($k), 'الوحده') && ! ($k > 0 && str_contains($this->word($k - 1), 'ساع'));
        if (($f->kind === 'amount' && array_any(range($from, $to), $noCoin)) || ($ar && $f->kind === 'time' && array_any(range($from, $to), $theUnit))) {
            $odd[] = $n;
        }
        // "thirty odd thousand": the two are one number. "Three double zero": the zeros are lost
        $word = fn (int $k): string => $this->joined($k) ? $this->word($k) : '';
        $thousands = $this->joined($to + 2) && in_array($this->look($to + 2)[0] ?? '', ['scale', 'hundred'], true);
        if ($counts && (($word($to + 1) === 'odd' && $thousands) || (in_array($word($to + 1), ['double', 'triple'], true) && $this->joined($to + 2) && $this->anyNumber($to + 2) !== null))) {
            array_push($odd, $n, $over[$to + 2] ?? null);
        }
        $own = $this->toks[$to]->latin || Text::startsWithDigit($this->word($to));
        // "one point two mil", "5 mil of syrup": a million, or millilitres
        // mujhe 5 mil gaye, mil jaye, mil rahe: "got"
        $got = $this->lang === 'ur-Latn' && preg_match('/^[gjrsck]/', $word($to + 2)) === 1;
        if ($counts && $own && ! $got && in_array($word($to + 1), ['mil', 'mill', 'mln'], true)) {
            $odd[] = $n;
        }
        // "a million two", "two million five hundred": 1.2 and 2.5 million, or two and five hundred more
        if ($counts && $this->isMillionAndRest($from, $to)) {
            $odd[] = $n;
        }
        $k = array_find($to > $from + 1 ? range($from + 2, $to) : [], fn (int $k): bool => ($this->look($k)[0] ?? '') === 'hundred' && Text::startsWithDigit($this->word($k - 1)));
        // ألف و 5 مية: 1,500 with its five in digits
        if ($counts && $k !== null && array_any(range($from, $k - 2), fn (int $k): bool => ($this->look($k)[0] ?? '') === 'scale')) {
            $odd[] = $n;
        }
        // ألفين إلا ربع درهم: 1,750, or 2,000 without a quarter of a dirham
        $quarter = fn (int $k): bool => ($this->look($k)[0] ?? '') === 'less' && ($this->look($k + 1)[0] ?? '') === 'part' && $this->at('currency', $k + 2) !== null;
        if ($ar && $counts && $v >= 100 && $to > $from + 1 && array_any(range($from + 1, $to - 1), $quarter)) {
            $odd[] = $n;
        }
        // "four point thirty pm" is half past four, and no 4.3 hours
        $point = fn (int $k): bool => ($this->look($k)[0] ?? '') === 'point' && ($this->look($k + 1)[1] ?? 0) >= 10;
        if ($f->kind === 'time' && array_any(range($from, $to), $point)) {
            $odd[] = $n;
        }
        // "1.250 million", 1.750 مليون: 1.25 million, or 1,250 of them
        $big = fn (int $k): bool => ($this->look($k)[0] ?? '') === 'scale' || in_array($this->word($k), ['k', 'm', 'mn', 'bn'], true);
        if ($counts && array_any(range($from, $to), fn (int $k): bool => self::smallPoint($this->word($k)) !== null && $big($k + 1))) {
            $odd[] = $n;
        }
        // "twenty thousand and five days notice", "1500 and five days", دو لاکھ اور دس فیصد: a price and a length, and no 20,005 days
        $small = static fn (int|float $rest): bool => $rest > 0 && $rest < 100;
        $price = function (int $k) use ($v, $small): bool {
            $d = Text::startsWithDigit($this->word($k)) ? self::readDigits($this->word($k))[0] ?? 0 : 0;

            return (($this->look($k)[0] ?? '') === 'scale' && $small(Text::mod($v, 1000))) || ($d >= 1000 && $small($v - $d));
        };
        $andBehind = fn (int $k): bool => ($this->isAnd($k) || ($this->look($k)[2] ?? false)) && $price($k - 1);
        if (in_array($f->kind, ['duration', 'percent'], true) && $v >= 1000 && $to > $from && array_any(range($from + 1, $to), $andBehind)) {
            $odd[] = $n;
        }
        $free = $from > 0 && $this->joined($from) && ! isset($over[$from - 1]);
        // سواتین لاکھ, ريثة ألف, "dirh lakh": a word that nobody knows, right before a bare thousand, is a number that was misheard. بألف is "for a thousand"
        $first = $this->look($from);
        if ($counts && $free && $first !== null && ! $first[2] && ($first[0] === 'hundred' || $first[0] === 'scale') && ! ($ar && preg_match('/^[بل]/u', $this->word($from)) === 1) && ! $this->isKnown($from - 1)) {
            $odd[] = $n;
        }
        // "sowa teen lakh", "saarhe teen lakh": a quarter or a half more, as engines write it
        $lakhs = fn (int $k): bool => ($this->look($k)[0] ?? '') === 'scale' && ($this->lang === 'ur-Latn' || in_array($this->look($k)[1], [100_000, 10_000_000]));
        if ($counts && $free && array_any(range($from, $to), $lakhs) && self::isLikeAPartWord($this->word($from - 1))) {
            $odd[] = $n;
        }
        // دينار وخمسمية فلس, ريالين وخمسين هللة, "a dollar and fifty cents": 1.50, and no fifty
        $link = $from > 0 && $this->joined($from) && $this->isAnd($from - 1) && $this->joined($from - 1) ? $from - 1 : $from;
        if ($counts && $f->kind !== 'percent' && $link > 0 && $this->joined($link) && $this->isSmallMoney($to)) {
            $coin = $link - 1;
            $dual = $kind($coin) === 'amount' && $this->oneNumber($coin) === null && $this->tokenAt($facts[$over[$coin]]->start) === $coin;
            if ($dual || (! isset($over[$coin]) && ($this->at('currency', $coin, $ar)[1] ?? 0) === 1)) {
                array_push($odd, $n, $dual ? $over[$coin] : null);
            }
        }
        $isLess = fn (int $k): bool => ($this->look($k)[0] ?? '') === 'less';
        // سنتين إلا شهر: a month less than two years
        if ($ar && $f->kind === 'duration' && $this->joined($to + 1) && $isLess($to + 1) && $this->joined($to + 2) && (isset($over[$to + 2]) || $this->at('duration', $to + 2) !== null || $this->anyNumber($to + 2) !== null)) {
            array_push($odd, $n, $over[$to + 2] ?? null);
        }
        if ($from < 1) {
            return $odd;
        }
        $before = $from - 1;
        // five, six hundred dollars; not "5, 600 dollars"
        // خمسة، ستمية is no 500 to 600: there the hundred stands in one word with its six
        $whole = Text::startsWithDigit($this->word($from)) ? ($this->oneNumber($from) ?? 100) < 100 : ($this->look($from)[0] ?? '') !== 'hundreds';
        if ($counts && $v >= 100 && $whole && in_array(Text::strip($this->toks[$from]->gap), [',', '،'], true)) {
            $at = Text::number($facts[$over[$before] ?? $n]->value);
            $first = match ($kind($before)) {
                null => $this->oneNumber($before),
                'number' => $at,
                // حوالي ثلاث، أربع آلاف; not الساعة ست، سبعمية
                'time' => $at !== null && Text::mod($at, 60) == 0 && ! ($before > 0 && str_contains($this->word($before - 1), 'ساع')) ? Text::tidy($at / 60) : null,
                default => null,
            };
            if ($first !== null && $first >= 2 && array_any([100, 1000, 100_000, 1_000_000, 10_000_000], static fn (int $s): bool => Text::mod($v, $s) == 0 && self::isUsualRange($first, $v / $s))) {
                array_push($odd, $n, $over[$before] ?? null);
            }
        }
        // خمسين ريال، الواحد وعشرين ريال التوصيل: each one, and 20, or the 21. سنة وحدة وعشرين يوم: one year and 20 days, or 21 days
        if ($ar && $counts && $to > $from && $this->b->has('breath_the_one', $this->word($from))) {
            $tens = $this->look($from + 1);
            $priced = fn (): bool => array_any(array_slice($facts, 0, $n), static fn (Fact $g): bool => in_array($g->kind, ['amount', 'number'], true));
            if ($tens !== null && $tens[0] === 'value' && $tens[2] && $tens[1] >= 20
                && ((str_starts_with($this->word($from), 'ال') && $priced()) || ($f->kind === 'duration' && $this->at('duration', $before) !== null))) {
                // خمسين ريال في اليوم الواحد وعشرين للتوصيل: "today" hangs on the same word, and is "a day" when the twenty stands alone
                array_push($odd, $n, $kind($before) === 'day' ? $over[$before] : null);
            }
        }
        if (! $this->joined($from)) {
            return $odd;
        }
        // ساعة ساعتين, ريال ريالين, شهر أو شهرين, گھنٹہ دو گھنٹے: one or two
        $bare = $from > 1 && $or($before) ? $from - 2 : $before;
        if ($unit && $v > 1 && $v <= 3 && in_array($kind($bare), [null, 'per'], true) && $this->at($f->kind === 'amount' ? 'currency' : 'duration', $bare) === [$f->unit, 1]) {
            array_push($odd, $n, $over[$bare] ?? null);
        }
        // سو تین سو, سو دو سو: a hundred to two hundred, or 225
        if ($counts && $v >= 200 && $v < 1000 && Text::mod($v, 100) == 0 && str_starts_with($this->lang, 'ur') && $this->b->has('breath_sau', $this->word($before))
            && isset($over[$before]) && $over[$before] !== $n && Text::number($facts[$over[$before]]->value) == 100) {
            array_push($odd, $n, $over[$before]);
        }
        // پانچ پانچ سو: five hundred each. "Five five thousand" is said twice, and 5,000 both ways: only the five is none
        if ($counts && $this->word($before) === $this->word($from)) {
            $x = $this->oneNumber($from);
            if ($x !== null && $x != $v && $x < 100) {
                array_push($odd, $v >= 1000 && isset($over[$before]) ? $over[$before] : $n, $over[$before] ?? null);
            }
        }
        // بالمية خمسة: five percent
        if ($ar && $f->kind === 'number' && $this->joined($from) && ! isset($over[$before]) && ($this->at('percent', $before)[1] ?? 0) === 1) {
            $odd[] = $n;
        }
        // "a dollar fifty", "a dirham ninety nine": 1.50, and no fifty
        $coinFirst = $f->kind === 'amount' && $this->toks[$from]->latin && $this->at('currency', $from) !== null;
        if ($coinFirst && in_array($this->word($before), ['a', 'an', 'one'], true) && $this->joined($from) && Text::isWhole($v) && $v >= 1 && $v < 100) {
            $odd[] = $n;
        }
        // "a dollar and fifty": 1.50, and no fifty
        if ($f->kind === 'number' && ($this->toks[$from]->latin || Text::startsWithDigit($this->word($from))) && $v >= 1 && $v < 100 && $from > 2 && $this->word($before) === 'and'
            && $this->joined($from) && $this->joined($before) && $this->joined($from - 2) && ! isset($over[$from - 2]) && ($this->at('currency', $from - 2)[1] ?? 0) === 1
            && in_array($this->word($from - 3), ['a', 'an', 'one'], true)) {
            $odd[] = $n;
        }
        // گھنٹہ دس منٹ: an hour and ten minutes. سال اور چھ مہینے: a year and six months
        if ($f->kind === 'duration' && $f->unit !== null && str_starts_with($this->lang, 'ur') && $this->joined($from)) {
            $link = $before > 0 && $this->isAnd($before) && $this->joined($before);
            $bare = $link ? $before - 1 : $before;
            $than = isset($over[$bare]) ? null : $this->at('duration', $bare);
            if ($than !== null && $than[1] === 1 && ($link ? self::isShorter($f->unit, $than[0]) : $f->unit === 'minute' && $than[0] === 'hour')) {
                $odd[] = $n;
            }
        }
        // aap ke saath 150 rupay, aap ke saath sau rupay: "with", and no sixty
        if ($this->b->has('breath_with', $this->word($from)) && $this->b->has('breath_with_behind', $this->word($before)) && $this->joined($from + 1)
            && in_array($this->look($from + 1)[0] ?? '', ['digits', 'value', 'hundred', 'scale', 'before_part'], true)) {
            $odd[] = $n;
        }
        // the third of the fifth, the 21st of the 6th: a day and its month
        if ($f->kind === 'date' && $from > 2 && $this->word($before) === 'the' && $this->word($from - 2) === 'of' && $this->joined($before) && $this->joined($from - 2)
            && ($kind($from - 3) === 'date' || $this->b->has('breath_first_days', $this->word($from - 3)))) {
            array_push($odd, $n, $over[$from - 3] ?? null);
        }
        if ($f->kind !== 'number' || ! Text::isWhole($v) || $v < 10 || $v >= 1000 || $this->countedAfter($to)) {
            return $odd;
        }
        // two metres fifty, متر وثمانين, كيلو وميتين
        $counted = fn (): bool => $from > 1 && $this->joined($before) && (self::small($this->word($from - 2)) || $this->anyNumber($from - 2) !== null);
        if ($this->b->has('breath_measure', $this->word($before)) && ($and || $counted())) {
            array_push($odd, $n, $over[$from - 2] ?? null);
        }
        // درهم وخمسين and بدرهم وخمسين are 1.50, and دينار و500 is one and a half: no fifty and no 500
        $coin = $and ? $before : ($before > 0 && $this->isAnd($before) && $this->joined($before) ? $before - 1 : null);
        if ($ar && $coin !== null && $kind($coin) === null && $this->at('currency', $coin, true) !== null) {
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
        $isLess = ($this->look($k)[0] ?? '') === 'less';
        if ((! $this->joined($k) && ! $isLess) || $isKind($k, ['code'])) {
            return [];
        }
        $odd = [];
        $word = $this->word($k);
        // ثلاثة دراهم إلا ربع, ساعة إلا ربع, مليون إلا ربع: a quarter less, and no "not"
        $counted = [...self::COUNTED, 'time'];
        if ($isLess && ! $isKind($k, $counted)) {
            $number = ! in_array($this->look($k + 1)[0] ?? 'and', ['and', 'small', 'point', 'less'], true);
            // المدة شهر إلا يومين: a month less two days, and no two days. من 9 إلا 5, ما دفع من 5000 درهم إلا بس 2000: less, "to" or "only"
            $front = $isKind($k - 1, $counted) || $this->unitAt($k - 1) || $this->oneNumber($k - 1) !== null ? $k - 1 : ($isKind($k - 2, $counted) ? $k - 2 : null);
            $back = $number || $isKind($k + 1, $counted) ? $k + 1 : ($isKind($k + 2, $counted) ? $k + 2 : null);
            if ($front !== null && $back !== null) {
                array_push($odd, $front, $k, $back);
                // إلا ربع مية وخمسين ألف: what goes on behind it with an "and" is a part of the same question
                $end = isset($over[$back]) ? $this->tokenAt($facts[$over[$back]]->end - 1) ?? $back : $back;
                if ($this->joined($end + 1) && ($this->look($end + 1)[2] ?? false)) {
                    $odd[] = $end + 1;
                }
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

    /**
     * "On the 25th" and "the one and twenty thousand", في اليوم الخامس والعشرين and الواحد والعشرين ألف, in Arabic: the reader finds "per day" or "today" in the
     * first and 20,000 in the second, and nobody can hear what was meant. This rule only takes certainty away: no fact is made, changed or left out here.
     *
     * @param  list<Fact>  $facts
     */
    private function theDayOrTheOne(array $facts): void
    {
        if ($this->lang !== 'ar') {
            return;
        }
        $odd = array_filter($facts, fn (Fact $f): bool => $this->isOnADay($f, $facts));
        for ($n = 0; $n < $this->n; $n++) {
            $both = $this->oneAndTen($n, $facts);
            if ($both === null) {
                continue;
            }
            [$at, $day] = $both;
            [$from, $to] = [$this->toks[$n]->start, $this->toks[$at]->end];
            $k = $this->joined($at + 1) ? $this->look($at + 1) : null;
            $bare = $k !== null && ! $k[2] && $k[0] === 'scale';
            $counted = $bare || ($this->joined($at + 1) && $this->isAny(['currency', 'percent'], $at + 1));
            foreach ($facts as $f) {
                // read as one: الساعة الواحدة والعشرين دقيقة is twenty past one, الخامس والعشرين من مارس the 25th
                $whole = $f->start < $this->toks[$n]->end && $f->end >= $to
                    && ($f->kind === 'time' ? ! $counted : $f->kind === 'date' && explode('-', (string) $f->value)[0] === (string) $day);
                // الخامس والعشرين ألف: the reader takes the thousand behind such a day for a number of its own
                if (! $whole && (($f->start < $to && $f->end > $from) || ($bare && $this->tokenAt($f->start) === $at + 1))) {
                    $odd[] = $f;
                }
            }
        }
        foreach ($odd as $f) {
            $f->odd = true;
        }
    }

    /**
     * A price beside a day, in every language. "On the 25th", "a day" and "today" are three prices, and where a line can mean two of them it asks. As
     * above, this only takes certainty away.
     *
     * @param  list<Fact>  $facts
     */
    private function aPriceBesideADay(array $facts): void
    {
        foreach ($facts as $m => $f) {
            [$first, $last] = [$this->tokenAt($f->start), $this->tokenAt($f->end - 1)];
            $v = Text::number($f->value);
            if ($first === null || $last === null) {
                continue;
            }
            $next = $this->joined($last + 1) ? $this->word($last + 1) : '';
            $asks = match (true) { // also where the number asks already: the day behind it may have to ask too
                // في اليوم الواحد 5000 ريال: a price for each day, and never sure "today"
                $f->kind === 'day' => $this->lang === 'ar' && $f->value === 'today' && $this->dayWord($last) === true && ($this->hasPriceBeside($last, $facts) || $this->isBareNumber($last + 1)),
                // "every day Friday", "per day the 25th", فی دن 15 تاریخ
                $f->kind === 'per' => $this->lang !== 'ar' && $f->value === 'day' && isset($facts[$m + 1]) && $this->isThatDay($last, $facts[$m + 1]),
                $v === null || ! Text::isWhole($v) => false,
                // "on day 25 5000 dollars", في اليوم 25 5000 ريال: the 25 took the coin of the price behind it
                $f->kind === 'amount' && $v <= 31 => $first > 0 && $this->joined($first) && (in_array($this->word($first - 1), self::A_DAY, true) || ($this->lang === 'ar' && $this->dayWord($first - 1) !== null)) && $this->hasNoOwnCoin($first, $last),
                // پانچ ہزار دن کے: 5,000 a day, or 5,000 days
                $f->kind === 'duration' => $f->unit === 'day' && ($this->mayBeADay($f, $last) || $this->borrowsItsDays($last, $facts[$m + 1] ?? null)),
                $f->kind === 'number' && $v > 31 => $this->hidesADay($v, $first, $last, $next, $facts[$m + 1] ?? null),
                default => false,
            };
            $f->odd = $f->odd || $asks;
        }
    }

    /** A number stands right behind في اليوم and counts nothing that the line names: العامل في اليوم 80 may be the price a day. */
    private function isBareNumber(int $n): bool
    {
        $n += $this->word($n) === 'الواحد' ? 1 : 0;
        for (; $this->joined($n) && in_array($this->word($n), self::ABOUT, true); $n++); // حوالي 80, من 80 إلى 90, بـ 80
        $next = $this->joined($n) ? $this->number($n)['next'] ?? null : null;

        return $next !== null && $this->partOfDay($next) === null
            && ! ($this->joined($next) && ($this->unitAt($next) || $this->isSize($next) || $this->thingAfter($next - 1)));
    }

    /** The date or the weekday [$day] stands right behind "a day", whose last word is [$last], and begins no "Monday to Friday". */
    private function isThatDay(int $last, Fact $day): bool
    {
        $at = $last + ($this->word($last + 1) === 'the' ? 2 : 1);
        [$from, $to] = [$this->tokenAt($day->start), $this->tokenAt($day->end - 1)];
        if ($from === null || $to === null || ! in_array($day->kind, ['date', 'weekday'], true) || ! in_array($from, [$last + 1, $at], true)) {
            return false;
        }
        // Monday to Friday, Monday - Friday, پیر تا جمعہ
        $isOn = in_array(trim($this->toks[$to + 1]->gap ?? ''), ['-', '–', '—'], true)
            || ($this->joined($to + 1) && in_array($this->word($to + 1), ['to', 'till', 'until', 'through', 'سي', 'تك', 'تا', 'se', 'tak', 'ta'], true));

        return array_all(range($last + 1, $at), $this->joined(...)) && ! $isOn;
    }

    /** پانچ ہزار دن کے: 5,000 a day, or 5,000 days, with the last word of them at [$last]. */
    private function mayBeADay(Fact $days, int $last): bool
    {
        return (Text::number($days->value) ?? 0) >= 1000 && $this->joined($last + 1) && in_array($this->word($last + 1), ['كي', 'كا', 'ke', 'ka', 'kay'], true);
    }

    /** 5000 أو 6000 يوم 25, 5000 یا 6000 دن کے: the first number, up to word [$last], has its "days" from the second, so it asks as that one does. */
    private function borrowsItsDays(int $last, ?Fact $behind): bool
    {
        return ! in_array($this->word($last), self::A_DAY, true) && $behind !== null && $behind->kind === 'duration' && $behind->unit === 'day'
            && ($behind->odd || $this->mayBeADay($behind, $this->tokenAt($behind->end - 1) ?? $this->n));
    }

    /**
     * The price at the words [$first] to [$last] has no coin of its own: "day 25 5000 dollars", "day 25 $5000", "day 25 SAR 5000". Its own are $25, SAR 25,
     * 25 دولار أمريكي and the one of "25 dollars 8 hours".
     */
    private function hasNoOwnCoin(int $first, int $last): bool
    {
        $coin = fn (int $k): bool => $this->at('currency', $k) !== null;
        if (! array_any(range($first, $last + 1), $coin)) {
            return true;
        }
        $price = ! $coin($first) && $coin($last) && $this->joined($last + 1) ? $this->number($last + 1) : null;
        if ($price === null || $this->toks[$last + 1]->gap === '') {
            return $price !== null;
        }
        $n = $price['next'];

        return $price['value'] >= 1000 && in_array($this->word($last), self::CODES, true) && ! ($this->joined($n) && ($this->unitAt($n) || $this->isSize($n) || $this->thingAfter($n - 1)));
    }

    /**
     * The number [$v] has swallowed the day behind a price: پانچ ہزار پچیس تاریخ کو is 5,000 on the 25th and no 5,025, and "five thousand twenty fifth" no 5,020
     * on the 5th.
     */
    private function hidesADay(int|float $v, int $first, int $last, string $next, ?Fact $behind): bool
    {
        $rest = Text::mod($v, 100);
        if (str_starts_with($this->lang, 'ur') && $rest >= 1 && $rest <= 31) {
            $day = $this->b->has('date_word', $next) && $this->number($last + 2) === null;

            // دو ہزار پچیس کو is the year
            return $day || ($last > $first && in_array($next, ['كو', 'ko'], true) && ($v < 1900 || $v >= 2100));
        }
        $isDay = $this->lang === 'en' && $v >= 1000 && ($rest == 20 || $rest == 30) && ! Text::startsWithDigit($this->word($last)) && ($this->b->en->ordinal[$next] ?? 10) < 10;
        if ($isDay && $behind !== null && $behind->start === $this->toks[$last + 1]->start) {
            $behind->odd = true;
        }

        return $isDay;
    }

    /**
     * A price stands in the sentence of word [$n].
     *
     * @param  list<Fact>  $facts
     */
    private function hasPriceBeside(int $n, array $facts): bool
    {
        return array_any($facts, function (Fact $f) use ($n): bool {
            $at = $this->tokenAt($f->start);
            $isPrice = $f->kind === 'amount' || ($f->kind === 'number' && (Text::number($f->value) ?? 0) >= 1000);

            return $isPrice && $at !== null && ! array_any(range(min($at, $n) + 1, max($at, $n)), $this->endsASentence(...));
        });
    }

    /** يوم واحد is one day, and يوم واحد وعشرين the 21st; in يوم واحد وعشرين بالمية nobody knows what the one belongs to. */
    private function isOneAlone(int $n): bool
    {
        if ($this->word($n) !== 'واحد') {
            return false;
        }
        ['value' => $value, 'next' => $next] = $this->number($n) ?? ['value' => 1, 'next' => $n + 1];

        return $value == 1 || ($this->joined($next) && ($this->unitAt($next) || $this->isSize($next) || $this->thingAfter($next - 1)));
    }

    /**
     * "5000 day 25", 5000 يوم 25, 5000 دن 25: a day of the month stands right behind the word "day" at [$k], which then says which day it is and not how many.
     *
     * @param  list<Fact>  $facts
     */
    private function saysWhichDay(int $k, array $facts): bool
    {
        return in_array($this->word($k), self::A_DAY, true) && $this->joined($k + 1) && $this->isDayOfMonth($k + 1, $facts, true);
    }

    /**
     * The number at word [$i], the word "day" at [$k] and a day of the month: 1000 يوم 20 may be 1,000 days and 20 of them, and no price on the 20th. It is
     * only surely a price behind "pay" or "the price", or where nothing else stands around it, 5000 يوم 25.
     *
     * @param  list<Fact>  $facts
     */
    private function mayCountDays(int $i, int $k, array $facts): bool
    {
        [$next, $isDate] = $this->behindTheDay($k + 1, $facts);
        if ($this->word($k) === 'days' || ($this->joined($next) && in_array($this->word($next), self::OF_THEM, true))) {
            return true;
        }
        if ($this->unitBefore($i) !== null || ($this->lang === 'ar' && str_starts_with($this->word($i), 'ب'))) {
            return false;
        }
        // إن شاء الله, و3000 يوم 30
        $and = $this->isAnd($next) || ($this->look($next)[2] ?? false) || preg_match('/^و\d/u', $this->word($next)) === 1;
        $isEnd = ! $this->joined($next) || ($this->lang === 'ar' && in_array($this->word($next), ['ان', 'انشا', 'انشالله'], true)) || $and;
        $isOpen = ! ($isDate || $isEnd || $this->partOfDay($next) !== null || $this->at('weekday', $next) !== null);
        $other = $numbers = false; // a word that says nothing about the number, and another number
        for ($m = $i - 1; $m >= 0 && ! $this->endsASentence($m + 1); $m--) {
            $word = $this->word($m);
            $beside = $m + 1 === $i && in_array((string) preg_replace('/^و/u', '', $word), self::LASTS_BESIDE, true);
            if ($beside || in_array((string) preg_replace('/^[وفلب]*(?:ال)?/u', '', $word), self::LASTS, true)) {
                return true;
            }
            if (array_any(self::PAYS, static fn (string $p): bool => str_contains($word, $p))) {
                // السعر مليون والتنفيذ 1000 يوم 20: the price has its number already. أحول لك 5000 يوم 25 والباقي: a new part begins
                return $other && ($numbers || ($isOpen && ! ($this->lang === 'ar' && str_starts_with($this->word($next), 'و'))));
            }
            $isNumber = $this->look($m) !== null || Text::startsWithDigit($word);
            $numbers = $numbers || $isNumber;
            $other = $other || (! $isNumber && ! in_array($word, [...self::A_DAY, ...self::WELL], true));
        }

        return ($other || $isOpen) && ! str_starts_with($this->word($k + 1), 'ال'); // يوم الخامس والعشرين is one name, and nobody counts days with it
    }

    /**
     * The word behind the day of the month at word [$n], and whether it can only be a date: الخامس, 25/3, 25 مارس, رقم 25, 25 تاریخ, 25 کو.
     *
     * @param  list<Fact>  $facts
     * @return array{0: int, 1: bool}
     */
    private function behindTheDay(int $n, array $facts): array
    {
        for ($at = $n; $at < $n + 3 && $this->isNamedDay($this->word($at)); $at++);
        $date = $this->digitDate($at);
        $both = $date === null ? $this->oneAndTen($at, $facts) : null;
        if ($date !== null || $both !== null) {
            return [$date[1] ?? $both[0] + 1, true];
        }
        $weekday = $this->at('weekday', $at);
        if ($weekday !== null) {
            return $this->behindTheDay($at + $weekday[1], $facts);
        }
        $ordinal = str_starts_with($this->word($at), 'ال') ? $this->ordinal($at) : null;
        if ($ordinal !== null) {
            return [$ordinal[1], true];
        }
        $next = $this->number($at)['next'] ?? $at + 1;
        $isDate = $this->joined($next) && ($this->b->has('date_word', $this->word($next)) || (str_starts_with($this->lang, 'ur') && in_array($this->word($next), ['كو', 'ko'], true)) || $this->at('of_month', $next) !== null);

        return [$next, $at > $n || $isDate || $this->monthBehind($next) !== null];
    }

    /** رقم, الموافق, بتاريخ: a word in front of the number of a day. */
    private function isNamedDay(string $w): bool
    {
        return in_array($w, ['رقم', 'الموافق', 'المصادف', 'ال'], true) || $this->b->has('date_word', (string) preg_replace('/^ب?(?:ال)?(?=.)/u', '', $w)) || $this->b->has('date_word', (string) preg_replace('/^ب(?=.)/u', '', $w));
    }

    /**
     * The words of [$f] are في اليوم, باليوم or لليوم, read as "per day" or as "today", and a day of the month stands behind them.
     *
     * @param  list<Fact>  $facts
     */
    private function isOnADay(Fact $f, array $facts): bool
    {
        $per = $f->kind === 'per' && $f->value === 'day';
        $last = $per || ($f->kind === 'day' && $f->value === 'today') ? $this->tokenAt($f->end - 1) : null;
        $on = $last === null ? null : $this->dayWord($last);

        return $on !== null && ($per || $on) && ($this->isDayOfMonth($last + 1, $facts) || $this->isWeekday($last + 1));
    }

    /** A weekday right behind the word "day", كل يوم جمعة: every Friday, and no price a day. Without its ال the reader leaves some of them out. */
    private function isWeekday(int $n): bool
    {
        return $this->joined($n) && ($this->at('weekday', $n) !== null || in_array($this->word($n), ['احد', 'اثنين', 'ثلاثا', 'اربعا', 'خميس', 'جمعه', 'سبت'], true));
    }

    /** Word [$n] is باليوم, لليوم, اليوم or the يوم of كل يوم, and whether "on" or "each" stands in it or before it: في اليوم. */
    private function dayWord(int $n): ?bool
    {
        return match (preg_replace('/^[وف]/u', '', $this->word($n))) {
            'باليوم', 'لليوم' => true,
            'اليوم' => $n > 0 && $this->joined($n) && in_array($this->word($n - 1), ['في', 'وفي'], true),
            'يوم' => $n > 0 && $this->joined($n) && in_array($this->word($n - 1), ['كل', 'وكل', 'لكل', 'ولكل'], true) ? true : null, // كل يوم 25: each 25th
            default => null,
        };
    }

    /**
     * The words of dayWord() that have a day of the month behind them, for the comparison with another text.
     *
     * @param  list<Fact>  $facts
     * @return array<int, bool>
     */
    private function wordsBeforeADay(array $facts): array
    {
        $out = [];
        for ($n = 0; $this->lang === 'ar' && $n < $this->n; $n++) {
            $on = $this->dayWord($n);
            if ($on !== null && ($this->isDayOfMonth($n + 1, $facts) || $this->isWeekday($n + 1))) {
                $out[$n] = $on;
            }
        }

        return $out;
    }

    /** A sentence ends before word [$n]. A comma ends none. */
    private function endsASentence(int $n): bool
    {
        return isset($this->toks[$n]) && preg_match('/[.!?؟;؛۔…\n]/u', $this->toks[$n]->gap) === 1;
    }

    /**
     * A day of the month stands at word [$n], the first to the thirty first: الخامس, الواحد والعشرين, 25, 25/3, رقم خمسة وعشرين, الموافق 25. Not what is counted,
     * and no weekday. Behind باليوم a small number and a part of the day are an hour, باليوم 5 الصبح; behind "day" alone ([$noHour]) they are not.
     *
     * @param  list<Fact>  $facts
     */
    private function isDayOfMonth(int $n, array $facts, bool $noHour = false): bool
    {
        for ($at = $n; $at < $n + 3 && $this->isNamedDay($this->word($at)); $at++);
        if (! isset($this->toks[$at]) || array_any(range($n, $at), $this->endsASentence(...))) {
            return false;
        }
        if ($this->digitDate($at) !== null || $this->oneAndTen($at, $facts) !== null) {
            return true;
        }
        // في اليوم الاثنين is Monday, في اليوم الاثنين والعشرين the 22nd, and في اليوم الأحد 25/3 the 25th
        $weekday = $this->at('weekday', $at);
        if ($weekday !== null) {
            return $this->tenBehind($at) !== null || $this->isDayOfMonth($at + $weekday[1], $facts);
        }
        $day = str_starts_with($this->word($at), 'ال') ? $this->ordinal($at)[0] ?? 0 : 0;
        if ($day >= 1 && $day <= 31) {
            return true;
        }
        // في اليوم 25 ألف, باليوم 21 عامل, في اليوم 5 مساء
        $day = $this->number($at);
        if ($day === null || ! Text::isWhole($day['value']) || $day['value'] < 1 || $day['value'] > 31 || ($this->look($at)[2] ?? false)) {
            return false;
        }
        $next = $day['next'];
        // باليوم 25 الصبح, باليوم رقم 5 الصبح, باليوم الـ5 الصبح are days: only a bare 1 to 12 can be an hour
        $isHour = fn (): bool => ! $noHour && $at === $n && $day['value'] <= 12 && ! str_starts_with($this->word($at), 'ال');
        $part = $this->partOfDay($next) !== null;

        return $this->monthBehind($next) !== null
            || ! ($this->joined($next) && ($part ? $isHour() : $this->unitAt($next) || $this->isSize($next) || $this->thingAfter($next - 1)));
    }

    /**
     * والعشرين, و العشرين, وال عشرين, وتسعين, و20, وال20 behind word [$n]: where the ten stands, the ten, and whether it has its ال. With it, a comma or
     * a stop of the engine may stand before it.
     *
     * @return array{0: int, 1: int|float, 2: bool}|null
     */
    private function tenBehind(int $n): ?array
    {
        $and = $the = false;
        for ($at = $n + 1; in_array($this->word($at), ['و', 'وال', 'ال'], true); $at++) {
            $and = $and || str_starts_with($this->word($at), 'و');
            $the = $the || str_ends_with($this->word($at), 'ال');
        }
        $own = $this->word($at);
        if ($at > $n + 3 || ! isset($this->toks[$at]) || (! $and && ! str_starts_with($own, 'و'))) {
            return null;
        }
        $own = $and ? $own : substr($own, strlen('و'));
        $the = $the || str_starts_with($own, 'ال');
        if ((! $the && ! $this->joined($n + 1)) || ($at > $n + 1 && ! array_all(range($n + 2, $at), $this->joined(...)))) {
            return null;
        }
        $digits = (string) preg_replace('/^ال/u', '', $own);
        $v = $this->oneNumber($at) ?? (Text::startsWithDigit($digits) ? self::readDigits($digits)[0] ?? null : null);

        return $v !== null && $v >= 20 && $v <= 90 && Text::mod($v, 10) == 0 ? [$at, $v, $the] : null;
    }

    /**
     * الواحد والعشرين, الحادي والثلاثين, الخامس والعشرين, also with ب, ل or و in front: "the one" or "the fifth" at word [$n], and a ten behind its "and".
     * Where the ten stands, and the number of the two together. Not where the ten is a second price.
     *
     * @param  list<Fact>  $facts
     * @return array{0: int, 1: int|float}|null
     */
    private function oneAndTen(int $n, array $facts): ?array
    {
        $word = $this->word($n);
        if ((! str_contains($word, 'ال') && ! str_contains($word, 'لل')) || $this->at('weekday', $n) !== null) {
            return null;
        }
        $list = $this->b->words;
        foreach (Text::arabicPrefixes($word) as [$front, $w]) {
            if (! str_ends_with($front, 'ال') && ! str_ends_with($front, 'لل')) {
                continue;
            }
            $each = Text::same($list->value[$w] ?? null, 1);
            $one = $each || in_array($w, self::FIRST_OF_TENS, true) ? 1 : $list->ordinal[$w] ?? $list->ordinal[(string) preg_replace('/ه$/u', '', $w)] ?? 10;
            if ($one < 10) {
                $ten = $this->tenBehind($n);

                return $ten === null || ($each && ! $ten[2] && $this->isPriceForEach($n, $ten[0], $facts)) ? null : [$ten[0], $one + $ten[1]];
            }
        }

        return null;
    }

    /**
     * خمسين ريال في اليوم الواحد وعشرين للسواق, خمسين ريال للشخص الواحد وعشرين ريال للطفل: a price for each one, and a second price behind it. Not
     * before a thousand, and not over the end of a sentence.
     *
     * @param  list<Fact>  $facts
     */
    private function isPriceForEach(int $n, int $at, array $facts): bool
    {
        $isSecond = $this->joined($at + 1) && ($this->at('currency', $at + 1) !== null || str_starts_with($this->word($at + 1), 'لل'));
        if (! $isSecond) {
            return false;
        }
        $price = null;
        foreach ($facts as $f) {
            if ($f->kind === 'amount' && $f->end <= $this->toks[$n]->start) {
                $price = max($price ?? 0, $this->tokenAt($f->end - 1) ?? 0);
            }
        }
        if ($price === null || array_any(range($price + 1, $n), $this->endsASentence(...))) {
            return false;
        }
        $isPer = fn (int $k): bool => array_any($facts, fn (Fact $f): bool => $f->kind === 'per' && $f->start <= $this->toks[$k]->start && $f->end >= $this->toks[$k]->end);
        $isNoun = fn (int $k, string $front): bool => preg_match("/^(?:{$front})(.*)$/u", $this->word($k), $w) === 1 && ! $this->b->has('date_word', $w[1]);
        $between = $n - $price - 1;

        return $between === 0 || ($between === 1 && $isNoun($n - 1, 'لل|بال'))
            || ($between === 2 && in_array($this->word($n - 2), ['في', 'على', 'عن'], true) && $isNoun($n - 1, 'ال'))
            || array_all(range($price + 1, $n - 1), $isPer);
    }

    /** What a second price is for stands at word [$n]: خمسة آلاف ريال وخمسمية توصيل. In ألف درهم وخمسمية زيادة it is one price. */
    private function isSecondPrice(int $n): bool
    {
        return $this->joined($n) && ($this->b->has('breath_second_price', $this->word($n)) || ($n > 0 && $this->thingAfter($n - 1)));
    }

    /**
     * [$h] at the first of two words, and the number [$g] from the second one to [$last]: seven thirty, 7 30, سات تیس. Not what is counted ("5 20
     * boxes"), and a usual range ("5 10", "ten fifteen") only behind a word that says an hour, or alone in English.
     */
    private function isHourAndMinutes(int|float $h, int $at, int $next, Fact $g, int $last): bool
    {
        $m = $g->kind === 'number' ? Text::number($g->value) : null;
        $row = $at > 0 && $this->joined($at) && $this->oneNumber($at - 1) !== null;
        if ($m === null || ! Text::isWhole($m) || $m < 10 || $m >= 60 || Text::mod($m, 5) != 0 || $row || $this->countedAfter($last) || $this->footLong($next)) {
            return false;
        }

        return ! self::isUsualRange($h, $m) || ($this->toks[$next]->latin && ! Text::startsWithDigit($this->word($next)))
            || array_any([1, 2, 3], fn (int $n): bool => $at >= $n && ($this->b->has('time_near', $this->word($at - $n)) || $this->at('clock_before', $at - $n) !== null));
    }
}
