<?php

namespace App\Services\Madad\KeyFacts;

/**
 * A line and its translation: every key fact of the one is in the other, wherever it stands. Urdu puts the days before the
 * price where English puts them behind it, so only facts of the same kind and unit keep their order ("500 now and 300
 * later" is not "300 now and 500 later"). A plain hour is the full hour: "الساعة ثلاثة" is "at three", "at 3" and "3:00",
 * not "half past three". A "not" that the other language says without one ("I only have", "wrong", "until") is no doubt.
 */
final class Translation
{
    /** @var list<Doubt> */
    public array $doubts = [];

    public function __construct(string $line, string $translation, string $from, string $to)
    {
        [$a, $b] = [self::read($line, $from), self::read($translation, $to)];
        $hours = [self::plainHours($a, $line, $from), self::plainHours($b, $translation, $to)];
        foreach (KeyFacts::GROUPS as $group) {
            [$x, $weakX] = self::split($a->of($group));
            [$y, $weakY] = self::split($b->of($group));
            array_push($this->doubts, ...self::left($x, $y, self::anywhere($x, $y, $hours), $weakX, $weakY));
        }
        $this->codes($a, $b);
        $this->nots($a, $b);
    }

    /**
     * The facts, and apart from them the weak ones: "one", دو, 5/3.
     *
     * @param  list<Fact>  $facts
     * @return array{0: list<Fact>, 1: list<Fact>}
     */
    private static function split(array $facts): array
    {
        $weak = array_values(array_filter($facts, static fn (Fact $f): bool => $f->weak));

        return [array_values(array_filter($facts, static fn (Fact $f): bool => ! $f->weak)), $weak];
    }

    /** The same kind and the same unit. */
    private static function alike(Fact $x, Fact $y): bool
    {
        return $x->kind === $y->kind && Lists::all()->sameMoney($x->unit, $y->unit);
    }

    private static function read(string $text, string $lang): Line
    {
        $line = (new Reader($text, $lang))->line();
        foreach ($line->every as $f) { // کل is already decided by the verb when it can be; when it cannot, no translation may choose
            if ($f->kind === 'day' && $f->value === 'kal') {
                $f->value = KeyFacts::whichDay($text, $lang) ?? 'kal';
                $f->twoMeanings = [];
            }
        }

        return $line;
    }

    /**
     * A15 and A50, INV-4721 and INV-4271: letters and digits written as one. Only when both texts have such codes: Q1 may
     * become "the first quarter".
     */
    private function codes(Line $a, Line $b): void
    {
        [$x, $y] = [self::codesOf($a), self::codesOf($b)];
        $lost = static fn (array $own, array $other): ?Fact => array_find($own, static fn (Fact $f): bool => ! in_array($f->value, array_column($other, 'value'), true));
        [$first, $second] = [$lost($x, $y), $lost($y, $x)];
        if ($first !== null && $second !== null) {
            $this->doubts[] = new Doubt('code', $first, $second, 'differs');
        }
    }

    /** @return list<Fact> */
    private static function codesOf(Line $line): array
    {
        $out = [];
        for ($i = 0, $count = count($line->toks); $i < $count; $i = $to) {
            $to = $i + 1;
            while ($to < $count && in_array($line->toks[$to]->gap, ['', '-', '/'], true)) {
                $to++;
            }
            $part = array_slice($line->toks, $i, $to - $i);
            $digits = array_filter($part, static fn (Token $t): bool => Text::startsWithDigit($t->word));
            if ($digits !== [] && array_any(array_diff_key($part, $digits), static fn (Token $t): bool => $t->latin)) {
                $code = $line->words('code', $i, $to);
                $code->value = implode('', array_column($part, 'word'));
                if (! array_any($line->every, static fn (Fact $f): bool => $f->kind !== 'not' && $f->start < $code->end && $f->end > $code->start)) {
                    $out[] = $code;
                }
            }
        }

        return $out;
    }

    /** "No, we can deliver" for لا، ما نقدر نسلم: the answer is there, the "not" of the sentence is lost. */
    private function nots(Line $a, Line $b): void
    {
        [$x, $y] = [self::notsOf($a), self::notsOf($b)];
        $first = self::lostNot($x, $y);
        $second = $first === null ? self::lostNot($y, $x) : null;
        if ($first !== null || $second !== null) {
            $this->doubts[] = new Doubt('not', $first, $second, $first !== null ? 'only first' : 'only second');
        }
    }

    /**
     * The "nots" of a line: the one of the sentence, a "no" that answers, one that may be nothing in the other language, and
     * whether the line is only this answer (it may become "I don't think so").
     *
     * @return array{sure: Fact|null, reply: Fact|null, maybe: Fact|null, onlyReply: bool, include: bool}
     */
    private static function notsOf(Line $line): array
    {
        $nots = $line->of(['not']);
        $sure = array_find($nots, static fn (Fact $f): bool => ! $f->soft && ! $f->reply);

        return [
            'sure' => $sure,
            'reply' => array_find($nots, static fn (Fact $f): bool => $f->reply),
            'maybe' => array_find($nots, static fn (Fact $f): bool => $f->soft) ?? $line->maybeNot,
            'onlyReply' => count($line->toks) <= 2 && $sure === null,
            'include' => $line->include,
        ];
    }

    /**
     * The "not" of one line that the other one has lost.
     *
     * @param  array{sure: Fact|null, reply: Fact|null, maybe: Fact|null, onlyReply: bool, include: bool}  $own
     * @param  array{sure: Fact|null, reply: Fact|null, maybe: Fact|null, onlyReply: bool, include: bool}  $other
     */
    private static function lostNot(array $own, array $other): ?Fact
    {
        if ($own['sure'] !== null && $other['sure'] === null && $other['maybe'] === null && ! ($other['reply'] !== null && $other['onlyReply'])) {
            return $own['sure'];
        }
        if ($other['sure'] !== null || $other['reply'] !== null || $other['maybe'] !== null) {
            return null;
        }

        return $own['reply'] ?? ($other['include'] && ! $own['include'] ? $own['maybe'] : null); // "plus tax" for شامل الضريبة
    }

    /**
     * The numbers that can be an hour, by what stands beside them: "at 3", "from three", "3 or 4", "is 3 okay?", "تین سے",
     * or nothing more. "3 chairs" are none. By where they start.
     *
     * @return array<int, true>
     */
    private static function plainHours(Line $line, string $text, string $lang): array
    {
        $beside = Book::data()['units']['clock_plain'];
        $words = ['before' => [], 'after' => []];
        foreach (array_keys($words) as $side) {
            foreach ($beside[$side] as $word) {
                $words[$side][Text::fold($word, $lang)] = true;
            }
        }
        $out = [];
        foreach ($line->every as $f) {
            if ($f->kind !== 'number' || $f->unit !== null || ! is_numeric($f->value) || $f->value < 1 || $f->value > 12) {
                continue;
            }
            $before = $after = null;
            foreach ($line->toks as $t) {
                if ($t->end <= $f->start) {
                    $before = $t->word;
                } elseif ($t->start >= $f->end) {
                    $after = preg_match('/[.,;:!?،؛؟۔]/u', mb_substr($text, $f->end, $t->start - $f->end)) === 1 ? null : $t->word;
                    break;
                }
            }
            if ($after === null || isset($words['after'][$after]) || isset($words['before'][$before ?? ''])) {
                $out[$f->start] = true;
            }
        }

        return $out;
    }

    /**
     * The facts of one group in a line and its translation, matched wherever they stand: place in $a => place in $b.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  array{0: array<int, true>, 1: array<int, true>}  $hours
     * @return array<int, int>
     */
    private static function anywhere(array $a, array $b, array $hours): array
    {
        $alike = self::alike(...);
        /** @var array<int, int> $pairs */
        $pairs = [];
        // Two of the same kind and unit never swap their places.
        $swaps = static function (int $i, int $j) use (&$pairs, $a, $b, $alike): bool {
            foreach ($pairs as $k => $l) {
                if (($i < $k) !== ($j < $l) && ($alike($a[$i], $a[$k]) || $alike($b[$j], $b[$l]))) {
                    return true;
                }
            }

            return false;
        };
        $match = static function (callable $fits) use (&$pairs, $a, $b, $swaps): void {
            foreach ($a as $i => $x) {
                foreach ($b as $j => $y) {
                    if (! isset($pairs[$i]) && ! in_array($j, $pairs, true) && ! $swaps($i, $j) && $fits($x, $y)) {
                        $pairs[$i] = $j;
                    }
                }
            }
        };
        $hour = static fn (Fact $time, Fact $number, array $plain): bool => $time->kind === 'time' && isset($plain[$number->start])
            && $number->kind === 'number' && Text::same(Text::mod($time->value, 720), Text::mod($number->value * 60, 720));

        // The hours first, so that "at three" is not taken for the three chairs.
        foreach (self::classes($a, $b, $alike) as [$x, $y]) {
            if ($a[$x[0]]->kind === 'time') {
                $pairs += self::inOrder($a, $b, $x, $y);
            }
        }
        $match(static fn (Fact $x, Fact $y): bool => $hour($x, $y, $hours[1]) || $hour($y, $x, $hours[0]));
        foreach (self::classes($a, $b, $alike) as [$x, $y]) {
            $free = [array_values(array_filter($x, static fn (int $i): bool => ! isset($pairs[$i]))), array_values(array_filter($y, static fn (int $j): bool => ! in_array($j, $pairs, true)))];
            if ($a[$x[0]]->kind !== 'time') {
                $pairs += self::inOrder($a, $b, ...$free);
            }
        }
        // "the 15th" for "15 January"; "15,000" for "15,000 rupees", but only when the one text has a plain number more and
        // the other an amount more: "12 people for 3 days" is not "3 people for 12 days".
        $more = array_count_values(array_column($a, 'kind'));
        foreach ($b as $fact) {
            $more[$fact->kind] = ($more[$fact->kind] ?? 0) - 1;
        }
        foreach ($pairs as $i => $j) { // an hour has already taken its number
            if ($a[$i]->kind !== $b[$j]->kind) {
                $more[$a[$i]->kind]--;
                $more[$b[$j]->kind]++;
            }
        }
        $match(static function (Fact $x, Fact $y) use (&$more): bool {
            if (! KeyFacts::same($x, $y) || ($x->kind !== $y->kind && ($more[$x->kind] < 1 || $more[$y->kind] > -1))) {
                return false;
            }
            if ($x->kind !== $y->kind) {
                $more[$x->kind]--;
                $more[$y->kind]++;
            }

            return true;
        });

        return $pairs;
    }

    /**
     * Places of the facts of the same kind and unit in both texts, a list for every kind and unit that is in both.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  callable(Fact, Fact): bool  $alike
     * @return list<array{0: non-empty-list<int>, 1: list<int>}>
     */
    private static function classes(array $a, array $b, callable $alike): array
    {
        $out = [];
        $seen = [];
        foreach ($a as $i => $x) {
            if (! isset($seen[$i])) {
                $mine = array_values(array_filter(array_keys($a), static fn (int $k): bool => $k >= $i && ! isset($seen[$k]) && $alike($x, $a[$k])));
                $seen += array_fill_keys($mine, true);
                $out[] = [[$i, ...array_slice($mine, 1)], array_values(array_filter(array_keys($b), static fn (int $k): bool => $alike($x, $b[$k])))];
            }
        }

        return $out;
    }

    /**
     * The longest row of equal facts of two lists of places.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  list<int>  $x
     * @param  list<int>  $y
     * @return array<int, int>
     */
    private static function inOrder(array $a, array $b, array $x, array $y): array
    {
        $L = array_fill(0, count($x) + 1, array_fill(0, count($y) + 1, 0));
        for ($i = count($x) - 1; $i >= 0; $i--) {
            for ($j = count($y) - 1; $j >= 0; $j--) {
                $L[$i][$j] = KeyFacts::same($a[$x[$i]], $b[$y[$j]]) ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
            }
        }
        $out = [];
        for ($i = $j = 0; $i < count($x) && $j < count($y);) {
            if (KeyFacts::same($a[$x[$i]], $b[$y[$j]]) && $L[$i][$j] === $L[$i + 1][$j + 1] + 1) {
                $out[$x[$i++]] = $y[$j++];
            } elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $out;
    }

    /**
     * The facts without a partner: shown beside the one that most likely took their place (the same kind and unit between
     * the same two neighbours, then the same kind, then a plain number, then a weak one), else alone. A soft or weak fact
     * alone is no doubt.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  array<int, int>  $pairs
     * @param  list<Fact>  $weakA
     * @param  list<Fact>  $weakB
     * @return list<Doubt>
     */
    private static function left(array $a, array $b, array $pairs, array $weakA, array $weakB): array
    {
        $x = array_diff_key($a, $pairs);
        $y = array_diff_key($b, array_flip($pairs));
        // دو ڈبے and "two boxes": a weak number says it too.
        self::drop($x, $weakB);
        self::drop($y, $weakA);
        self::drop($weakA, $weakB);
        $out = [];
        // How many matched ones of its kind and unit stand before it.
        $part = static fn (array $facts, array $matched, int $at): int => count(array_filter($matched, static fn (int $k): bool => $k < $at && self::alike($facts[$k], $facts[$at])));
        foreach ([
            static fn (int $i, int $j): bool => self::alike($a[$i], $b[$j]) && $part($a, array_keys($pairs), $i) === $part($b, array_values($pairs), $j),
            static fn (int $i, int $j): bool => $a[$i]->kind === $b[$j]->kind && ! self::alike($a[$i], $b[$j]),
            static fn (int $i, int $j): bool => $a[$i]->kind !== $b[$j]->kind && (! in_array($a[$i]->kind, KeyFacts::COUNT, true) || in_array('number', [$a[$i]->kind, $b[$j]->kind], true)),
        ] as $took) {
            foreach ($x as $i => $fact) {
                $j = array_find_key($y, static fn (Fact $other, int $j): bool => $took($i, $j));
                if ($j !== null) {
                    $out[$i] = new Doubt($fact->kind, $fact, $y[$j], 'differs');
                    unset($x[$i], $y[$j]);
                }
            }
        }
        // "One" is an ordinary word in every language; "nine", a date like 5/3 and "in March" are not.
        $counts = static fn (Fact $f): bool => (Text::number($f->value) ?? ($f->kind === 'number' ? 0 : 2)) >= 2;
        [$weakA, $weakB] = [array_filter($weakA, $counts), array_filter($weakB, $counts)];
        foreach ($x as $i => $fact) {
            if (! $fact->soft) {
                $other = array_shift($weakB);
                $out[$i] = new Doubt($fact->kind, $fact, $other, $other === null ? 'only first' : 'differs');
            }
        }
        ksort($out);
        foreach ($y as $fact) {
            if (! $fact->soft) {
                $other = array_shift($weakA);
                $out[] = new Doubt($other->kind ?? $fact->kind, $other, $fact, $other === null ? 'only second' : 'differs');
            }
        }
        while ($weakA !== [] && $weakB !== []) {
            [$first, $second] = [array_shift($weakA), array_shift($weakB)];
            $out[] = new Doubt($first->kind, $first, $second, 'differs');
        }

        return array_values($out);
    }

    /**
     * Takes out what both have, one for one.
     *
     * @param  array<int, Fact>  $x
     * @param  array<int, Fact>  $y
     */
    private static function drop(array &$x, array &$y): void
    {
        foreach ($x as $i => $fact) {
            $j = array_find_key($y, static fn (Fact $other): bool => KeyFacts::same($fact, $other));
            if ($j !== null) {
                unset($x[$i], $y[$j]);
            }
        }
    }
}
