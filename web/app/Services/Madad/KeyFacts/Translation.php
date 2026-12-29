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

    /** @var list<Doubt> what both have, written as nobody says it ("6-6,000 dollars"), or a year that only one has: never sure, and no doubt between the two */
    public array $odd = [];

    public function __construct(string $line, string $translation, string $from, string $to)
    {
        [$a, $b] = [self::read($line, $from), self::read($translation, $to)];
        if ($a->isTooLong() || $b->isTooLong()) {
            $this->doubts = $a->doubts();

            return;
        }
        self::totalSaid($a, $b, $to);
        self::totalSaid($b, $a, $from);
        self::prayerSaid($a, $b, $to);
        self::prayerSaid($b, $a, $from);
        $hours = self::plainHours($a, $from) + self::plainHours($b, $to);
        $dual = self::hasDual($a, $from) || self::hasDual($b, $to);
        foreach (KeyFacts::GROUPS as $group) {
            [$x, $y] = [$a->of($group), $b->of($group)];
            $pairs = self::anywhere($x, $y, $hours);
            array_push($this->doubts, ...self::left($x, $y, $pairs, $dual));
            foreach ($pairs as $i => $j) {
                if ($x[$i]->odd || $y[$j]->odd || KeyFacts::isYearInOne($x[$i], $y[$j])) {
                    $this->odd[] = new Doubt($x[$i]->kind, $x[$i], $y[$j], 'odd');
                }
            }
        }
        $this->doubts = array_values(array_filter($this->doubts, static fn (Doubt $d): bool => ! $d->isForOne($a, $b)));
        $this->monthByNumber([...self::saidMonths($b, $to), ...self::saidMonths($a, $from)]);
        $this->codes($a, $b);
        [$x, $y] = [new Limits($a, $from), new Limits($b, $to)];
        $this->nots($a, $x, $b, $y);
        $not = array_find($this->doubts, static fn (Doubt $d): bool => $d->kind === 'not');
        $limit = Limits::turned($x, $y, $not->first ?? $not?->second);
        if ($limit !== null) {
            $this->doubts[] = $limit;
        }
        $this->turnedRound($a, Book::for($from), $b, Book::for($to));
    }

    /** کل کتنے جوڑے چاہییں is "tomorrow" or "in total": when the other text says "in total", the day needs no partner. */
    private static function totalSaid(Line $own, Line $other, string $to): void
    {
        $says = static fn (string $words): bool => Book::for($to)->has('total_said', $words);
        foreach ($own->of(['day']) as $day) {
            $day->soft = $day->soft || ($day->orTotal && array_any($other->toks, static fn (Token $t, int $i): bool => $says($t->word) || $says($t->word.' '.($other->toks[$i + 1]->word ?? ''))));
        }
    }

    /** بعد الظهر is "in the afternoon" and "after noon" as well: then neither the prayer nor the noon needs a partner. */
    private static function prayerSaid(Line $own, Line $other, string $to): void
    {
        $says = Book::for($to)->prayerSaid;
        foreach ($other->of(['prayer']) === [] ? $own->of(['prayer']) : [] as $prayer) {
            $words = $says[(string) $prayer->value] ?? [];
            if (! array_any($other->toks, static fn (Token $t): bool => isset($words[$t->word]))) {
                continue;
            }
            $prayer->soft = true;
            foreach ($prayer->value === 'dhuhr' ? $other->of(['time']) : [] as $time) {
                $time->soft = $time->soft || ($time->unit === 'pm' && Text::same($time->value, 720));
            }
        }
    }

    /**
     * "Before Friday" that became "after": the days are right and the meaning is turned round. Only when each text has
     * nothing but its own side.
     */
    private function turnedRound(Line $a, Book $from, Line $b, Book $to): void
    {
        foreach ($from->turned as $n => $sides) {
            foreach ([0, 1] as $side) {
                $here = self::deadline($a, $from, $sides[$side]);
                $there = $here === null ? null : self::deadline($b, $to, $to->turned[$n][1 - $side]);
                if ($there !== null && self::deadline($a, $from, $sides[1 - $side]) === null && self::deadline($b, $to, $to->turned[$n][$side]) === null) {
                    $this->doubts[] = new Doubt('word', $here, $there, 'differs');

                    return;
                }
            }
        }
    }

    /** The first phrase of a list in a line. Not right behind a "not", and not a part of a fact: "before" a prayer. */
    private static function deadline(Line $line, Book $book, Phrases $phrases): ?Fact
    {
        foreach ($line->toks as $i => $t) {
            $hit = $phrases->at($line->toks, $i);
            if ($hit === null || $book->has('not', $line->toks[$i - 1]->word ?? '')
                || array_any($line->every, static fn (Fact $f): bool => $f->kind !== 'not' && $line->span($f)[0] <= $i && $i < $line->span($f)[1])) {
                continue;
            }

            return $line->said($i, $i + $hit[1]);
        }

        return null;
    }

    /** The same kind and the same unit. */
    private static function alike(Fact $x, Fact $y): bool
    {
        return $x->kind === $y->kind && Lists::all()->sameMoney($x->unit, $y->unit);
    }

    /**
     * The numbers behind the word "month": "month 3".
     *
     * @return list<Fact>
     */
    private static function saidMonths(Line $line, string $lang): array
    {
        $book = Book::for($lang);

        return array_values(array_filter($line->of(['number']), static fn (Fact $f): bool => $book->has('month_said', $line->toks[$line->span($f)[0] - 1]->word ?? '')));
    }

    /**
     * شهر 3 is March, and so is "month 3" in its translation: the month and the number behind the word "month" are no doubt.
     *
     * @param  list<Fact>  $numbers
     */
    private function monthByNumber(array $numbers): void
    {
        foreach ($numbers as $number) {
            $month = static fn (?Fact $f): bool => $f !== null && $f->kind === 'month' && Text::str($f->value) === Text::str($number->value);
            $at = array_find_key($this->doubts, static fn (Doubt $d): bool => ($month($d->first) && $d->second === null) || ($d->first === null && $month($d->second)));
            if ($at !== null) {
                unset($this->doubts[$at]);
                $this->doubts = array_values(array_filter($this->doubts, static fn (Doubt $d): bool => $d->first !== $number && $d->second !== $number));
            }
        }
    }

    /** Arabic says "two devices" in one word, جهازين: then a two without a partner is no doubt. */
    private static function hasDual(Line $line, string $lang): bool
    {
        return $lang === 'ar' && array_any($line->toks, static fn (Token $t, int $i): bool => ! $t->latin && mb_strlen($t->word) >= 5
            && (str_ends_with($t->word, 'ين') || str_ends_with($t->word, 'ان')) && $line->loose[$i] === null);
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
    private function nots(Line $a, Limits $ofA, Line $b, Limits $ofB): void
    {
        [$x, $y] = [self::notsOf($a, $ofA, $ofB), self::notsOf($b, $ofB, $ofA)];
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
     * @return array{sure: Fact|null, reply: Fact|null, maybe: Fact|null, onlyReply: bool, include: bool, but: bool}
     */
    private static function notsOf(Line $line, Limits $own, Limits $other): array
    {
        $nots = $line->of(['not']);
        $sure = array_find($nots, static fn (Fact $f): bool => ! $f->reply && ! $own->mayBeNothing($f, $other));

        return [
            'sure' => $sure,
            'reply' => array_find($nots, static fn (Fact $f): bool => $f->reply),
            'maybe' => array_find($nots, static fn (Fact $f): bool => $own->mayBeNothing($f, $other)) ?? $line->maybeNot,
            'onlyReply' => count($line->toks) <= 2 && $sure === null,
            'include' => $line->include,
            'but' => $line->but,
        ];
    }

    /**
     * The "not" of one line that the other one has lost.
     *
     * @param  array{sure: Fact|null, reply: Fact|null, maybe: Fact|null, onlyReply: bool, include: bool, but: bool}  $own
     * @param  array{sure: Fact|null, reply: Fact|null, maybe: Fact|null, onlyReply: bool, include: bool, but: bool}  $other
     */
    private static function lostNot(array $own, array $other): ?Fact
    {
        $but = $other['but'] && ($own['sure']->except ?? false); // "every day but Friday" for كل يوم إلا الجمعة
        if ($own['sure'] !== null && $other['sure'] === null && $other['maybe'] === null && ! ($other['reply'] !== null && $other['onlyReply']) && ! $but) {
            return $own['sure'];
        }
        if ($other['sure'] !== null || $other['reply'] !== null || $other['maybe'] !== null) {
            return null;
        }

        return $own['reply'] ?? ($other['include'] && ! $own['include'] ? $own['maybe'] : null); // "plus tax" for شامل الضريبة
    }

    /**
     * The numbers that can be an hour, by what stands beside them: "at 3", "from three", "3 or 4", "is 3 okay?", "تین سے",
     * or nothing more. "3 chairs" are none.
     *
     * @return array<int, true>
     */
    private static function plainHours(Line $line, string $lang): array
    {
        $book = Book::for($lang);
        $out = [];
        foreach ($line->of(['number']) as $f) {
            $v = Text::number($f->value);
            if ($f->unit !== null || $v === null || $v < 1 || $v > 12) {
                continue;
            }
            [$from, $to] = $line->span($f);
            $next = $line->toks[$to] ?? null;
            if ($next === null || preg_match('/[.,;:!?،؛؟۔]/u', $next->gap) === 1 || $book->has('plain_hour_before', $next->word)
                || $book->has('plain_hour_after', $line->toks[$from - 1]->word ?? '')) {
                $out[spl_object_id($f)] = true;
            }
        }

        return $out;
    }

    /**
     * The facts of one group in a line and its translation, matched wherever they stand: place in $a => place in $b.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  array<int, true>  $hours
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
        // The longest row of equal facts of each kind and unit.
        $inOrder = static function (bool $times) use (&$pairs, $a, $b, $alike): void {
            foreach (self::classes($a, $b, $alike) as [$x, $y]) {
                if (($a[$x[0]]->kind === 'time') === $times) {
                    $x = array_values(array_filter($x, static fn (int $i): bool => ! isset($pairs[$i])));
                    $y = array_values(array_filter($y, static fn (int $j): bool => ! in_array($j, $pairs, true)));
                    $row = new Pairs(array_map(static fn (int $i): Fact => $a[$i], $x), array_map(static fn (int $j): Fact => $b[$j], $y), static fn (): bool => false);
                    foreach ($row->same as [$p, $q]) {
                        $pairs[$x[$p]] = $y[$q];
                    }
                }
            }
        };
        $hour = static fn (Fact $time, Fact $number): bool => $time->kind === 'time' && isset($hours[spl_object_id($number)])
            && Text::same(Text::mod($time->value, 720), Text::mod($number->value * 60, 720));

        // The hours first, so that "at three" is not taken for the three chairs.
        $inOrder(true);
        $match(static fn (Fact $x, Fact $y): bool => $hour($x, $y) || $hour($y, $x));
        $inOrder(false);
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
     * The facts without a partner, each beside the one that most likely took its place: the same kind and unit between the
     * same two neighbours, then the same kind, then a plain number. A weak or soft fact alone is no doubt.
     *
     * @param  list<Fact>  $a
     * @param  list<Fact>  $b
     * @param  array<int, int>  $pairs
     * @param  bool  $dual  one of the texts has a word such as جهازين
     * @return list<Doubt>
     */
    private static function left(array $a, array $b, array $pairs, bool $dual): array
    {
        $x = array_diff_key($a, $pairs);
        $y = array_diff_key($b, array_flip($pairs));
        // How many matched ones of its kind and unit stand before it.
        $part = static fn (array $facts, array $matched, int $at): int => count(array_filter($matched, static fn (int $k): bool => $k < $at && self::alike($facts[$k], $facts[$at])));
        // "One" is an ordinary word in every language; "nine", a date like 5/3 and "in March" are not.
        $counts = static fn (Fact $f): bool => ! $f->weak || (Text::number($f->value) ?? ($f->kind === 'number' ? 0 : 2)) >= 2;
        $out = [];
        foreach ([
            static fn (int $i, int $j): bool => self::alike($a[$i], $b[$j]) && $part($a, array_keys($pairs), $i) === $part($b, array_values($pairs), $j),
            static fn (int $i, int $j): bool => $a[$i]->kind === $b[$j]->kind && ! self::alike($a[$i], $b[$j]),
            static fn (int $i, int $j): bool => $a[$i]->kind !== $b[$j]->kind && ! $a[$i]->weak && ! $b[$j]->weak
                && (! in_array($a[$i]->kind, KeyFacts::COUNT, true) || in_array('number', [$a[$i]->kind, $b[$j]->kind], true)),
        ] as $took) {
            foreach ($x as $i => $fact) {
                $j = array_find_key($y, static fn (Fact $other, int $j): bool => $counts($fact) && $counts($other) && $took($i, $j));
                if ($j !== null) {
                    $out[$i] = new Doubt($fact->kind, $fact, $y[$j], 'differs');
                    unset($x[$i], $y[$j]);
                }
            }
        }
        $alone = static fn (Fact $f): bool => ! $f->weak && ! $f->soft && ! ($dual && $f->kind === 'number' && Text::same($f->value, 2));
        foreach (array_filter($x, $alone) as $i => $fact) {
            $out[$i] = new Doubt($fact->kind, $fact, null, 'only first');
        }
        ksort($out);
        foreach (array_filter($y, $alone) as $fact) {
            $out[] = new Doubt($fact->kind, null, $fact, 'only second');
        }

        return array_values($out);
    }
}
