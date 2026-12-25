<?php

namespace App\Services\Madad\KeyFacts;

/**
 * Reads the key facts of one line. The same rules as the reader of the relay and the desktop (services/madad-core); every
 * reader passes the shared table key_facts.json. It only reads: it never changes a word that was heard.
 *
 * @phpstan-type Look array{0: string, 1: int|float, 2: bool}
 * @phpstan-type NumberRead array{value: int|float, next: int, also: list<array{0: string, 1: int|float}>, size: int|float, range: int|float, bare: bool}
 * @phpstan-type Got array{0: Fact|null, 1: int}|null
 */
final class Reader
{
    private const TEEN_FIRST = ['احد', 'احدي', 'اثنا', 'اثني', 'اثنتا', 'اثنتي', 'ثنتا'];

    private const ORDINAL = ['st', 'nd', 'rd', 'th'];

    private const PRICES = ['amount', 'number', 'percent'];

    /** A comma, a full stop or another mark that ends a part of a sentence. */
    private const MARK = '/[,،.!?؟;؛:۔]/u';

    public readonly string $lang;

    /** @var list<Token> */
    public readonly array $toks;

    private readonly Book $b;

    private readonly int $n;

    /** The token after the last fact. */
    private int $used = 0;

    /** @var array<int, Look|null> */
    private array $looks = [];

    /** @var array<int, NumberRead|null> */
    private array $numbers = [];

    public function __construct(public readonly string $text, string $lang)
    {
        $this->lang = Book::language($lang);
        $this->b = Book::for($lang);
        $this->toks = Text::tokens($text, $this->lang);
        $this->n = count($this->toks);
    }

    private function word(int $i): string
    {
        return $this->toks[$i]->word ?? '';
    }

    private static function small(string $word): bool
    {
        return $word === 'a' || $word === 'an';
    }

    /** The word stands right behind the one before: nothing but a space between. */
    private function joined(int $i): bool
    {
        return isset($this->toks[$i]) && Text::strip($this->toks[$i]->gap) === '';
    }

    /** @return array{0: mixed, 1: int}|null */
    private function at(string $list, int $i, bool $strip = false): ?array
    {
        return $this->b->at($list, $this->toks, $i, $strip);
    }

    /** @param  list<string>  $lists */
    private function isAny(array $lists, int $i, bool $strip = false): bool
    {
        return array_any($lists, fn (string $list): bool => $this->at($list, $i, $strip) !== null);
    }

    // ---- one word -> what it can be inside a number

    /**
     * What a word can be inside a number: digits, value, teen, hundred, hundreds, scale, dual, joined, times, part, less,
     * before_part, half, quarter, point, and or small; its number; and whether "and" was written inside it (وخمسين).
     *
     * @return Look|null
     */
    public function look(int $i): ?array
    {
        if (! array_key_exists($i, $this->looks)) {
            $this->looks[$i] = isset($this->toks[$i]) ? $this->lookUp($i, $this->toks[$i]) : null;
        }

        return $this->looks[$i];
    }

    /** @return Look|null */
    private function lookUp(int $i, Token $t): ?array
    {
        if (Text::startsWithDigit($t->word)) {
            return ['digits', 0, false];
        }
        if ($this->at('percent', $i) !== null) { // بالمية is "percent", not "with a hundred"
            return null;
        }
        foreach ($this->lists($i) as $l) {
            if ($l->otherEnd !== [] && isset($l->otherEnd[Words::ending($t->word, $t->text)])) {
                return null; // ہم کل ملیں گے
            }
            $forms = [['', $t->word], ...($l->lang === 'ar' ? Text::arabicPrefixes($t->word) : [])];
            foreach ($forms as [$front, $w]) {
                if (($k = $this->find($l, $front, $w, $i)) !== null) {
                    return $k;
                }
            }
            foreach ($forms as [$front, $w]) {
                $slip = $l->slip($w);
                if ($slip !== null && ($k = $this->find($l, $front, $slip, $i)) !== null) {
                    return $k;
                }
            }
        }

        return self::small($t->word) ? ['small', 0, false] : null;
    }

    /**
     * The word lists a word is looked up in.
     *
     * @return non-empty-list<Words>
     */
    private function lists(int $i): array
    {
        if (! $this->toks[$i]->latin) {
            return [$this->b->words];
        }

        return in_array($this->lang, ['ar', 'ur', 'en'], true) ? [$this->b->en] : [$this->b->words, $this->b->en];
    }

    /**
     * One form of word [$i] in one list; [$front] is what Arabic wrote in front of it.
     *
     * @return Look|null
     */
    private function find(Words $l, string $front, string $w, int $i): ?array
    {
        $and = str_starts_with($front, 'و');
        if (str_ends_with($front, 'ال') && Text::same($l->value[$w] ?? null, 1)) {
            return null; // الوحدة = the unit, الواحد = each one
        }
        if ($l->lang === 'ar' && in_array($w, self::TEEN_FIRST, true) && in_array($this->word($i + 1), ['عشر', 'عشره'], true)) {
            return ['teen', str_starts_with($w, 'احد') ? 11 : 12, $and];
        }
        $v = $l->value[$w] ?? null;
        if ($v !== null) {
            return ['value', $v, $and];
        }
        foreach (['hundreds' => $l->hundreds, 'scale' => $l->scale, 'dual' => $l->dual, 'joined' => $l->joined, 'times' => $l->times, 'part' => $l->partAfter] as $kind => $table) {
            if (isset($table[$w])) {
                return [$kind, $table[$w], $and];
            }
        }
        if (isset($l->hundred[$w]) && (! isset($l->hundredAfter[$w]) || $this->afterNumber($i, $l))) {
            return ['hundred', 100, $and];
        }
        if ($front !== '') {
            return null;
        }
        if (isset($l->beforeScale[$w]) && in_array($this->look($i + 1)[0] ?? '', ['hundred', 'scale'], true)) {
            return ['value', $l->beforeScale[$w], false];
        }
        if (isset($l->scaleBeforeMoney[$w]) && $this->afterNumber($i, $l)
            && ($this->at('currency', $i + 1) !== null || in_array($this->look($i + 1)[0] ?? '', ['value', 'digits'], true))) {
            return ['scale', $l->scaleBeforeMoney[$w], false];
        }
        if (isset($l->prefixPart[$w])) {
            // ساڑھی with another last letter is a sari, ساری is "all"
            return $l->lang === 'ur' && preg_match('/[یي]$/u', $this->toks[$i]->text) ? null : ['before_part', $l->prefixPart[$w], false];
        }

        return match (true) {
            isset($l->less[$w]) => ['less', 0, false],
            isset($l->half[$w]) => ['half', 0.5, false],
            isset($l->quarter[$w]) => ['quarter', 0.25, false],
            isset($l->point[$w]) => ['point', 0, false],
            isset($l->and[$w]) => ['and', 0, false],
            default => null,
        };
    }

    /** The word before is a number, with nothing but a space between. */
    private function afterNumber(int $i, Words $l): bool
    {
        $word = $this->word($i - 1);

        return $i > 0 && $this->joined($i) && (Text::startsWithDigit($word) || isset($l->value[$word]) || isset($l->beforeScale[$word]));
    }

    /** A number word that is often an ordinary word: "one", ألف, دو. */
    public function isWeak(int $i): bool
    {
        $l = $this->lists($i)[0];
        $word = $this->toks[$i]->word;
        $forms = [$word, ...($l->lang === 'ar' ? array_column(Text::arabicPrefixes($word), 1) : [])];

        return array_any($forms, static fn (string $w): bool => isset($l->weak[$w]) || isset($l->weak[$l->slip($w) ?? '']));
    }

    // ---- a whole number phrase

    /**
     * The number that starts at token [$i]: its value, the token after it, other readings of the same words ("nine fifty"
     * = 950 or 9:50), the scale of its last part, what the first number of a range takes from it (1000 in "5 to 10,000"),
     * and whether it began with a scale: nothing readable stood in front of "thousand".
     *
     * @return NumberRead|null
     */
    public function number(int $i): ?array
    {
        if (! array_key_exists($i, $this->numbers)) {
            $this->numbers[$i] = $this->readNumber($i);
        }

        return $this->numbers[$i];
    }

    /** @return NumberRead|null */
    private function readNumber(int $i): ?array
    {
        $total = 0;
        $cur = null;
        $lastScale = null;
        $also = [];
        $j = $i;
        $saidAnd = false;
        $hundred = false;
        /** @var array{0: int, 1: int}|null $mark where the part after the last thousand began */
        $mark = null;
        /** @var array{0: int, 1: int|float, 2: int}|null $pair "ten fifteen": where the second number stands, and the first one */
        $pair = null;
        while (true) {
            $k = $this->look($j);
            if ($k === null) {
                $at = $j > $i && ! $saidAnd ? $this->scaleAfterOf($j, $cur) : null;
                if ($at === null) {
                    break;
                }
                $j = $at; // three quarters of a million

                continue;
            }
            [$kind, $v] = $k;
            $and = $k[2] || $saidAnd;
            if ($j > $i && ! $this->mayJoin($j, $cur === null ? $lastScale : null)) {
                break;
            }
            if ($j > $i && $cur === null && ! $and && $kind !== 'and' && ! $this->goesOn($j, $lastScale)) {
                break;
            }
            $next = $this->look($j + 1);
            $nextKind = $next[0] ?? '';
            if ($kind === 'and') {
                if (($total == 0 && $cur === null) || in_array($nextKind, ['', 'and', 'digits', 'before_part'], true)) {
                    break;
                }
                $saidAnd = true;
                $j++;

                continue;
            }
            if ($kind === 'small') { // a hundred, half a million, and a half
                $big = in_array($nextKind, ['hundred', 'scale', 'times'], true);
                if (! ($big || $nextKind === 'half' || $nextKind === 'quarter') || ($cur !== null && $cur != 0.5 && $big)) {
                    break;
                }
                $j++;

                continue;
            }
            // ten fifteen thousand = 10,000 to 15,000; two fifty thousand = 250,000
            if (($kind === 'hundred' || $kind === 'scale') && $cur !== null && $pair !== null && self::isRange($pair[1], $cur - $pair[1] * 100)) {
                [$j, $cur, $keep] = $pair;
                $also = array_slice($also, 0, $keep);
                break;
            }
            [$from, $had, $alsoHad] = [$saidAnd ? $j - 1 : $j, $cur !== null, count($also)];
            $step = 0;
            switch ($kind) {
                case 'digits':
                    $point = $j === $i ? $this->afterPoint($j) : null;
                    $read = $point !== null ? [$point, []] : self::readDigits($this->word($j));
                    if ($read === null || $cur !== null || ($total != 0 && $read[0] >= ($lastScale ?? 0))) {
                        break 2;
                    }
                    [$cur, $more] = $read;
                    array_push($also, ...$more);
                    $step = 1;
                    if ($this->spacedThousands($j)) {
                        $cur = $cur * 1000 + (int) $this->word($j + 1);
                        $step = 2;
                    }
                    $s = $this->toks[$j + 1] ?? null;
                    if ($s !== null && in_array($s->word, ['k', 'm', 'mn', 'bn'], true) && ($s->gap === '' || $s->word === 'k')) {
                        $times = ['k' => 1000, 'm' => 1000000, 'mn' => 1000000, 'bn' => 1000000000][$s->word];
                        if ($lastScale !== null && $times >= $lastScale) {
                            break 2; // 30k, 13k
                        }
                        $total += $read[0] * $times;
                        $cur = null;
                        $lastScale = $times;
                        $step = 2;
                    }
                    break;
                case 'teen':
                    if ($cur === null || Text::mod($cur, 100) == 0) {
                        $cur = ($cur ?? 0) + $v;
                        $step = 2;
                    }
                    break;
                case 'value':
                    if ($cur !== null && $cur >= 100 && $nextKind === 'hundred') {
                        break; // five hundred and six hundred: two numbers, never 506
                    }
                    $gap = Text::strip($this->toks[$j]->gap);
                    $onlySpace = $gap === '' || ($gap === '-' && $v > 12 && $cur !== null && $cur < 20); // two-fifty; not "five-ten", "fifty-fifty"
                    $new = $this->join($cur, $v, $and, $total, $onlySpace);
                    if ($new === null) {
                        break;
                    }
                    if ($cur !== null && $cur < 100 && $new >= 100) {
                        $pair = [$j, $cur, count($also)];
                    }
                    if ($pair !== null) { // nine fifty = 950, 9:50 or 9.50, and so on with "nine forty five"
                        [, $first, $keep] = $pair;
                        $rest = $new - $first * 100;
                        $also = array_slice($also, 0, $keep);
                        if ($first >= 1 && $first <= 12 && $rest < 60) {
                            $also[] = ['time', Text::tidy($first * 60 + $rest)];
                        }
                        $also[] = ['number', Text::tidy($first + $rest / 100)];
                    }
                    $cur = $new;
                    $step = 1;
                    break;
                case 'hundred':
                    if ($cur === null) {
                        $cur = 100;
                        $step = 1;
                    } elseif ($cur > 0 && $cur < 100 && ! $and) {
                        if ($mark !== null && $lastScale !== null && $cur * 100 >= $lastScale) { // ہزار بارہ سو: a thousand to twelve hundred
                            [$j, $keep] = $mark;
                            $cur = null;
                            $also = array_slice($also, 0, $keep);
                            break 2;
                        }
                        $cur *= 100;
                        $step = 1;
                    }
                    break;
                case 'times':
                    if ($total == 0 && ! $and && ($cur === null || $cur < 100)) { // two dozen, half a dozen, a dozen
                        $cur = ($cur ?? 1) * $v;
                        $step = 1;
                    }
                    break;
                case 'hundreds':
                    if ($cur === null) {
                        $cur = $v;
                        $step = 1;
                    }
                    break;
                case 'scale':
                case 'dual':
                case 'joined':
                    $size = match ($kind) {
                        'dual' => Text::floorDiv($v, 2),
                        'joined' => 1000,
                        'scale' => $v,
                    };
                    if ($lastScale === null || $size < $lastScale) {
                        if ($cur === null) {
                            $total += $v;
                            $lastScale = $size;
                            $step = 1;
                        } elseif ($kind === 'scale' && ! $k[2]) {
                            $total += $cur * $v;
                            $cur = null;
                            $lastScale = $size;
                            $step = 1;
                        }
                    } elseif ($cur !== null && $mark !== null) { // ثلاثين ألف، ثلاثطعش ألف: two numbers, never 30013
                        [$j, $keep] = $mark;
                        $cur = null;
                        $saidAnd = false;
                        $also = array_slice($also, 0, $keep);
                        break 2;
                    }
                    break;
                case 'part': // Arabic: خمسة ونص, مليون وربع
                    if ($and && $cur !== null) {
                        $cur += $v;
                        $step = 1;
                    } elseif ($and && $lastScale) {
                        $total += $v * $lastScale;
                        $step = 1;
                    } elseif ($cur === null && $total == 0 && $this->hasThingAfter($j + 1)) {
                        $cur = $v;
                        $step = 1;
                    }
                    break;
                case 'less': // Arabic: خمسة إلا ربع, ألف إلا خمسين
                    if ($next !== null && $nextKind === 'part' && $cur !== null) {
                        $cur -= $next[1];
                        $step = 2;
                    } elseif ($next !== null && ($nextKind === 'value' || $nextKind === 'hundred') && ($cur !== null || $total != 0)) {
                        if ($i > 0 && $this->at('clock_before', $i - 1) !== null) {
                            $cur = ($cur ?? 0) - $next[1] / 60;
                        } else {
                            $total += ($cur ?? 0) - $next[1];
                            $cur = 0;
                        }
                        $step = 2;
                    }
                    break;
                case 'before_part': // Urdu: سوا, ساڑھے, پونے
                    if ($cur === null && $next !== null) {
                        $digits = $nextKind === 'digits' ? self::readDigits($this->word($j + 1)) : null;
                        if ($nextKind === 'value' && $next[1] >= 1) {
                            $cur = $next[1] + $v;
                            $step = 2;
                        } elseif ($digits !== null) {
                            $cur = $digits[0] + $v;
                            $step = 2;
                        } elseif (($nextKind === 'hundred' || $nextKind === 'scale') && $v != 0.5) {
                            $cur = 1 + $v;
                            $step = 1;
                        }
                    }
                    $alone = $this->lists($j)[0]->prefixAlone[$this->word($j)] ?? null;
                    if ($cur === null && $alone !== null && ($this->hasThingAfter($j + 1) || $this->at('clock_after', $j + 1) !== null)) {
                        $cur = $alone; // سوا بجے = 1:15, پون گھنٹہ = 45 minutes
                        $step = 1;
                    }
                    break;
                case 'half':
                case 'quarter':
                    if ($kind === 'quarter' && ! $and && in_array($cur, [1, 2, 3], false)) {
                        $cur *= 0.25; // three quarters
                        $step = 1;
                    } elseif ($cur !== null && $and) {
                        $cur += $v;
                        $step = 1;
                    } elseif ($cur === null && $total != 0 && $and) {
                        if ($lastScale !== null) {
                            $total += $v * $lastScale;
                            $step = 1;
                        }
                    } elseif ($cur === null && $total == 0 && $this->hasThingAfter($j + 1)) {
                        $cur = $v;
                        $step = 1;
                    }
                    break;
                case 'point':
                    if ($cur === null && ($j !== $i || ($i > 0 && $this->b->has('point_not_after', $this->word($i - 1))))) {
                        break;
                    }
                    [$tail, $count] = $this->afterSpokenPoint($j + 1);
                    if (Text::allDigits($tail) && ($cur !== null || $this->hasUnitAfter($j + 1 + $count))) {
                        $cur = ($cur ?? 0) + (float) ('0.'.$tail);
                        $step = 1 + $count;
                    }
                    break;
            }
            if ($step === 0) {
                break;
            }
            if (! $had && $cur !== null && $lastScale !== null) {
                $mark = [$from, $alsoHad];
            }
            $hundred = $kind === 'hundred' || $kind === 'hundreds';
            $saidAnd = false;
            $j += $step;
        }
        if ($saidAnd) {
            $j--;
        }
        if ($cur !== null && $this->word($j) === 'k' && in_array($this->toks[$j]->gap, ['', ' '], true)) {
            if ($pair !== null && self::isRange($pair[1], $cur - $pair[1] * 100)) {
                [$j, $cur, $keep] = $pair; // ten fifteen K
                $also = array_slice($also, 0, $keep);
            } else {
                $total += $cur * 1000; // five hundred K
                $cur = null;
                $lastScale = 1000;
                $j++;
            }
        }
        if ($j === $i || ($cur === null && $total == 0)) {
            return null;
        }
        $value = Text::tidy($total + ($cur ?? 0));
        $size = $cur === null ? ($lastScale ?: 1) : 1;
        $first = $this->look($i)[0] ?? '';
        $round = static fn (int $s): bool => $value >= $s && Text::mod($value, $s) == 0;

        return [
            'value' => $value,
            'next' => $j,
            'also' => $also,
            'size' => $size,
            'range' => match (true) {
                $cur === null => $size,
                $hundred && $total == 0 => 100,
                $first === 'digits' && $j === $i + 1 && $round(1000) => $round(1000000) ? 1000000 : 1000,
                default => 1,
            },
            'bare' => $first === 'scale' || $first === 'hundred',
        ];
    }

    /** "ten fifteen", "thirty forty": two ends of a range, and not one number. */
    private static function isRange(int|float $first, int|float $second): bool
    {
        return $first < $second && $second <= 2 * $first;
    }

    /**
     * The digits said one by one behind a spoken point ("point seven five"), and how many words they take.
     *
     * @return array{0: string, 1: int}
     */
    private function afterSpokenPoint(int $j): array
    {
        $tail = '';
        for ($count = 0; ($d = $this->look($j + $count)) !== null; $count++) {
            $digit = $d[0] === 'digits' || ($d[0] === 'value' && Text::isWhole($d[1]) && $d[1] < 100);
            if (! $digit || preg_match('/[,،.?!]/u', $this->toks[$j + $count]->gap)) {
                break;
            }
            $tail .= $d[0] === 'value' ? Text::str($d[1]) : $this->word($j + $count);
        }

        return [$tail, $count];
    }

    /** "three quarters of a million", "a couple of thousand": where the million stands. */
    private function scaleAfterOf(int $j, int|float|null $cur): ?int
    {
        if ($this->word($j) !== 'of' || ! (($cur !== null && $cur < 1) || $this->word($j - 1) === 'couple')) {
            return null;
        }
        $at = self::small($this->word($j + 1)) ? $j + 2 : $j + 1;

        return in_array($this->look($at)[0] ?? '', ['hundred', 'scale'], true) ? $at : null;
    }

    /** ".75": digits right behind a point that has nothing in front of it. */
    private function afterPoint(int $j): ?float
    {
        $t = $this->toks[$j];
        if (! Text::allDigits($t->word) || ! preg_match('/(?:^|(.))[.٫]$/us', $t->gap, $m)) {
            return null;
        }
        $before = $m[1] ?? '';

        return ($before === '' ? $j === 0 : Text::strip($before) === '') ? (float) ('0.'.$t->word) : null;
    }

    /** Money, percent, a time or a thousand stands there. */
    private function hasUnitAfter(int $j): bool
    {
        return ($this->look($j)[0] ?? '') === 'scale' || $this->isAny(['percent', 'currency', 'duration'], $j);
    }

    /**
     * After a thousand: does the next part belong to the same number? With an "and" it does. Without one, a comma lets only
     * a part of a hundred or more go on ("one million, two hundred thousand"), and Arabic needs the "and" after a comma and
     * before a single digit (ألفين ثلاثة = two or three thousand).
     */
    private function goesOn(int $j, int|float|null $lastScale): bool
    {
        if ($lastScale === null) {
            return true;
        }
        $arabic = $this->lang === 'ar' && ! $this->toks[$j]->latin;
        if (preg_match('/[,،]/u', $this->toks[$j]->gap)) {
            $value = $arabic ? null : ($this->number($j)['value'] ?? null);

            return $value !== null && $value >= 100 && $value < $lastScale;
        }
        $k = $this->look($j);
        $single = $k !== null && $k[0] === 'value' && $k[1] < 10;

        return ! $arabic || ! $single || in_array($this->look($j + 1)[0] ?? '', ['hundred', 'scale'], true);
    }

    /** "15 000": one to three digits, one space, then three digits that end in 00. */
    private function spacedThousands(int $j): bool
    {
        [$a, $b] = [$this->word($j), $this->word($j + 1)];

        return Text::allDigits($a) && strlen($a) <= 3 && $a[0] !== '0' && Text::allDigits($b) && strlen($b) === 3 && str_ends_with($b, '00')
            && in_array($this->toks[$j + 1]->gap, [' ', "\u{a0}", "\u{202f}"], true);
    }

    /** Can [$v] follow [$cur] inside one number? The number they make, or null. */
    private function join(int|float|null $cur, int|float $v, bool $and, int|float $total, bool $onlySpace): int|float|null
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
        $ones = $low >= 1 && $low <= 9;
        if ($this->lang === 'ar' && $ones && $v == 10 && ! $and) {
            return $cur + 10; // ثلاثة عشر
        }
        if ($this->lang === 'ar' && $ones && $v >= 20 && $v <= 90 && Text::mod($v, 10) == 0 && $and) {
            return $cur + $v; // خمسة وعشرين
        }
        if ($low >= 20 && $low <= 90 && Text::mod($low, 10) == 0 && $v >= 1 && $v <= 9 && ! $and && $this->isEnglishPair($v)) {
            return $cur + $v; // twenty five
        }
        $tens = $cur >= 30 && Text::mod($cur, 10) == 0 && ($v == $cur || $v == $cur + 10); // fifty fifty, thirty forty
        if ($this->lang === 'en' && $cur >= 1 && $cur <= 99 && $v >= 10 && $v <= 99 && ! $and && $total == 0 && $onlySpace && ! $tens) {
            return $cur * 100 + $v; // nine fifty, twenty twenty six
        }

        return null;
    }

    private function isEnglishPair(int|float $v): bool
    {
        return $this->lang === 'en' || (in_array($this->lang, ['ur-Latn', 'ar', 'ur'], true)
            && array_any($this->toks, fn (Token $t): bool => $t->latin && Text::same($this->b->en->value[$t->word] ?? null, $v)));
    }

    private function mayJoin(int $j, int|float|null $afterScale = null): bool
    {
        $gap = $this->toks[$j]->gap;
        if ($gap === '' || $gap === ' ') {
            return true;
        }
        if (preg_match('#[.?!؟;؛:/\n۔…()—]| -#u', $gap)) {
            return false;
        }

        return $afterScale || ! preg_match('/[,،]/u', $gap);
    }

    /** "half" and ربع count only in front of a million, a percent, an hour or money. */
    private function hasThingAfter(int $j): bool
    {
        while (self::small($this->word($j))) {
            $j++;
        }

        return in_array($this->look($j)[0] ?? '', ['scale', 'hundred', 'times'], true) || $this->scaleAfterOf($j, 0.5) !== null
            || $this->isAny(['duration', 'percent', 'currency'], $j);
    }

    // ---- the whole line

    /** @return list<Fact> */
    public function facts(): array
    {
        return $this->factsAndWeak()[0];
    }

    /**
     * The facts of the line, and apart from them the weak ones: words such as "one", ألف or دو that stood alone.
     *
     * @return array{0: list<Fact>, 1: list<Fact>}
     */
    public function factsAndWeak(): array
    {
        $this->used = 0;
        $out = [];
        $weak = [];
        $i = 0;
        while ($i < $this->n) {
            $t = $this->toks[$i];
            if ($i > 0 && $t->gap === '' && Text::startsWithDigit($t->word) && $this->toks[$i - 1]->latin && $this->at('currency', $i - 1) === null) {
                $i++; // Q1, B2B, v2

                continue;
            }
            $last = $out === [] ? null : $out[count($out) - 1];
            $got = $this->skipPhrase($i) ?? $this->perWord($i, $last) ?? $this->perAfterAmount($i, $last) ?? $this->clockWords($i)
                ?? $this->namedDay($i) ?? $this->dualWord($i) ?? $this->numberFact($i, $last) ?? $this->noWord($i);
            if ($got === null) {
                $i++;

                continue;
            }
            [$f, $next] = $got;
            if ($f !== null) {
                if ($f->start < 0) {
                    $f->start = $t->start - ($this->afterPoint($i) === null ? 0 : 1);
                }
                $v = in_array($f->kind, self::PRICES, true) ? Text::number($f->value) : null;
                if ($v !== null && $v > 0 && ($from = $this->belowZero($i)) !== null) {
                    $f->value = -$v;
                    $f->start = min($f->start, $from);
                    $f->also = [];
                }
                // "one lakh pachas... thousand": the number in front is a part of what nobody can read
                while ($out !== [] && $out[count($out) - 1]->start >= $f->start) {
                    array_pop($out);
                }
                $f->end = $this->toks[max($next, 1) - 1]->end;
                $f->text = $this->slice($f->start, $f->end);
                if ($f->weak) {
                    $weak[] = $f;
                } else {
                    $out[] = $f;
                }
                $this->used = $next;
            }
            $i = max($next, $i + 1);
        }
        $this->shareRange($out);
        $facts = [];
        foreach ($out as $f) {
            $v = Text::number($f->value);
            if ($f->maybe && $f->kind === 'number' && $v !== null && $v < 100) {
                $f->weak = true;
                $weak[] = $f;

                continue;
            }
            $f->maybe = $f->maybe && $f->kind === 'per'; // "two" got its thousand or its days from the number behind it
            $facts[] = $f;
        }

        return [$facts, $weak];
    }

    private function slice(int $from, int $to): string
    {
        return $to > $from ? mb_substr($this->text, $from, $to - $from, 'UTF-8') : '';
    }

    /** "minus five percent", "-5%": below zero, and where it begins. Not "ten minus two", not "10 -15". */
    private function belowZero(int $i): ?int
    {
        $number = fn (int $n): bool => $n > 0 && (Text::startsWithDigit($this->word($n - 1)) || $this->look($n - 1) !== null);
        $t = $this->toks[$i];
        if (preg_match('/(?:^|(.))[-\x{2212}]$/us', $t->gap, $m)) {
            $before = $m[1] ?? '';
            $open = $before === '' ? $i === 0 : Text::strip($before) === '';

            return $open && Text::startsWithDigit($t->word) && ! $number($i) ? $t->start - 1 : null;
        }
        $said = $i > 0 && $this->joined($i) && array_any($this->lists($i - 1), fn (Words $l): bool => isset($l->minus[$this->word($i - 1)]));

        return $said && ! $number($i - 1) ? $this->toks[$i - 1]->start : null;
    }

    /** @return Got */
    private function skipPhrase(int $i): ?array
    {
        $hit = $this->b->words->skip->at($this->toks, $i) ?? $this->b->en->skip->at($this->toks, $i);

        return $hit === null ? null : [null, $i + $hit[1]];
    }

    /**
     * 500 a month and 500 a year are not the same price.
     *
     * @return Got
     */
    private function perWord(int $i, ?Fact $last): ?array
    {
        $price = $last !== null && in_array($last->kind, self::PRICES, true) ? $last : null;
        if ($price !== null && Text::strip($this->toks[$i]->gap) === '/' && $price->end === $this->toks[$i - 1]->end
            && ($hit = $this->at('duration', $i)) !== null) { // $500/month
            return [new Fact('per', $hit[0]), $i + $hit[1]];
        }
        $hit = $this->at('per', $i);
        if ($hit === null || (self::small($this->word($i)) && ($price === null || $this->toks[$i]->start - $price->end > 1))) {
            return null;
        }
        // مہینے کے: not in "by the end of this month"
        if ($hit[1] > 1 && str_starts_with($this->lang, 'ur')
            && ($this->b->has('per_not_before_word', $this->word($i + $hit[1])) || $this->b->has('per_not_after_word', $this->word($i - 1)))) {
            return null;
        }

        return [new Fact('per', $hit[0]), $i + $hit[1]];
    }

    /**
     * ألفين ريال في الشهر, بیس ہزار روپے مہینہ: only right after an amount, and not before "next", "in" or a number.
     *
     * @return Got
     */
    private function perAfterAmount(int $i, ?Fact $last): ?array
    {
        if ($last === null || ! in_array($last->kind, self::PRICES, true) || $this->toks[$i]->start - $last->end > 2 || ! $this->joined($i)) {
            return null;
        }
        $hit = $this->at('per_after_amount', $i);
        $next = $i + ($hit[1] ?? 0);
        if ($hit === null || $this->b->has('per_not_before', $this->word($next)) || $this->number($next) !== null) {
            return null;
        }

        return [new Fact('per', $hit[0], maybe: true), $next];
    }

    /** @return Got */
    private function noWord(int $i): ?array
    {
        $skip = $this->at('not_skip', $i);
        if ($skip !== null) {
            return [null, $i + $skip[1]];
        }
        $w = $this->word($i);
        if ($this->b->has('not', $w) || $this->b->has('not_joined', $w)) {
            $reply = $this->isReply($i);

            return [new Fact('not', 'not', soft: ! $reply && $this->maybeNoPartner($i), reply: $reply), $i + 1];
        }
        if ($this->lang === 'ar' && preg_match('/^[وف](.*)$/us', $w, $m) && $this->b->has('not', $m[1]) && $w !== 'ولا' && $w !== 'ومن') {
            return [new Fact('not', 'not'), $i + 1];
        }

        return null;
    }

    /** "No, we can deliver", "لا، ما نقدر", "لا ما نقدر": a no that answers, not the "not" of the sentence. */
    private function isReply(int $i): bool
    {
        if (! $this->b->has('reply_no', $this->word($i))) {
            return false;
        }
        $next = $this->toks[$i + 1] ?? null;

        return $next === null || preg_match(self::MARK, $next->gap) || $next->word === $this->word($i)
            || $this->b->has('not', $next->word) || $this->b->has('reply_then', $next->word);
    }

    /**
     * A "not" that the other language may say without one: "I only have" (ما عندي إلا), "until" (جب تک ... نہ), "right?"
     * (مو صح؟), "what is" (ما هو؟), and a لا or نہیں that may be the answer or the "not" of the sentence.
     */
    private function maybeNoPartner(int $i): bool
    {
        $w = $this->word($i);
        $starts = $i === 0 || preg_match(self::MARK, $this->toks[$i]->gap) === 1;
        if (preg_match('/[?؟]'.Text::SPACE.'*$/u', $this->text) && ($i + 3 >= $this->n || ($w === 'ما' && $starts))) {
            return true;
        }
        for ($n = $i + 1; $n < $this->n; $n++) {
            if ($this->b->has('only', $this->word($n)) && $this->look($n - 1) === null) {
                return true;
            }
        }
        for ($n = 0; $n < $i; $n++) {
            if ($this->at('until', $n) !== null) {
                return true;
            }
        }
        if (! $this->b->has('reply_no', $w) || ($this->toks[$i]->latin && $this->lang !== 'ur-Latn')) {
            return false;
        }
        if ($this->lang === 'ar') {
            // لا + a verb is the "not" of the sentence; لا الأحد أفضل may be "no, Sunday is better"
            $next = $this->word($i + 1);

            return str_starts_with($next, 'ال') || mb_strlen($next) < 3 || ! preg_match('/^[تينا]/u', $next);
        }

        return str_starts_with($this->lang, 'ur') && $starts;
    }

    /**
     * Arabic hides a number in the word ending: أسبوعين = two weeks, ريالين = two riyals.
     *
     * @return Got
     */
    private function dualWord(int $i): ?array
    {
        foreach ($this->lang === 'ar' ? ['duration_dual' => 'duration', 'currency_dual' => 'amount'] : [] as $list => $kind) {
            $hit = $this->at($list, $i, true);
            if ($hit !== null) {
                [[$unit, $value], $count] = $hit;
                $half = $this->partAnd($i + $count);

                return [new Fact($kind, Text::tidy($value + ($half ?? 0)), $unit), $i + $count + ($half === null ? 0 : 1)];
            }
        }

        return null;
    }

    /** The part behind a unit: ساعة ونص, مليون ريال ونص. */
    private function partAnd(int $i): int|float|null
    {
        $k = $this->look($i);

        return $k !== null && $k[0] === 'part' && $k[2] ? $k[1] : null;
    }

    /** Behind the word "minutes" when it stands there. */
    private function afterMinutes(int $j): int
    {
        $hit = $this->at('duration', $j);

        return $hit !== null && $hit[0] === 'minute' ? $j + $hit[1] : $j;
    }

    /**
     * الساعة ثلاث ونص, half past three, quarter to five.
     *
     * @return Got
     */
    private function clockWords(int $i): ?array
    {
        $n = $this->at('clock_before', $i) !== null ? $this->number($i + 1) : null;
        if ($n !== null) {
            [$value, $next] = [$n['value'], $n['next']];
            $hour = Text::mod($value, 10);
            $minutes = $value - $hour;
            if ($next === $i + 3 && $hour > 0 && $minutes >= 20 && $minutes < 60 && ($value > 24 || $this->afterMinutes($next) > $next)) {
                return $this->timeFact($hour + $minutes / 60, $this->afterMinutes($next), $i); // الساعة خمس وعشرين دقيقة = 5:20
            }
            if ($value >= 0 && $value <= 24) {
                $k = $this->look($next);
                $more = $k !== null && $k[0] === 'value' && $k[2] ? $this->number($next) : null;
                if ($more !== null && Text::isWhole($more['value']) && $more['value'] < 60) { // الساعة خمس وعشر = 5:10, ثلاث ونص وخمس = 3:35
                    [$value, $next] = [$value + $more['value'] / 60, $more['next']];
                }

                return $this->timeFact($value, $this->afterMinutes($next), $i);
            }
        }
        $part = ['half' => 0.5, 'quarter' => 0.25][$this->word($i)] ?? null;
        $side = ['past' => 1, 'to' => -1][$this->word($i + 1)] ?? null;
        $n = $part !== null && $side !== null ? $this->number($i + 2) : null;

        return $n !== null && $n['value'] >= 1 && $n['value'] <= 12 ? $this->timeFact($n['value'] + $side * $part, $n['next'], $i) : null;
    }

    /**
     * ten past five, twenty to six, پانچ بج کر دس منٹ, پانچ بجنے میں دس منٹ, نو پینتالیس بجے. [$value] is the number at [$i],
     * [$j] the next word.
     *
     * @return Got
     */
    private function minutesAndHour(int $i, int|float $value, int $j): ?array
    {
        if (str_starts_with($this->lang, 'ur') && Text::isWhole($value) && $value >= 1 && $value <= 12 && $this->joined($j)) {
            $m = $this->number($j);
            $clock = $m !== null && Text::isWhole($m['value']) && $m['value'] >= 13 && $m['value'] < 60 ? $this->at('clock_after', $m['next']) : null;
            if ($m !== null && $clock !== null) {
                return $this->timeFact($value + $m['value'] / 60, $m['next'] + $clock[1], $i); // not دس گیارہ بجے, "ten or eleven"
            }
        }
        foreach (['past_ur' => 1, 'to_ur' => -1] as $list => $sign) {
            $hit = $value >= 1 && $value <= 24 ? $this->at($list, $j) : null;
            $m = $hit === null ? null : $this->number($j + $hit[1]);
            if ($m !== null && $m['value'] < 60) {
                return $this->timeFact($value + $sign * $m['value'] / 60, $this->afterMinutes($m['next']), $i);
            }
        }
        $k = $this->afterMinutes($j);
        if (! ($this->toks[$k]->latin ?? false) || ! Text::isWhole($value) || $value < 1 || $value >= 60) {
            return null;
        }
        $word = $this->word($k);
        $hour = $this->number($k + 1);
        if ($hour === null || ! Text::isWhole($hour['value']) || $hour['value'] < 1 || $hour['value'] > 12 || $this->hasUnitAfter($hour['next'])) {
            return null;
        }
        $five = Text::mod($value, 5) == 0;
        if ($word === 'past' || ($five && $this->b->has('past', $word))) {
            return $this->timeFact($hour['value'] + $value / 60, $hour['next'], $i);
        }
        // "five to ten" is a range, "at five to ten" and "ten to five" are not
        if ($five && $value < 30 && $this->b->has('to', $word) && ($value > $hour['value'] || $this->word($i - 1) === 'at')) {
            return $this->timeFact($hour['value'] - $value / 60, $hour['next'], $i);
        }

        return null;
    }

    /** @return array{0: string, 1: int}|null */
    private function partOfDay(int $n): ?array
    {
        return $this->at('pm', $n) ?? $this->at('am', $n);
    }

    /** @return array{0: Fact, 1: int} */
    private function timeFact(int|float $hours, int $j, int $i): array
    {
        $minutes = Text::roundHalfEven($hours * 60);
        $half = null;
        // صبح نو بجے: the part of the day directly before, when no other fact has used it
        for ($back = 1; $back <= 2 && $half === null; $back++) {
            $hit = $i >= $back + $this->used ? $this->partOfDay($i - $back) : null;
            $half = $hit !== null && $hit[1] === $back ? $hit[0] : null;
        }
        $comma = false;
        for ($n = $j; $half === null && $n < min($j + 3, $this->n); $n++) {
            $gap = $this->toks[$n]->gap;
            $comma = $comma || preg_match('/[,،]/u', $gap);
            if ($this->b->has('not', $this->word($n)) || preg_match('/[.;؛?؟!۔\n]/u', $gap)) {
                break; // نو بجے نہیں، رات دس بجے
            }
            $hit = $this->partOfDay($n);
            if ($hit === null) {
                continue;
            }
            $next = $n + $hit[1];
            if (($n > $j || $comma) && ($this->number($next) !== null || $this->at('clock_before', $next) !== null)) {
                break; // it belongs to the next hour
            }
            $half = $hit[0];
            $j = $next;
            break;
        }
        for ($back = 1; $back <= 3 && $half === null; $back++) { // شام کو پانچ بجے
            $half = $i >= $back ? ($this->partOfDay($i - $back)[0] ?? null) : null;
        }
        if ($minutes >= 13 * 60) {
            $minutes -= 12 * 60;
            $half = 'pm';
        }

        return [new Fact('time', $minutes, $half), $j];
    }

    /** @return Got */
    private function namedDay(int $i): ?array
    {
        foreach (['before', 'after'] as $list) { // بعد العصر, after Eid
            $rel = $this->at($list, $i);
            foreach ($rel === null ? [] : ['prayer', 'event'] as $kind) {
                $hit = $this->at($kind, $i + $rel[1]);
                if ($hit !== null) {
                    return [new Fact($kind, $hit[0], $rel[0]), $i + $rel[1] + $hit[1]];
                }
            }
        }
        foreach (str_starts_with($this->lang, 'ur') ? ['prayer', 'event'] : [] as $kind) { // عصر کے بعد, eid se pehle
            $hit = $this->at($kind, $i);
            foreach ($hit === null ? [] : ['before', 'after'] as $list) {
                $rel = $this->at($list, $i + $hit[1]);
                if ($rel !== null) {
                    return [new Fact($kind, $hit[0], $rel[0]), $i + $hit[1] + $rel[1]];
                }
            }
        }
        $hit = $this->at('event', $i);
        if ($hit !== null && ($hit[0] === 'ramadan' || $this->isEventNear($i, $hit[1]))) {
            return [new Fact('event', $hit[0]), $i + $hit[1]];
        }
        $hit = $this->at('day', $i);
        if ($hit !== null) {
            $total = $hit[0] === 'kal' && $this->isTotal($i + $hit[1]);

            return [new Fact('day', $hit[0], twoMeanings: Lists::all()->twoMeanings[$hit[0]] ?? [], weak: $total), $i + $hit[1]];
        }
        $weekday = $this->at('weekday', $i, $this->lang === 'ar' && preg_match('/^[وبلف]/u', $this->word($i)) === 1);
        if ($weekday !== null && ! $this->isDayNumber($i + $weekday[1])) {
            return [new Fact('weekday', $weekday[0]), $i + $weekday[1]];
        }
        if ($this->b->has('saturday', $this->word($i)) && $this->b->has('saturday_then', $this->word($i + 1)) && ! $this->b->has('saturday_not_after', $this->word($i - 1))) {
            return [new Fact('weekday', 'saturday', twoMeanings: ['week', 'saturday']), $i + 2]; // ہفتے کو, ہفتے تک: on Saturday, and perhaps the week
        }
        $hit = $this->at('month', $i);

        return $hit === null ? null : $this->monthFact($i, $hit[0], $i + $hit[1]);
    }

    /**
     * A month, with its day when one follows: "October 4th", "January 15, 2027".
     *
     * @return array{0: Fact, 1: int}
     */
    private function monthFact(int $i, string $month, int $next): array
    {
        if ($this->toks[$i]->latin && isset($this->toks[$next]) && ! str_contains($this->toks[$next]->gap, ',')) {
            $day = $this->ordinal($next);
            if ($day !== null) {
                return $this->withYear($day[0], $month, $day[1]);
            }
            $n = $this->number($next);
            if ($n !== null && self::isDay($n['value'])) {
                return $this->withYear($n['value'], $month, $n['next'] + (in_array($this->word($n['next']), self::ORDINAL, true) ? 1 : 0));
            }
        }

        return [new Fact('month', $month, weak: isset(Lists::all()->monthNeedsDay[$this->word($i)])), $next]; // march, may
    }

    private static function isDay(int|float $v): bool
    {
        return Text::isWhole($v) && $v >= 1 && $v <= 31;
    }

    /** يوم اثنين وعشرين is the 22nd, يوم اثنين مايو the 2nd of May; يوم الاثنين is Monday. */
    private function isDayNumber(int $n): bool
    {
        if ($this->lang !== 'ar' || str_starts_with($this->word($n - 1), 'ال')) {
            return false;
        }
        $k = $this->look($n);

        return ($k !== null && $k[2] && $k[0] === 'value' && $k[1] >= 20) || $this->at('month', $n) !== null;
    }

    /** "during Eid", عید پر: a date. "Eid Mubarak" is not. */
    private function isEventNear(int $i, int $count): bool
    {
        $after = $this->word($i + $count);

        return ! $this->b->has('event_not_before', $after) && ($this->b->has('event_after', $this->word($i - 1)) || $this->b->has('event_before', $after));
    }

    /** کل رقم ساڑھے چار لاکھ: kul, "in total", written like kal. */
    private function isTotal(int $j): bool
    {
        return $this->b->has('total_always', $this->word($j)) || ($this->b->has('total_before_number', $this->word($j)) && $this->number($j + 1) !== null);
    }

    /**
     * 15 January 2027: the year is the unit.
     *
     * @return array{0: Fact, 1: int}
     */
    private function withYear(int|float $day, string $month, int $j): array
    {
        $year = $this->number($j);
        $said = $year !== null && Text::isWhole($year['value']) && $year['value'] >= 1990 && $year['value'] <= 2100;

        return [new Fact('date', Text::str($day).'-'.$month, $said ? Text::str($year['value']) : null), $said ? $year['next'] : $j];
    }

    /**
     * "zero five five one two..." is a phone or order number: keep the digits, do not add them up.
     *
     * @return Got
     */
    private function spelledCode(int $i): ?array
    {
        $digits = '';
        for ($j = $i; ($k = $this->look($j)) !== null; $j++) {
            if ($k[0] === 'value' && Text::isWhole($k[1]) && $k[1] <= 9 && ! $k[2]) {
                $digits .= Text::str($k[1]);
            } elseif ($k[0] === 'digits' && mb_strlen($this->word($j)) === 1) {
                $digits .= $this->word($j);
            } else {
                break;
            }
        }
        if (strlen($digits) >= 4) {
            return [new Fact('code', $digits), $j];
        }
        $w = $this->word($i);
        if (! Text::allDigits($w)) {
            return null;
        }
        // 055-123-4567, +971 50 123 4567
        $whole = $w;
        $dashed = true;
        for ($j = $i + 1; Text::allDigits($this->word($j)) && strlen($this->word($j)) >= 2 && strlen($this->word($j)) <= 5 && in_array($this->toks[$j]->gap, [' ', '-'], true); $j++) {
            $whole .= $this->word($j);
            $dashed = $dashed && $this->toks[$j]->gap === '-';
        }
        $groups = $j - $i;
        if ($groups > 1 && strlen($whole) >= 9 && strlen($whole) <= 15
            && (($w[0] === '0' && strlen($w) > 1) || str_ends_with($this->toks[$i]->gap, '+') || ($dashed && $groups >= 3))) {
            return [new Fact('code', $whole), $j];
        }
        $money = $this->hasUnitAfter($i + 1) || $this->unitBefore($i) !== null || (str_ends_with($w, '000') && $w[0] !== '0');
        if ((strlen($w) >= 7 || (strlen($w) > 1 && $w[0] === '0')) && ! ($money && strlen($w) < 10)) {
            return [new Fact('code', $w), $i + 1];
        }

        return null;
    }

    /**
     * 15/1/2027, 2027-01-15, 15.01.2027, 15/3: the day and the month, and the year when it was said.
     *
     * @return Got
     */
    private function digitDate(int $i): ?array
    {
        $w = $this->word($i);
        $slash = str_contains($w, '/');
        $dash = fn (int $n): bool => Text::allDigits($this->word($n)) && $this->toks[$n]->gap === '-';
        if ($slash) {
            [$parts, $next] = [explode('/', $w), $i + 1];
        } elseif (substr_count($w, '.') === 2) {
            [$parts, $next] = [explode('.', $w), $i + 1];
        } elseif (Text::allDigits($w) && $dash($i + 1) && $dash($i + 2)) {
            [$parts, $next] = [[$w, $this->word($i + 1), $this->word($i + 2)], $i + 3];
        } else {
            return null;
        }
        $year = static fn (string $x): ?string => match (true) {
            ! Text::allDigits($x) => null,
            strlen($x) === 4 && (int) $x >= 1900 && (int) $x <= 2100 => $x,
            strlen($x) === 2 && $slash => (string) (2000 + (int) $x),
            default => null,
        };
        $date = static function (string $a, string $b): ?string {
            if (! Text::allDigits($a) || ! Text::allDigits($b)) {
                return null;
            }
            [$d, $m] = (int) $b > 12 && (int) $a <= 12 ? [(int) $b, (int) $a] : [(int) $a, (int) $b]; // 1/15/2027

            return $d >= 1 && $d <= 31 && $m >= 1 && $m <= 12 ? "{$d}-{$m}" : null;
        };
        $nothing = $slash ? [null, $next] : null;
        if (count($parts) === 3) {
            [$a, $b, $c] = $parts;
            if (strlen($a) === 4 && $year($a) !== null && $date($c, $b) !== null) {
                return [new Fact('date', $date($c, $b), $year($a)), $next];
            }

            return $date($a, $b) !== null && ($slash || $year($c) !== null) ? [new Fact('date', $date($a, $b), $year($c)), $next] : $nothing;
        }
        // 15/3 is a date, 24/7 and 1/2 are not; 5/3 may be one: it is compared, not listed
        if (count($parts) === 2 && ! in_array($w, ['1/2', '1/3', '1/4', '2/3', '3/4', '24/7'], true) && ($value = $date($parts[0], $parts[1])) !== null) {
            return [new Fact('date', $value, weak: (int) $parts[0] <= 12 && (int) $parts[1] <= 12), $next];
        }

        return $nothing;
    }

    /**
     * يومين ثلاث = two or three days, ألفين ثلاثة = two or three thousand: a bare three after a word that means two. Gives
     * the size of the "two" and its kind and unit.
     *
     * @return array{0: int|float, 1: array{0: string, 1: string|null}|null}|null
     */
    private function afterAPair(int $i, ?Fact $last): ?array
    {
        $k = $this->look($i);
        if ($last === null || $k === null || $this->lang !== 'ar' || ! $this->joined($i) || $k[0] !== 'value' || $k[1] != 3 || $k[2]
            || $last->start !== $this->toks[$i - 1]->start || $last->end !== $this->toks[$i - 1]->end) {
            return null;
        }
        $value = Text::number($last->value);
        if (($this->look($i - 1)[0] ?? '') === 'dual') {
            return $value === null ? null : [$value / 2, null];
        }

        return $value == 2 && in_array($last->kind, ['duration', 'amount'], true) ? [1, [$last->kind, $last->unit]] : null;
    }

    /** The word stands alone in front of [$i]: no other fact used it and no list knows it. */
    private function isUnknownBefore(int $i): bool
    {
        return $i > 0 && $i > $this->used && $this->joined($i) && $this->look($i - 1) === null
            && ! $this->isAny(['currency', 'percent', 'duration', 'per', 'weekday', 'month', 'day', 'prayer', 'event', 'before', 'after', 'maybe_not'], $i - 1, $this->lang === 'ar')
            && ! $this->b->has('not', $this->word($i - 1));
    }

    /** The word before a bare "thousand" looks like an English number in other letters, spelled in a way no list has. */
    private function looksLikeNumber(string $word): bool
    {
        $chars = mb_str_split($word);
        $close = static function (string $x, float $from, int $least) use ($word, $chars): bool {
            if ($x === '' || mb_substr($x, 0, 1) !== mb_substr($word, 0, 1)) {
                return false;
            }
            $y = mb_str_split($x);
            [$n, $m] = [count($chars), count($y)];

            // No row of equal letters is longer than the shorter word.
            return $m >= $least && 2 * min($n, $m) / ($n + $m) >= $from && (new Matcher($chars, $y))->ratio() >= $from;
        };

        return (count($chars) >= 4 && array_any($this->b->words->loan, static fn (string $x): bool => $close($x, 0.75, 1)))
            || (count($chars) >= 5 && array_any(array_keys($this->b->words->value), static fn (int|string $x): bool => $close((string) $x, 0.8, 5)));
    }

    /**
     * Where a number begins that nobody can read whole, although a part of it can be read: سیوون تھاؤزنڈ is no 1000, ساھے تین
     * لاکھ no 300,000, and "one lakh pachs thousand" neither 100,000 nor 1,000.
     */
    private function unreadFrom(int $i, bool $bare, ?Fact $last): ?int
    {
        if (! $this->isUnknownBefore($i)) {
            return null;
        }
        $l = $this->b->words;
        $word = $this->word($i - 1);
        if (isset($l->likeNoNumber[$word])) {
            return null;
        }
        $first = mb_substr($word, 0, 1);
        $near = static fn (int|string $k, int $least): bool => mb_substr((string) $k, 0, 1) === $first && mb_strlen((string) $k) >= $least && Text::oneSlip((string) $k, $word);
        if (mb_strlen($word) >= 4 && array_any(array_keys($l->prefixPart), static fn (int|string $k): bool => $near($k, 5))) {
            return $this->toks[$i - 1]->start;
        }
        if (! $bare) {
            return null;
        }
        $before = $last !== null && $i >= 2 && $last->kind === 'number' && Text::number($last->value) !== null && $last->end === $this->toks[$i - 2]->end && $this->joined($i - 1) ? $last : null;
        if ($this->looksLikeNumber($word)) {
            return $before->start ?? $this->toks[$i - 1]->start;
        }

        return $before !== null && mb_strlen($word) >= 3 && array_any([...array_keys($l->value), ...array_keys($l->hundreds)], static fn (int|string $k): bool => $near($k, 3))
            ? $before->start : null;
    }

    /** @return Got */
    private function numberFact(int $i, ?Fact $last): ?array
    {
        $t = $this->toks[$i];
        $digits = Text::startsWithDigit($t->word);
        $special = ($digits ? $this->digitDate($i) : null) ?? $this->spelledCode($i) ?? $this->arabicDay($i);
        if ($special !== null) {
            return $special;
        }
        if ($digits && preg_match('/^(\d{1,2}):(\d{2})$/', $t->word, $m) && (int) $m[1] <= 24 && (int) $m[2] < 60) {
            return $this->timeFact((int) $m[1] + (int) $m[2] / 60, $i + 1, $i);
        }
        $ordinal = $this->ordinal($i);
        if ($ordinal !== null) {
            return $this->ordinalFact($i, ...$ordinal);
        }
        $n = $this->number($i);
        if ($n === null) {
            return $this->oneUnit($i);
        }
        ['value' => $value, 'next' => $j, 'also' => $also, 'size' => $size, 'range' => $range, 'bare' => $bare] = $n;
        $single = $j === $i + 1;
        $two = $single ? $this->afterAPair($i, $last) : null;
        if ($two !== null) {
            $value = Text::tidy($value * $two[0]);
            $range = $two[0];
        }
        $from = $this->unreadFrom($i, $bare, $last);
        if ($from !== null) {
            return $this->unread($from, $j);
        }
        if ($bare && $i > 0 && $this->joined($i) && array_any($this->lists($i - 1), fn (Words $l): bool => isset($l->vague[$this->word($i - 1)]))) {
            // "a few thousand": compared with what the other ear heard, never listed
            $start = $this->toks[$i - 1]->start;

            return [new Fact('number', $this->slice($start, $this->toks[$j - 1]->end), start: $start, weak: true), $j];
        }
        $time = $this->minutesAndHour($i, $value, $j);
        if ($time !== null) {
            return $time;
        }
        $behind = $j;
        $couple = $this->word($j - 1) === 'couple';
        if ($value < 1 || $couple) { // half a percent, half a riyal, a couple of days
            $k = $this->word($j) === 'of' ? $j + 1 : $j;
            $k = self::small($this->word($k)) ? $k + 1 : $k;
            if ($k > $j && $this->isAny(['percent', 'currency', 'duration'], $k)) {
                $j = $k;
            }
        }
        if (! $this->hasUnitAfter($j)) {
            $clock = array_find($also, static fn (array $a): bool => $a[0] === 'time');
            if ($clock !== null && ($this->isTimeNear($i) || $this->partOfDay($j) !== null)) {
                // "meeting at nine forty five", "nine forty five in the morning"
                [$fact, $next] = $this->timeFact($clock[1] / 60, $j, $i);
                $fact->also = [['number', $value]];

                return [$fact, $next];
            }
            if ($value > 0 && $value <= 12 && in_array($this->lang, ['ar', 'en'], true) && $this->joined($j) && $this->partOfDay($j) !== null) {
                return $this->timeFact($value, $j, $i); // خمسة العصر, ten in the morning
            }
            if ($this->word($i - 1) === 'at' && Text::isWhole($value) && $value >= 1 && $value <= 12) {
                $also[] = ['time', $value * 60]; // "at ten" may be ten o'clock
            }
        }
        $dated = $this->dayOrHour($i, $value, $j);
        if ($dated !== null) {
            return $dated;
        }
        if ($this->at('percent', $j) !== null) {
            return [new Fact('percent', $value, also: $also), $j + $this->at('percent', $j)[1]];
        }
        $unit = $this->at('currency', $j) ?? $this->at('currency', $j, $this->lang === 'ar');
        if ($unit !== null) {
            $half = $this->partAnd($j + $unit[1]); // تسعة دنانير ونص = 9.5, مليون ريال ونص = 1,500,000

            return [
                new Fact('amount', $half === null ? $value : Text::tidy($value + $half * $size), $unit[0], also: $also, size: $range, bare: $bare),
                $j + $unit[1] + ($half === null ? 0 : 1),
            ];
        }
        $k = $j;
        while ($k < $j + 2 && in_array($this->word($k), ['business', 'working', 'calendar', 'full', 'more', 'كامله', 'مكمل'], true)) {
            $k++;
        }
        $unit = isset($this->toks[$k]) && Text::strip($this->toks[$k]->gap) !== '/' ? $this->at('duration', $k) : null;
        if ($unit !== null && ! ($unit[0] === 'week' && in_array($this->word($k + 1), ['كو', 'ko'], true))) {
            $half = $this->partAnd($k + $unit[1]); // ساعة ونص

            return [
                new Fact('duration', Text::tidy($value + ($half ?? 0)), $unit[0], also: $also, soft: $half === null && ($value == 1 || $couple)),
                $k + $unit[1] + ($half === null ? 0 : 1),
            ];
        }
        $front = $this->unitBefore($i);
        if ($front !== null) {
            return [new Fact('amount', $value, $front[0], start: $this->toks[$front[1]]->start, also: $also, size: $range, bare: $bare), $behind];
        }
        if ($two !== null && $two[1] !== null) {
            return [new Fact($two[1][0], $value, $two[1][1]), $behind];
        }
        $fact = new Fact('number', $value, also: $also, size: $range, bare: $bare);
        $correction = $value >= 100 && $i > 0 && $this->b->has('not', $this->word($i - 1)); // مو ألف
        if ($single && ! $correction && $this->isWeak($i)) {
            $k = $this->b->has('range', $this->word($j)) ? $j + 1 : $j;
            $second = isset($this->toks[$k]) && $this->mayJoin($k) ? $this->number($k) : null;
            $fact->weak = $second === null || $second['value'] <= $value;
            $fact->maybe = ! $fact->weak; // دو تین دن: "two" counts only as the start of "two or three days"
        }

        return [$fact, $behind];
    }

    /** "at", or a word like "meeting" up to three words before. */
    private function isTimeNear(int $i): bool
    {
        return $this->word($i - 1) === 'at'
            || array_any([1, 2, 3], fn (int $n): bool => $i >= $n && $this->word($i - $n) !== 'at' && $this->b->has('time_near', $this->word($i - $n)));
    }

    /**
     * A number with what makes it a day or an hour behind it: 13th of May, 5 مايو, 15 تاریخ, نو بجے, 5 pm.
     *
     * @return Got
     */
    private function dayOrHour(int $i, int|float $value, int $j): ?array
    {
        $after = $this->word($j);
        if (in_array($after, self::ORDINAL, true)) {
            $at = $this->word($j + 1) === 'of' ? $j + 2 : $j + 1;
            $month = $this->at('month', $at);

            return $month !== null ? $this->withYear($value, $month[0], $at + $month[1]) : [new Fact('date', Text::str($value)), $j + 1];
        }
        if (! isset($this->toks[$j])) {
            return null;
        }
        if (self::isDay($value)) {
            $month = $this->mayJoin($j) ? $this->at('month', $j) : null;
            if ($month !== null) {
                return $this->withYear($value, $month[0], $j + $month[1]);
            }
            $event = $value <= 30 ? $this->at('event', $j) : null;
            if ($event !== null && $event[0] === 'ramadan') {
                return [new Fact('date', Text::str($value).'-ramadan'), $j + $event[1]];
            }
            if (in_array($after, ['تاريخ', 'tareekh', 'tarikh', 'tareeq'], true)) {
                return [new Fact('date', Text::str($value)), $j + 1];
            }
        }
        $clock = $value > 0 && $value <= 24 ? $this->at('clock_after', $j) : null;
        if ($clock !== null) {
            return $this->timeFact($value, $j + $clock[1], $i);
        }

        return $this->toks[$j]->latin && in_array($after, ['am', 'pm', 'a.m', 'p.m'], true) && $value > 0 && $value <= 12 ? $this->timeFact($value, $j, $i) : null;
    }

    /**
     * يوم 15, تاريخ خمسة مايو: the day of a month.
     *
     * @return Got
     */
    private function arabicDay(int $i): ?array
    {
        if ($this->lang !== 'ar' || ! in_array($this->word($i), ['تاريخ', 'يوم'], true) || $this->word($i + 1) === 'واحد' || $this->at('weekday', $i + 1) !== null) {
            return null;
        }
        $n = $this->number($i + 1);
        if ($n === null || ! self::isDay($n['value'])) {
            return null;
        }
        $month = $this->at('month', $n['next']);

        return $month !== null ? $this->withYear($n['value'], $month[0], $n['next'] + $month[1]) : [new Fact('date', Text::str($n['value'])), $n['next']];
    }

    /**
     * سیوون تھاؤزنڈ روپے: the words themselves are the value, never 1000. With its unit when one follows.
     *
     * @return array{0: Fact, 1: int}
     */
    private function unread(int $from, int $j): array
    {
        $text = $this->slice($from, $this->toks[$j - 1]->end);
        $unit = $this->at('currency', $j) ?? $this->at('currency', $j, $this->lang === 'ar');

        return [new Fact($unit === null ? 'number' : 'amount', $text, $unit[0] ?? null, start: $from), $j + ($unit[1] ?? 0)];
    }

    /**
     * thirteenth, twenty first, السابع, الرابع عشر, الخامس والعشرين: the number and the next token.
     *
     * @return array{0: int|float, 1: int}|null
     */
    private function ordinal(int $i): ?array
    {
        $t = $this->toks[$i] ?? null;
        if ($t === null) {
            return null;
        }
        $l = $t->latin && in_array($this->lang, ['ar', 'ur', 'en'], true) ? $this->b->en : $this->b->words;
        $near = isset($this->toks[$i + 1]) && in_array(Text::strip($this->toks[$i + 1]->gap), ['', '-'], true);
        $next = $this->word($i + 1);
        if ($l->lang === 'en') {
            if (isset($l->ordinal[$t->word])) {
                return [$l->ordinal[$t->word], $i + 1];
            }
            $tens = $l->value[$t->word] ?? null;
            $ones = $l->ordinal[$next] ?? null;

            return $near && $ones !== null && $ones < 10 && ($tens == 20 || $tens == 30) ? [$tens + $ones, $i + 2] : null;
        }
        $v = null;
        foreach ([$t->word, ...($l->lang === 'ar' ? array_column(Text::arabicPrefixes($t->word), 1) : [])] as $w) {
            $v ??= $l->ordinal[$w] ?? self::endedNumber($l, $w);
        }
        if ($v === null) {
            return null;
        }
        if ($l->lang === 'ar' && $near) {
            if ($next === 'عشر' || $next === 'عشره') {
                return [$v + 10, $i + 2];
            }
            foreach (Text::arabicPrefixes($next) as [$front, $w]) {
                $tens = str_starts_with($front, 'و') ? $l->value[$w] ?? null : null;
                if ($tens !== null) {
                    return ($tens == 20 || $tens == 30) && $v < 10 ? [$v + $tens, $i + 2] : [$v, $i + 1];
                }
            }
        }

        return [$v, $i + 1];
    }

    /** پندرہویں: a number word up to 31 with the ending of an ordinal. */
    private static function endedNumber(Words $l, string $w): int|float|null
    {
        foreach ($l->ordinalEnd as $end) {
            $v = str_ends_with($w, $end) ? $l->value[substr($w, 0, -strlen($end))] ?? null : null;
            if ($v !== null) {
                return Text::isWhole($v) && $v <= 31 ? $v : null;
            }
        }

        return null;
    }

    /**
     * An ordinal is a day of a month when the month follows, or in English from "fourth" on, as "13th" is. Anything else
     * ("the first time", السابع) is a weak number.
     *
     * @return array{0: Fact, 1: int}
     */
    private function ordinalFact(int $i, int|float $day, int $after): array
    {
        $link = in_array($this->word($after), ['of', 'من'], true);
        $at = $link ? $after + 1 : $after;
        $month = $day <= 31 ? $this->at('month', $at) : null;
        if ($month !== null && ($link || $this->mayJoin($at))) {
            return $this->withYear($day, $month[0], $at + $month[1]);
        }
        $english = $this->toks[$i]->latin && in_array($this->lang, ['ar', 'ur', 'en'], true);
        if ($english && ! ($after === $i + 1 && isset($this->b->en->ordinalWeak[$this->word($i)]))) {
            return [new Fact('date', Text::str($day)), $after];
        }

        return [new Fact('number', $day, weak: true), $after];
    }

    /**
     * SAR 9,000 or $500 or Rs. 5000 or ريال 500: the currency and its first token.
     *
     * @return array{0: string, 1: int}|null
     */
    private function unitBefore(int $i): ?array
    {
        for ($n = 1; $n <= 3 && $i >= $n + $this->used; $n++) {
            $hit = $this->at('currency', $i - $n);
            if ($hit !== null && $hit[1] === $n && ($this->toks[$i - $n]->latin || $n > 1 || in_array($this->toks[$i - $n]->text, ['$', '€', '£', '₹'], true))
                && ! preg_match('/[,،]/u', $this->toks[$i]->gap)) {
                return [$hit[0], $i - $n];
            }
        }

        return null;
    }

    /**
     * "a week", "an hour and a half", ساعة ونص, "one" left out.
     *
     * @return Got
     */
    private function oneUnit(int $i): ?array
    {
        $a = self::small($this->word($i));
        $hit = $this->at('duration', $a ? $i + 1 : $i);
        if ($hit === null) {
            return null;
        }
        $next = ($a ? $i + 1 : $i) + $hit[1];
        $half = $this->partAnd($next);
        if ($half !== null) {
            return [new Fact('duration', Text::tidy(1 + $half), $hit[0]), $next + 1];
        }
        if ($a && [$this->word($next), $this->word($next + 1), $this->word($next + 2)] === ['and', 'a', 'half']) {
            return [new Fact('duration', 1.5, $hit[0]), $next + 3];
        }
        // لمدة شهر: compared, not listed
        $after = ! $a && $hit[1] === 1 && $this->b->has('one_unit_after', $this->word($i - 1)) && $this->at('weekday', $next) === null;

        return $a || $after ? [new Fact('duration', 1, $hit[0], soft: true, weak: $after), $next] : null;
    }

    /**
     * "15,000" → [15000, []]; "1,50,000" → [150000, []]; "15.000" → [15000, [15]]; "2.5" → [2.5, []].
     *
     * @return array{0: int|float, 1: list<array{0: string, 1: int|float}>}|null
     */
    public static function readDigits(string $word): ?array
    {
        $w = strtr($word, ['٬' => ',', '،' => ',', '٫' => '.']);
        if (preg_match('/^\d{1,3}(?:,\d{2,3})*,\d{3}(?:\.\d+)?$/', $w)) {
            return [Text::tidy(str_replace(',', '', $w)), []];
        }
        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $w)) {
            return [Text::tidy(str_replace('.', '', $w)), substr_count($w, '.') === 1 ? [['number', Text::tidy($w)]] : []];
        }
        if (preg_match('/^(\d{1,3}(?:\.\d{3})+),(\d{1,2})$/', $w, $m)) { // 1.234,56
            return [Text::tidy(str_replace('.', '', $m[1]).'.'.$m[2]), []];
        }
        if (preg_match('/^\d+,\d{1,2}$/', $w)) {
            return [Text::tidy(str_replace(',', '.', $w)), []];
        }

        return preg_match('/^\d+(?:\.\d+)?$/', $w) ? [Text::tidy($w), []] : null;
    }

    /**
     * "10 to 15 thousand", دس پندرہ ہزار, "four to five hundred", "between 5 and 10,000": the first number takes the thousand
     * and the unit of the second. "12 thousand and 15 thousand dollars": only the unit.
     *
     * @param  list<Fact>  $facts
     */
    private function shareRange(array $facts): void
    {
        $digits = static fn (Fact $f): bool => preg_match('/\p{Nd}/u', $f->text) === 1;
        foreach (array_slice($facts, 1) as $n => $b) {
            $a = $facts[$n];
            [$av, $bv] = [Text::number($a->value), Text::number($b->value)];
            if ($a->kind !== 'number' || ! in_array($b->kind, ['number', 'amount', 'percent', 'duration'], true) || $av === null || $bv === null) {
                continue;
            }
            $raw = $this->slice($a->end, $b->start);
            $link = preg_replace('/^[ \-–ـ]+|[ \-–ـ]+$/u', '', $raw) ?? $raw;
            $middle = Text::fold($link, 'ar');
            $size = $b->size ?? 1;
            // "4 10,000 riyal cheques": two numbers in digits with only a space between are a range when they are close
            $apart = $digits($a) && $digits($b) && ! preg_match('/[-–]/u', $raw) && $bv > 3 * $av * $size;
            $and = in_array($middle, ['and', 'و', 'اور', 'aur'], true);
            $joined = ($middle === '' && ! $apart) || $middle === 'ل' || $this->b->has('range', Text::fold($link, $this->lang)) || ($and && $this->isBetween($a->start));
            if (! $joined && ! ($and && $size > 1 && $a->size == $b->size)) {
                continue;
            }
            if ($joined && $size > 1 && $av < $bv / $size && $av < 1000) {
                if (str_contains($b->text, '000') || ($digits($b) && str_contains(Text::fold($b->text, 'ar'), '000'))) {
                    $a->also[] = ['number', $av]; // or five riyals to 10,000
                }
                $av = $a->value = Text::tidy($av * $size);
            }
            if ($b->kind === 'percent' || (($av < $bv || ! $joined || isset(Lists::all()->or[$middle])) && $b->unit !== null && $b->unit !== '')) {
                $a->kind = $b->kind;
                $a->unit = $b->unit;
                $a->soft = $a->soft || ($a->kind === 'duration' && $av == 1 && $bv == 2); // ایک دو دن is "a couple of days" too
            }
        }
    }

    /** "between" or بين is one of the last two words before that place. */
    private function isBetween(int $start): bool
    {
        $from = max(0, $start - 24);
        $words = array_slice(Text::tokens($this->slice($from, $start), 'ar'), -2);

        return array_any($words, static fn (Token $t): bool => isset(Lists::all()->between[$t->word]));
    }

    // ---- for comparing two lines

    /** The line with everything a comparison needs. */
    public function line(): Line
    {
        [$facts, $weak] = $this->factsAndWeak();
        $every = [...$facts, ...$weak];
        usort($every, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);
        $numbers = [];
        $loose = [];
        $maybeNot = null;
        $include = false;
        foreach ($this->toks as $i => $t) {
            $k = $this->look($i)[0] ?? null;
            if (preg_match('/[0-9]/', $t->word)) {
                $numbers[$i] = 'digits';
            } elseif (($k !== null && ! in_array($k, ['digits', 'point', 'and', 'small', 'less'], true)) || $this->ordinal($i) !== null) {
                $numbers[$i] = 'number';
            }
            $loose[$i] = $this->number($i)['value'] ?? null;
            $include = $include || $this->b->has('include', $t->word);
            $hit = $maybeNot === null ? $this->at('maybe_not', $i) : null;
            if ($hit !== null) {
                $end = $this->toks[$i + $hit[1] - 1]->end;
                $maybeNot = new Fact('not', 'not', text: $this->slice($t->start, $end), start: $t->start, end: $end);
            }
        }

        return new Line($this->text, $this->toks, $every, $numbers, $loose, $maybeNot, $include);
    }
}
