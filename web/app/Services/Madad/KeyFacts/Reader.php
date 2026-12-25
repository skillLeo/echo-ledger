<?php

namespace App\Services\Madad\KeyFacts;

/**
 * Reads the key facts of one line. The same rules as the shared reader (starter/key_facts.py); every reader passes the
 * shared table key_facts.json. It only reads: it never changes a word that was heard.
 */
final class Reader
{
    public const SMALL_WORDS = ['a', 'an'];

    private const ORDINAL = ['st', 'nd', 'rd', 'th'];

    /** @var list<Token> */
    public readonly array $toks;

    private readonly Book $b;

    private readonly int $n;

    public function __construct(public readonly string $text, public readonly string $lang)
    {
        $this->b = Book::for($lang);
        $this->toks = Text::tokens($text, $lang);
        $this->n = count($this->toks);
    }

    /** @return array<string, true> */
    public static function rangeWords(): array
    {
        static $words = null;
        if ($words === null) {
            $words = [];
            foreach (Book::data()['range_link']['words'] as $w) {
                $words[Text::fold((string) $w, 'ur')] = true;
                $words[Text::fold((string) $w, 'ar')] = true;
            }
        }

        return $words;
    }

    /** @return array<string, true> */
    public static function between(): array
    {
        static $words = null;
        if ($words === null) {
            $words = [];
            foreach (Book::data()['range_link']['between'] as $w) {
                $words[Text::fold((string) $w, 'ar')] = true;
            }
        }

        return $words;
    }

    private static function small(string $word): bool
    {
        return $word === 'a' || $word === 'an';
    }

    // ---- one word -> what it can be inside a number

    /** @return array{0: string, 1: int|float|string, 2: bool}|null */
    public function look(int $i): ?array
    {
        if ($i >= $this->n) {
            return null;
        }
        $t = $this->toks[$i];
        if (Text::startsWithDigit($t->word)) {
            return ['digits', $t->word, false];
        }
        if ($this->b->at('percent', $this->toks, $i) !== null) { // بالمية is "percent", not "with a hundred"
            return null;
        }
        $lists = $t->latin && in_array($this->lang, ['ar', 'ur', 'en'], true)
            ? [$this->b->en]
            : array_merge([$this->b->words], $t->latin ? [$this->b->en] : []);
        foreach ($lists as $L) {
            $forms = [['', $t->word]];
            if ($L->lang === 'ar') {
                $forms = array_merge($forms, Text::arabicPrefixes($t->word));
            }
            foreach ($forms as [$joined, $w]) {
                $hasAnd = str_starts_with($joined, 'و');
                if (str_ends_with($joined, 'ال') && isset($L->value[$w]) && Text::same($L->value[$w], 1)) {
                    continue; // الوحدة = the unit, الواحد = each one
                }
                if ($L->lang === 'ar' && in_array($w, ['احد', 'احدي', 'اثنا', 'اثني', 'اثنتا', 'اثنتي', 'ثنتا'], true)
                    && $i + 1 < $this->n && in_array($this->toks[$i + 1]->word, ['عشر', 'عشره'], true)) {
                    return ['teen', str_starts_with($w, 'احد') ? 11 : 12, $hasAnd];
                }
                if (isset($L->value[$w])) {
                    return ['value', $L->value[$w], $hasAnd];
                }
                if (isset($L->hundred[$w])) {
                    return ['hundred', 100, $hasAnd];
                }
                if (isset($L->hundreds[$w])) {
                    return ['hundreds', $L->hundreds[$w], $hasAnd];
                }
                if (isset($L->scale[$w])) {
                    return ['scale', $L->scale[$w], $hasAnd];
                }
                if (isset($L->dual[$w])) {
                    return ['dual', $L->dual[$w], $hasAnd];
                }
                if (isset($L->partAfter[$w])) {
                    return ['part', $L->partAfter[$w], $hasAnd];
                }
                if (isset($L->less[$w]) && $joined === '') {
                    return ['less', 0, false];
                }
                if (isset($L->prefixPart[$w])) {
                    return ['before_part', $L->prefixPart[$w], false];
                }
                if (isset($L->half[$w])) {
                    return ['half', 0.5, false];
                }
                if (isset($L->quarter[$w])) {
                    return ['quarter', 0.25, false];
                }
                if (isset($L->point[$w])) {
                    return ['point', 0, false];
                }
                if (isset($L->and[$w]) && $joined === '') {
                    return ['and', 0, false];
                }
            }
        }
        if (self::small($t->word)) {
            return ['small', 0, false];
        }

        return null;
    }

    public function isWeak(int $i): bool
    {
        $t = $this->toks[$i];
        $L = $t->latin && in_array($this->lang, ['ar', 'ur', 'en'], true) ? $this->b->en : $this->b->words;
        if (isset($L->weak[$t->word])) {
            return true;
        }
        if ($L->lang === 'ar') {
            foreach (Text::arabicPrefixes($t->word) as [, $rest]) {
                if (isset($L->weak[$rest])) {
                    return true;
                }
            }
        }

        return false;
    }

    // ---- a whole number phrase

    /**
     * The number that starts at token [$i]: [value, next token, other readings, size] or null. Size is the scale of the
     * last part (1000 in "fifteen thousand"), used for ranges.
     *
     * @return array{0: int|float, 1: int, 2: list<array{0: string, 1: int|float}>, 3: int|float}|null
     */
    public function number(int $i): ?array
    {
        $total = 0;
        $cur = null;
        $lastScale = null;
        $also = [];
        $j = $i;
        $saidAnd = false;
        while (true) {
            $k = $this->look($j);
            if ($k === null) {
                break;
            }
            [$kind, $v, $joinedAnd] = $k;
            $hasAnd = $joinedAnd || $saidAnd;
            if ($j > $i && ! $this->mayJoin($j, $cur === null ? $lastScale : null)) {
                break;
            }
            if ($kind === 'and') {
                $nxt = $this->look($j + 1);
                if (($total == 0 && $cur === null) || $nxt === null || in_array($nxt[0], ['and', 'digits', 'before_part'], true)) {
                    break;
                }
                $saidAnd = true;
                $j++;

                continue;
            }
            if ($kind === 'small') { // a hundred, half a million, and a half
                $nxt = $this->look($j + 1);
                if ($nxt === null || ! in_array($nxt[0], ['hundred', 'scale', 'half', 'quarter'], true)
                    || ($cur !== null && $cur != 0.5 && in_array($nxt[0], ['hundred', 'scale'], true))) {
                    break;
                }
                $j++;

                continue;
            }
            $step = null;
            if ($kind === 'digits') {
                $got = self::readDigits($v);
                if ($got === null || $cur !== null || ($total && $got[0] >= ($lastScale ?: 0))) {
                    break;
                }
                [$cur, $more] = $got;
                $also = array_merge($also, $more);
                $step = 1;
                $s = $this->toks[$j + 1] ?? null;
                if ($s !== null && in_array($s->word, ['k', 'm', 'mn', 'bn'], true) && ($s->gap === '' || $s->word === 'k')) {
                    $total += $cur * ['k' => 1e3, 'm' => 1e6, 'mn' => 1e6, 'bn' => 1e9][$s->word];
                    [$cur, $lastScale, $step] = [null, 1000, 2];
                }
            } elseif ($kind === 'teen') {
                if ($cur === null || Text::mod($cur, 100) == 0) {
                    [$cur, $step] = [($cur ?? 0) + $v, 2];
                }
            } elseif ($kind === 'value') {
                $new = $this->join($cur, $v, $hasAnd, $total, Text::strip($this->toks[$j]->gap) === '');
                if ($new !== null) {
                    if ($cur !== null && $cur >= 1 && $cur <= 99 && $new >= 100 && $v < 60 && $cur <= 12) {
                        $also[] = ['time', $cur * 60 + $v];
                    }
                    [$cur, $step] = [$new, 1];
                }
            } elseif ($kind === 'hundred') {
                if ($cur === null) {
                    [$cur, $step] = [100, 1];
                } elseif ($cur > 0 && $cur < 100 && ! $hasAnd) {
                    [$cur, $step] = [$cur * 100, 1];
                }
            } elseif ($kind === 'hundreds') {
                if ($cur === null) {
                    [$cur, $step] = [$v, 1];
                }
            } elseif ($kind === 'scale' || $kind === 'dual') {
                $times = $kind === 'dual' ? 2 : 1;
                $size = Text::floorDiv($v, $times);
                if ($lastScale === null || $size < $lastScale) {
                    if ($cur === null) {
                        [$total, $lastScale, $step] = [$total + $v, $size, 1];
                    } elseif ($kind === 'scale' && ! $joinedAnd) {
                        [$total, $cur, $lastScale, $step] = [$total + $cur * $v, null, $size, 1];
                    }
                }
            } elseif ($kind === 'part') { // Arabic: خمسة ونص, مليون وربع
                if ($hasAnd && $cur !== null) {
                    [$cur, $step] = [$cur + $v, 1];
                } elseif ($hasAnd && $lastScale) {
                    [$total, $step] = [$total + $v * $lastScale, 1];
                } elseif ($cur === null && $total == 0 && $this->hasThingAfter($j + 1)) {
                    [$cur, $step] = [$v, 1];
                }
            } elseif ($kind === 'less') { // Arabic: خمسة إلا ربع, ألف إلا خمسين
                $nxt = $this->look($j + 1);
                if ($nxt !== null && $nxt[0] === 'part' && $cur !== null) {
                    [$cur, $step] = [$cur - $nxt[1], 2];
                } elseif ($nxt !== null && in_array($nxt[0], ['value', 'hundred'], true) && ($cur !== null || $total)) {
                    if ($this->clockContext($i)) {
                        [$cur, $step] = [($cur ?? 0) - $nxt[1] / 60, 2];
                    } else {
                        [$total, $cur, $step] = [$total + ($cur ?? 0) - $nxt[1], 0, 2];
                    }
                }
            } elseif ($kind === 'before_part') { // Urdu: سوا, ساڑھے, پونے
                $nxt = $this->look($j + 1);
                if ($cur === null && $nxt !== null) {
                    if ($nxt[0] === 'value' && $nxt[1] >= 1) {
                        [$cur, $step] = [$nxt[1] + $v, 2];
                    } elseif ($nxt[0] === 'digits' && self::readDigits($nxt[1]) !== null) {
                        [$cur, $step] = [self::readDigits($nxt[1])[0] + $v, 2];
                    } elseif (in_array($nxt[0], ['hundred', 'scale'], true) && $v != 0.5) {
                        [$cur, $step] = [1 + $v, 1];
                    }
                }
            } elseif ($kind === 'half' || $kind === 'quarter') {
                if ($kind === 'quarter' && $cur !== null && Text::in($cur, [1, 2, 3]) && ! $hasAnd) {
                    [$cur, $step] = [$cur * 0.25, 1]; // three quarters
                } elseif ($cur !== null && $hasAnd) {
                    [$cur, $step] = [$cur + $v, 1];
                } elseif ($cur === null && $total && $hasAnd) {
                    [$total, $step] = [$total + $v * $lastScale, 1];
                } elseif ($cur === null && $total == 0 && $this->hasThingAfter($j + 1)) {
                    [$cur, $step] = [$v, 1];
                }
            } elseif ($kind === 'point' && $cur !== null) {
                $tail = '';
                $n = 1;
                while (($d = $this->look($j + $n)) !== null
                    && (($d[0] === 'value' && Text::isWhole($d[1]) && $d[1] < 100) || $d[0] === 'digits')
                    && ! preg_match('/[,،.?!]/u', $this->toks[$j + $n]->gap)) {
                    $tail .= $d[0] === 'value' ? (string) (int) $d[1] : $d[1];
                    $n++;
                }
                if ($tail !== '' && ctype_digit($tail)) {
                    [$cur, $step] = [$cur + (float) ('0.'.$tail), $n];
                }
            }
            if ($step === null) {
                break;
            }
            $saidAnd = false;
            $j += $step;
        }
        if ($saidAnd) {
            $j--;
        }
        if ($cur !== null && $j < $this->n && $this->toks[$j]->word === 'k' && in_array($this->toks[$j]->gap, ['', ' '], true)) {
            [$total, $cur, $lastScale, $j] = [$total + $cur * 1000, null, 1000, $j + 1]; // five hundred K
        }
        if ($j === $i || ($cur === null && $total == 0)) {
            return null;
        }
        $value = Text::tidy($total + ($cur ?: 0));

        return [$value, $j, $also, $cur === null ? ($lastScale ?: 1) : 1];
    }

    /** Can [$v] follow [$cur] inside one number? The new value or null. */
    private function join(int|float|null $cur, int|float $v, bool $hasAnd, int|float $total, bool $onlySpace = true): int|float|null
    {
        if ($cur === null) {
            return $v;
        }
        if (! Text::isWhole($v) || ! Text::isWhole($cur)) {
            return null;
        }
        $low = Text::mod($cur, 100);
        if ($cur >= 100 && $low == 0 && $v < 100) {
            return $cur + $v;
        }
        if ($this->lang === 'ar' && $low >= 1 && $low <= 9 && $v == 10 && ! $hasAnd) {
            return $cur + 10; // ثلاثة عشر
        }
        if ($this->lang === 'ar' && $low >= 1 && $low <= 9 && $v >= 20 && $v <= 90 && Text::mod($v, 10) == 0 && $hasAnd) {
            return $cur + $v; // خمسة وعشرين
        }
        if (in_array($this->lang, ['en', 'ur-Latn', 'ar', 'ur'], true) && $low >= 20 && $low <= 90 && Text::mod($low, 10) == 0
            && $v >= 1 && $v <= 9 && ! $hasAnd && $this->englishPair($v)) {
            return $cur + $v; // twenty five
        }
        if ($this->lang === 'en' && $cur >= 1 && $cur <= 99 && $v >= 10 && $v <= 99 && ! $hasAnd && $total == 0 && $onlySpace) {
            return $cur * 100 + $v; // nine fifty, twenty twenty six
        }

        return null;
    }

    private function englishPair(int|float $v): bool
    {
        if ($this->lang === 'en') {
            return true;
        }
        foreach ($this->toks as $t) {
            if ($t->latin && isset($this->b->en->value[$t->word]) && $this->b->en->value[$t->word] == $v) {
                return true;
            }
        }

        return false;
    }

    public function mayJoin(int $j, int|float|null $afterScale): bool
    {
        $gap = $this->toks[$j]->gap;
        if (preg_match('/[.?!؟;:\/\n]/u', $gap)) {
            return false;
        }

        return ! preg_match('/[,،]/u', $gap) || (bool) $afterScale;
    }

    /** "half" and "ربع" count only in front of a million, a percent or an hour. */
    private function hasThingAfter(int $j): bool
    {
        while ($j < $this->n && self::small($this->toks[$j]->word)) {
            $j++;
        }
        $k = $this->look($j);
        if ($k !== null && in_array($k[0], ['scale', 'hundred'], true)) {
            return true;
        }

        return $j < $this->n && ($this->b->at('duration', $this->toks, $j) !== null || $this->b->at('percent', $this->toks, $j) !== null);
    }

    private function clockContext(int $i): bool
    {
        return $i > 0 && $this->b->at('clock_before', $this->toks, $i - 1) !== null;
    }

    // ---- the whole line

    /** @return list<Fact> */
    public function facts(): array
    {
        $out = [];
        $i = 0;
        $T = $this->toks;
        while ($i < $this->n) {
            if ($i && $T[$i]->gap === '' && Text::startsWithDigit($T[$i]->word) && $T[$i - 1]->latin
                && $this->b->at('currency', $T, $i - 1) === null) {
                $i++; // Q1, B2B, v2

                continue;
            }
            $got = $this->skipPhrase($i) ?? $this->howOften($i, $out) ?? $this->clockWords($i) ?? $this->namedDay($i)
                ?? $this->dualWord($i) ?? $this->numberFact($i, $out) ?? $this->noWord($i);
            if ($got === null) {
                $i++;

                continue;
            }
            [$fact, $nxt] = $got;
            if ($fact !== null) {
                $fact->start = $fact->start < 0 ? $T[$i]->start : $fact->start;
                $fact->end = $T[$nxt - 1]->end;
                $fact->text = mb_substr($this->text, $fact->start, $fact->end - $fact->start, 'UTF-8');
                $out[] = $fact;
            }
            $i = max($nxt, $i + 1);
        }
        self::shareRange($out, $this->text);

        return array_values(array_filter($out, static fn (Fact $f): bool => ! ($f->maybe && $f->kind === 'number' && $f->value < 100)));
    }

    /** @return array{0: ?Fact, 1: int}|null */
    private function skipPhrase(int $i): ?array
    {
        $hit = $this->b->words->skip->at($this->toks, $i) ?? $this->b->en->skip->at($this->toks, $i);

        return $hit !== null ? [null, $i + $hit[1]] : null;
    }

    /**
     * 500 a month and 500 a year are not the same price.
     *
     * @param  list<Fact>  $out
     * @return array{0: ?Fact, 1: int}|null
     */
    private function howOften(int $i, array $out): ?array
    {
        $hit = $this->b->at('per', $this->toks, $i);
        if ($hit === null) {
            return null;
        }
        if (self::small($this->toks[$i]->word)) {
            $last = $out === [] ? null : $out[count($out) - 1];
            if (! ($last !== null && in_array($last->kind, ['amount', 'number', 'percent'], true) && $this->toks[$i]->start - $last->end <= 1)) {
                return null;
            }
        }

        return [new Fact('per', $hit[0]), $i + $hit[1]];
    }

    /** @return array{0: ?Fact, 1: int}|null */
    private function noWord(int $i): ?array
    {
        $T = $this->toks;
        $hit = $this->b->at('not_skip', $T, $i);
        if ($hit !== null) {
            return [null, $i + $hit[1]];
        }
        $w = $T[$i]->word;
        if (isset($this->b->not[$w])) {
            return [new Fact('not', 'not'), $i + 1];
        }
        $first = mb_substr($w, 0, 1, 'UTF-8');
        if ($this->lang === 'ar' && $w !== '' && ($first === 'و' || $first === 'ف') && isset($this->b->not[mb_substr($w, 1, null, 'UTF-8')])
            && $w !== 'ولا' && $w !== 'ومن') {
            return [new Fact('not', 'not'), $i + 1];
        }

        return null;
    }

    /**
     * Arabic hides a number in the word ending: أسبوعين = two weeks, ريالين = two riyals.
     *
     * @return array{0: ?Fact, 1: int}|null
     */
    private function dualWord(int $i): ?array
    {
        if ($this->lang !== 'ar') {
            return null;
        }
        foreach (['duration_dual' => 'duration', 'currency_dual' => 'amount'] as $name => $kind) {
            $hit = $this->b->at($name, $this->toks, $i, true);
            if ($hit !== null) {
                [$unit, $value] = $hit[0];
                $nxt = $i + $hit[1];
                $extra = $this->look($nxt);
                if ($extra !== null && $extra[0] === 'part' && $extra[2]) {
                    [$value, $nxt] = [$value + $extra[1], $nxt + 1];
                }

                return [new Fact($kind, $value, (string) $unit), $nxt];
            }
        }

        return null;
    }

    /**
     * الساعة ثلاث ونص, half past three, quarter to five.
     *
     * @return array{0: ?Fact, 1: int}|null
     */
    private function clockWords(int $i): ?array
    {
        $T = $this->toks;
        if ($this->b->at('clock_before', $T, $i) !== null) {
            $n = $this->number($i + 1);
            if ($n !== null && $n[0] >= 0 && $n[0] <= 24) {
                return $this->timeFact($n[0], $n[1], $i);
            }
        }
        if (in_array($T[$i]->word, ['half', 'quarter'], true) && $i + 2 < $this->n && in_array($T[$i + 1]->word, ['past', 'to'], true)) {
            $n = $this->number($i + 2);
            if ($n !== null && $n[0] >= 1 && $n[0] <= 12) {
                $part = $T[$i]->word === 'half' ? 0.5 : 0.25;

                return $this->timeFact($n[0] + ($T[$i + 1]->word === 'past' ? $part : -$part), $n[1], $i);
            }
        }

        return null;
    }

    /** @return array{0: Fact, 1: int} */
    private function timeFact(int|float $hours, int $j, int $i): array
    {
        $minutes = Text::roundHalfEven($hours * 60);
        $halfOfDay = null;
        for ($n = $j; $n < min($j + 3, $this->n); $n++) {
            $hit = $this->b->at('pm', $this->toks, $n) ?? $this->b->at('am', $this->toks, $n);
            if ($hit !== null) {
                [$halfOfDay, $j] = [$hit[0], $n + $hit[1]];
                break;
            }
        }
        if ($halfOfDay === null) {
            foreach ([$i - 1, $i - 2, $i - 3] as $n) { // شام پانچ بجے: the part of the day comes first
                if ($n >= 0 && ($hit = $this->b->at('pm', $this->toks, $n) ?? $this->b->at('am', $this->toks, $n)) !== null) {
                    $halfOfDay = $hit[0];
                    break;
                }
            }
        }
        if ($minutes >= 13 * 60) {
            [$minutes, $halfOfDay] = [$minutes - 12 * 60, 'pm'];
        }

        return [new Fact('time', $minutes, $halfOfDay), $j];
    }

    /** @return array{0: ?Fact, 1: int}|null */
    private function namedDay(int $i): ?array
    {
        $T = $this->toks;
        $b = $this->b;
        foreach (['before', 'after'] as $rel) { // بعد العصر, after Eid
            $r = $b->at($rel, $T, $i);
            if ($r !== null && $i + $r[1] < $this->n) {
                foreach (['prayer', 'event'] as $kind) {
                    $hit = $b->at($kind, $T, $i + $r[1]);
                    if ($hit !== null) {
                        return [new Fact($kind, $hit[0], $r[0]), $i + $r[1] + $hit[1]];
                    }
                }
            }
        }
        foreach (['prayer', 'event'] as $kind) { // عصر کے بعد, eid se pehle
            $hit = $b->at($kind, $T, $i);
            if ($hit !== null && $i + $hit[1] < $this->n && str_starts_with($this->lang, 'ur')) {
                foreach (['before', 'after'] as $rel) {
                    $r = $b->at($rel, $T, $i + $hit[1]);
                    if ($r !== null) {
                        return [new Fact($kind, $hit[0], $r[0]), $i + $hit[1] + $r[1]];
                    }
                }
            }
        }
        $hit = $b->at('event', $T, $i);
        if ($hit !== null && $hit[0] === 'ramadan') {
            return [new Fact('event', $hit[0], null), $i + $hit[1]];
        }
        $hit = $b->at('day', $T, $i);
        if ($hit !== null) {
            $two = Book::data()['when']['two_meanings'][$hit[0]] ?? [];

            return [new Fact('day', $hit[0], twoMeanings: array_map('strval', $two)), $i + $hit[1]];
        }
        $hit = $b->at('weekday', $T, $i);
        if ($hit === null && $this->lang === 'ar' && in_array(mb_substr($T[$i]->word, 0, 1, 'UTF-8'), ['و', 'ب', 'ل', 'ف'], true)) {
            $hit = $b->at('weekday', $T, $i, true);
        }
        if ($hit !== null) {
            return [new Fact('weekday', $hit[0]), $i + $hit[1]];
        }
        if (str_starts_with($this->lang, 'ur') && in_array($T[$i]->word, ['هفته', 'هفتي', 'hafta', 'hafte'], true)
            && $i + 1 < $this->n && in_array($T[$i + 1]->word, ['كو', 'ko'], true)) {
            return [new Fact('weekday', 'saturday', twoMeanings: ['week', 'saturday']), $i + 2];
        }
        $hit = $b->at('month', $T, $i);
        if ($hit !== null) {
            $nxt = $i + $hit[1];
            $n = $nxt < $this->n ? $this->number($nxt) : null;
            if ($n !== null && is_int($n[0]) && $n[0] >= 1 && $n[0] <= 31 && $T[$i]->latin && ! str_contains($T[$nxt]->gap, ',')) {
                [$day, $nxt] = [$n[0], $n[1]];
                if ($nxt < $this->n && in_array($T[$nxt]->word, self::ORDINAL, true)) {
                    $nxt++;
                }

                return $this->withYear($day, $hit[0], $nxt);
            }
            if (! in_array($T[$i]->word, array_map('strval', Book::data()['when']['month_needs_day']), true)) {
                return [new Fact('month', $hit[0]), $nxt];
            }
        }

        return null;
    }

    /**
     * 15 January 2027: the year goes in "unit".
     *
     * @return array{0: Fact, 1: int}
     */
    private function withYear(int|float $day, string $month, int $j): array
    {
        $n = $j < $this->n ? $this->number($j) : null;
        if ($n !== null && is_int($n[0]) && $n[0] >= 1990 && $n[0] <= 2100) {
            return [new Fact('date', Text::str($day).'-'.$month, (string) $n[0]), $n[1]];
        }

        return [new Fact('date', Text::str($day).'-'.$month), $j];
    }

    /**
     * "zero five five one two..." is a phone or order number: keep the digits, do not add them up.
     *
     * @return array{0: ?Fact, 1: int}|null
     */
    private function spelledCode(int $i): ?array
    {
        $digits = '';
        $j = $i;
        while (($k = $this->look($j)) !== null
            && (($k[0] === 'value' && is_int($k[1]) && $k[1] <= 9 && ! $k[2]) || ($k[0] === 'digits' && mb_strlen($k[1], 'UTF-8') === 1))) {
            $digits .= (string) $k[1];
            $j++;
        }
        if (mb_strlen($digits, 'UTF-8') >= 4) {
            return [new Fact('code', $digits), $j];
        }
        $w = $this->toks[$i]->word;
        $length = mb_strlen($w, 'UTF-8');
        if ($w !== '' && ctype_digit($w) && ($length >= 7 || ($length > 1 && $w[0] === '0'))) {
            return [new Fact('code', $w), $i + 1];
        }

        return null;
    }

    /**
     * @param  list<Fact>  $out
     * @return array{0: ?Fact, 1: int}|null
     */
    private function numberFact(int $i, array $out): ?array
    {
        $T = $this->toks;
        $b = $this->b;
        $code = $this->spelledCode($i);
        if ($code !== null) {
            return $code;
        }
        if (in_array($T[$i]->word, ['تاريخ', 'يوم'], true) && $this->lang === 'ar' && $i + 1 < $this->n
            && ($n = $this->number($i + 1)) !== null && is_int($n[0]) && $n[0] >= 1 && $n[0] <= 31 && $T[$i + 1]->word !== 'واحد') {
            $m = $n[1] < $this->n ? $b->at('month', $T, $n[1]) : null;

            return $m !== null ? $this->withYear($n[0], $m[0], $n[1] + $m[1]) : [new Fact('date', (string) $n[0]), $n[1]];
        }
        if (Text::startsWithDigit($T[$i]->word)) {
            $word = $T[$i]->word;
            if (preg_match('/^(\d{1,2}):(\d{2})$/D', $word, $clock) && (int) $clock[1] <= 24 && (int) $clock[2] < 60) {
                return $this->timeFact((int) $clock[1] + (int) $clock[2] / 60, $i + 1, $i);
            }
            if (str_contains($word, '/')) {
                $p = explode('/', $word);
                if (count($p) === 3 && ctype_digit($p[0]) && ctype_digit($p[1]) && (int) $p[0] <= 31 && (int) $p[1] <= 12) {
                    return [new Fact('date', ((int) $p[0]).'-'.((int) $p[1])), $i + 1];
                }

                return [null, $i + 1];
            }
        }
        $n = $this->number($i);
        if ($n === null) {
            return $this->oneUnit($i);
        }
        [$value, $j, $also, $size] = $n;
        $fact = new Fact('number', $value, also: $also, size: $size);
        $single = $j === $i + 1;
        $nxt = $j;
        $after = $j < $this->n ? $T[$j]->word : '';
        if (in_array($after, self::ORDINAL, true)) {
            [$j, $nxt] = [$j + 1, $j + 1];
            if ($j < $this->n && $T[$j]->word === 'of') {
                $j++;
            }
            $m = $j < $this->n ? $b->at('month', $T, $j) : null;

            return $m !== null ? $this->withYear($value, $m[0], $j + $m[1]) : [new Fact('date', Text::str($value)), $nxt];
        }
        if ($j < $this->n) {
            $m = $b->at('month', $T, $j);
            if ($m !== null && is_int($value) && $value >= 1 && $value <= 31 && $this->mayJoin($j, null)) {
                return $this->withYear($value, $m[0], $j + $m[1]);
            }
            $hit = $b->at('event', $T, $j);
            if ($hit !== null && $hit[0] === 'ramadan' && is_int($value) && $value >= 1 && $value <= 30) {
                return [new Fact('date', $value.'-ramadan'), $j + $hit[1]];
            }
            if (in_array($after, ['تاريخ', 'tareekh', 'tarikh', 'tareeq'], true) && is_int($value) && $value >= 1 && $value <= 31) {
                return [new Fact('date', (string) $value), $j + 1];
            }
            $hit = $b->at('clock_after', $T, $j);
            if ($hit !== null && $value > 0 && $value <= 24) {
                return $this->timeFact($value, $j + $hit[1], $i);
            }
            if ($T[$j]->latin && in_array($T[$j]->word, ['am', 'pm', 'a.m', 'p.m', 'a.m.', 'p.m.'], true) && $value > 0 && $value <= 12) {
                return $this->timeFact($value, $j, $i);
            }
            $hit = $b->at('percent', $T, $j);
            if ($hit !== null) {
                return [new Fact('percent', $value, also: $also), $j + $hit[1]];
            }
            $hit = $b->at('currency', $T, $j) ?? $b->at('currency', $T, $j, $this->lang === 'ar');
            if ($hit !== null) {
                return [new Fact('amount', $value, $hit[0], also: $also, size: $size), $j + $hit[1]];
            }
            $k = $j;
            while ($k < $this->n && $k < $j + 2 && in_array($T[$k]->word, ['business', 'working', 'calendar', 'full', 'more', 'كامله', 'مكمل'], true)) {
                $k++;
            }
            $hit = $k < $this->n ? $b->at('duration', $T, $k) : null;
            if ($hit !== null && ! ($hit[0] === 'week' && $k + 1 < $this->n && in_array($T[$k + 1]->word, ['كو', 'ko'], true))) {
                $f = new Fact('duration', $value, $hit[0], also: $also, soft: $value == 1);
                $nxt = $k + $hit[1];
                $extra = $this->look($nxt);
                if ($extra !== null && $extra[0] === 'part' && $extra[2]) { // ساعة ونص
                    [$f->value, $f->soft, $nxt] = [$value + $extra[1], false, $nxt + 1];
                }

                return [$f, $nxt];
            }
        }
        if ($i > 0 && ($hit = $this->unitBefore($i)) !== null) {
            return [new Fact('amount', $value, $hit[0], start: $T[$hit[1]]->start, also: $also, size: $size), $nxt];
        }
        if ($single && $this->isWeak($i)) {
            $k = $j < $this->n && isset(self::rangeWords()[$T[$j]->word]) ? $j + 1 : $j;
            $n2 = $k < $this->n && $this->mayJoin($k, null) ? $this->number($k) : null;
            if ($n2 === null || $n2[0] <= $value) {
                return [null, $nxt];
            }
            $fact->maybe = true; // دو تین دن: "two" counts only as the start of "two or three days"
        }

        return [$fact, $nxt];
    }

    /**
     * SAR 9,000 or $500 or Rs. 5000 or ريال 500.
     *
     * @return array{0: mixed, 1: int}|null
     */
    private function unitBefore(int $i): ?array
    {
        foreach ([1, 2, 3] as $n) {
            if ($i - $n >= 0) {
                $hit = $this->b->at('currency', $this->toks, $i - $n);
                if ($hit !== null && $hit[1] === $n
                    && ($this->toks[$i - $n]->latin || $n > 1 || str_contains('$€£', $this->toks[$i - $n]->text))
                    && ! preg_match('/[,،]/u', $this->toks[$i]->gap)) {
                    return [$hit[0], $i - $n];
                }
            }
        }

        return null;
    }

    /**
     * "a week", "an hour and a half", ساعة ونص, "one" left out.
     *
     * @return array{0: ?Fact, 1: int}|null
     */
    private function oneUnit(int $i): ?array
    {
        $T = $this->toks;
        $a = self::small($T[$i]->word);
        $j = $a ? $i + 1 : $i;
        if ($j >= $this->n) {
            return null;
        }
        $hit = $this->b->at('duration', $T, $j);
        if ($hit === null) {
            return null;
        }
        $nxt = $j + $hit[1];
        $extra = $this->look($nxt);
        if ($extra !== null && $extra[0] === 'part' && $extra[2]) {
            return [new Fact('duration', 1 + $extra[1], $hit[0]), $nxt + 1];
        }
        $next = array_map(static fn (Token $t): string => $t->word, array_slice($T, $nxt, 3));
        if ($a && $next === ['and', 'a', 'half']) {
            return [new Fact('duration', 1.5, $hit[0]), $nxt + 3];
        }

        return $a ? [new Fact('duration', 1, $hit[0], soft: true), $nxt] : null;
    }

    /**
     * "15,000" -> [15000, []]; "1,50,000" -> [150000, []]; "15.000" -> [15000, [15]]; "2.5" -> [2.5, []].
     *
     * @return array{0: int|float, 1: list<int|float>}|null
     */
    public static function readDigits(string $word): ?array
    {
        $w = str_replace(['٬', '،', '٫'], [',', ',', '.'], $word);
        if (str_contains($w, ':') || str_contains($w, '/')) {
            return null;
        }
        if (preg_match('/^\d{1,3}(,\d{2,3})*,\d{3}(\.\d+)?$/D', $w)) {
            return [Text::tidy(str_replace(',', '', $w)), []];
        }
        if (preg_match('/^\d{1,3}(\.\d{3})+$/D', $w)) {
            $big = Text::tidy(str_replace('.', '', $w));

            return [$big, substr_count($w, '.') === 1 ? [['number', Text::tidy($w)]] : []];
        }
        if (preg_match('/^\d+,\d{1,2}$/D', $w)) {
            return [Text::tidy(str_replace(',', '.', $w)), []];
        }
        if (preg_match('/^\d+(\.\d+)?$/D', $w)) {
            return [Text::tidy($w), []];
        }

        return null;
    }

    /**
     * "10 to 15 thousand" and دس پندرہ ہزار: the first number takes the thousand and the unit of the second.
     *
     * @param  list<Fact>  $facts
     */
    public static function shareRange(array $facts, string $text): void
    {
        $range = self::rangeWords();
        $between = self::between();
        for ($x = 0; $x + 1 < count($facts); $x++) {
            $a = $facts[$x];
            $b = $facts[$x + 1];
            if ($a->kind !== 'number' || ! in_array($b->kind, ['number', 'amount', 'percent', 'duration'], true) || ! (is_int($a->value) || is_float($a->value))) {
                continue;
            }
            $middle = Text::fold(self::stripChars(mb_substr($text, $a->end, $b->start - $a->end, 'UTF-8'), [' ', '-', '–', 'ـ']), 'ar');
            $before = array_slice(array_map(static fn (Token $t): string => $t->word, Text::tokens(mb_substr($text, 0, $a->start, 'UTF-8'), 'ar')), -2);
            $joined = false;
            foreach ($before as $w) {
                $joined = $joined || isset($between[$w]);
            }
            if (! ($middle === '' || isset($range[$middle]) || $middle === 'ل' || (in_array($middle, ['and', 'و', 'اور', 'aur'], true) && $joined))) {
                continue;
            }
            $size = $b->size ?? 1;
            if ($size > 1 && $a->value < $b->value / $size && $a->value < 1000) {
                $a->value = Text::tidy($a->value * $size);
            }
            if (($a->value < $b->value && $b->unit !== null && $b->unit !== '') || $b->kind === 'percent') {
                [$a->kind, $a->unit] = [$b->kind, $b->unit];
            }
        }
    }

    /**
     * Python's str.strip(chars).
     *
     * @param  list<string>  $chars
     */
    private static function stripChars(string $text, array $chars): string
    {
        $quoted = implode('', array_map(static fn (string $c): string => preg_quote($c, '/'), $chars));

        return preg_replace('/^['.$quoted.']+|['.$quoted.']+$/u', '', $text) ?? $text;
    }
}
