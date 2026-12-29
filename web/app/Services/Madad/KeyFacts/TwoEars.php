<?php

namespace App\Services\Madad\KeyFacts;

/**
 * Two readings of the same sound. They are lined up word by word first, so the place of a fact counts and not only how
 * many there are: "not thirty, thirteen" and "thirty, not thirteen" are two lost "nots", although both heard one. A weak
 * number ("one", ألف, دو) is compared with what the other ear heard at the same place; heard by one ear only it is an
 * ordinary word. A code with letters, that no fact explains, is found in the words that differ.
 */
final class TwoEars
{
    /** Below this share of the same words the second ear heard something else (noise, another person). */
    private const TOO_DIFFERENT = 0.5;

    /** @var list<Doubt> */
    public array $doubts = [];

    /** @var list<Doubt> what both have, written as nobody says it ("6-6,000 dollars"): never sure, and no doubt between the two */
    public array $odd = [];

    private readonly Beside $beside;

    /** @var array<int, true> words of the first text that a fact explains */
    private array $knownA = [];

    /** @var array<int, true> */
    private array $knownB = [];

    /** @var list<array{0: Fact, 1: Fact}> the facts that say the same in both */
    private array $pairs = [];

    public function __construct(private readonly Line $a, private readonly Line $b, private readonly Book $book)
    {
        if ($a->isTooLong() || $b->isTooLong()) {
            $this->beside = new Beside([], []);
            $this->doubts = $a->doubts();

            return;
        }
        $this->beside = new Beside($a->toks, $b->toks);
        $this->onADay(true, $a, $b);
        $this->onADay(false, $b, $a);
        foreach (KeyFacts::GROUPS as $group) {
            $this->facts($group);
        }
        if ((count($a->toks) <= 3 && count($b->toks) <= 3) || self::share($a, $b) >= self::TOO_DIFFERENT) {
            $this->nots();
            $this->opposites();
            $this->codes();
        } else {
            $this->notsByCount();
        }
        $this->doubts = array_values(array_filter($this->doubts, static fn (Doubt $d): bool => ! $d->isForOne($a, $b)));
    }

    /** How much of two lines is the same. A "not" that moved or got lost does not make them two different lines. */
    private static function share(Line $a, Line $b): float
    {
        [$x, $y] = [self::heard($a, false), self::heard($b, false)];

        return max(self::alike(self::heard($a, true), self::heard($b, true)), $x === [] || $y === [] ? 0.0 : self::alike($x, $y));
    }

    /**
     * The words of a line, each number as one word however it was written: "nine thousand riyals" and "9,000". Without the
     * "nots", what moves with one is left out too: the و before a word (ما نقدر نسلم وندفع, نقدر نسلم وما ندفع).
     *
     * @return list<string>
     */
    private static function heard(Line $line, bool $nots): array
    {
        $facts = array_map(static fn (Fact $f): array => [...$line->span($f), $f->kind === 'not' ? null : Text::str($f->value)], $line->of($nots ? KeyFacts::COUNT : [...KeyFacts::COUNT, 'not']));
        $out = [];
        for ($i = 0; $i < count($line->toks);) {
            $fact = array_find($facts, static fn (array $n): bool => $n[0] <= $i && $i < $n[1]);
            $word = $line->toks[$i]->word;
            if ($fact === null) {
                $out[] = ! $nots && str_starts_with($word, 'و') && mb_strlen($word) > 3 ? mb_substr($word, 1) : $word;
            } elseif ($fact[2] !== null) {
                $out[] = $fact[2];
            }
            $i = $fact[1] ?? $i + 1;
        }

        return $out;
    }

    /**
     * 1.0 = the same words, 0.0 = nothing in common.
     *
     * @param  list<string>  $x
     * @param  list<string>  $y
     */
    private static function alike(array $x, array $y): float
    {
        if ($x === [] && $y === []) {
            return 1.0;
        }
        $longest = max(count($x), count($y));
        // What both begin and end with is the same. Only the words between are compared each with each, and that takes long.
        while ($x !== [] && $y !== [] && end($x) === end($y)) {
            array_pop($x);
            array_pop($y);
        }
        for ($same = 0; isset($x[$same], $y[$same]) && $x[$same] === $y[$same]; $same++);
        [$x, $y] = [array_slice($x, $same), array_slice($y, $same)];
        $row = range(0, count($y));
        foreach ($x as $i => $p) {
            $before = $row[0];
            $row[0] = $i + 1;
            foreach ($y as $j => $q) {
                $here = $row[$j + 1];
                $row[$j + 1] = min($here + 1, $row[$j] + 1, $before + ($p === $q ? 0 : 1));
                $before = $here;
            }
        }

        return 1.0 - $row[count($y)] / $longest;
    }

    /** @param  list<string>  $group */
    private function facts(array $group): void
    {
        [$a, $b] = [$this->a->of($group), $this->b->of($group)];
        $ra = array_map($this->a->span(...), $a);
        $rb = array_map($this->b->span(...), $b);
        $pairs = new Pairs($a, $b, fn (int $i, int $j): bool => $this->beside->touch($ra[$i], $rb[$j]));
        foreach ($pairs->same as [$i, $j]) {
            $this->know(true, $ra[$i]);
            $this->know(false, $rb[$j]);
            [$x, $y] = [self::withOne($this->a, $a[$i], $ra[$i], $this->b, $rb[$j]), self::withOne($this->b, $b[$j], $rb[$j], $this->a, $ra[$i])];
            if ($x !== null || $y !== null) {
                $this->doubts[] = new Doubt($a[$i]->kind, $x ?? $a[$i], $y ?? $b[$j], 'differs');

                continue;
            }
            $this->pairs[] = [$a[$i], $b[$j]];
            if ($a[$i]->odd || $b[$j]->odd || KeyFacts::isYearInOne($a[$i], $b[$j])) {
                $this->odd[] = new Doubt($a[$i]->kind, $a[$i], $b[$j], 'odd');
            }
        }
        foreach ($pairs->left as [$i, $j]) {
            if ($i !== null && $j !== null) {
                $this->know(true, $ra[$i]);
                $this->know(false, $rb[$j]);
                $this->doubts[] = new Doubt($a[$i]->kind, $a[$i], $b[$j], 'differs');
            } elseif ($i !== null) {
                $this->alone(true, $a[$i], $ra[$i], $b, $rb);
            } elseif ($j !== null) {
                $this->alone(false, $b[$j], $rb[$j], $a, $ra);
            }
        }
    }

    /**
     * "this one fifty riyals" beside "this fifty riyals": the other ear has no "one", so it may have lost a hundred. The fact
     * with the "one" as a part of its number.
     *
     * @param  array{0: int, 1: int}  $span
     * @param  array{0: int, 1: int}  $there
     */
    private static function withOne(Line $own, Fact $f, array $span, Line $other, array $there): ?Fact
    {
        $one = static fn (int|float|null $v): bool => $v !== null && Text::same($v, 1);
        if ($f->withOne === null || $span[0] === 0 || array_any(array_slice($other->loose, max(0, $there[0] - 3), min(3, $there[0])), $one)) {
            return null;
        }
        $whole = $own->words($f->kind, $span[0] - 1, max($span[0], $span[1]));
        $f = clone $f;
        [$f->value, $f->start, $f->text, $f->also] = [$f->withOne, $whole->start, $whole->text, []];

        return $f;
    }

    /**
     * في اليوم of one ear and في اليوم الخامس of the other: a price a day, or the fifth. The one asks as the other does. Where the other ear has no "on",
     * اليوم 25 مارس, only the price a day asks: today may be the 25th. And اليوم of one ear and في اليوم of the other, 5000 today or 5000 a day: both ask.
     * روز beside پیر کے روز (on Monday) or اگلے روز (the next day): both ears have the word and only one reads "a day" in it, so it asks.
     */
    private function onADay(bool $first, Line $own, Line $other): void
    {
        $pers = array_map($other->span(...), array_values(array_filter($other->of(['per']), static fn (Fact $g): bool => $g->value === 'day')));
        $isWord = static fn (string $w): bool => str_ends_with($w, 'ليوم') || in_array($w, ['روز', 'roz'], true);
        foreach ($own->of(['per', 'day']) as $f) {
            $last = $own->span($f)[1] - 1;
            $word = $own->toks[$last]->word ?? '';
            if ($word === 'الواحد') { // في اليوم الواحد: the day stands before the "one"
                $word = $own->toks[--$last]->word ?? '';
            }
            if (! $isWord($word) && ($f->kind !== 'per' || $word !== 'يوم')) { // كل يوم of one ear and كل يوم 25 of the other
                continue;
            }
            [$from, $to] = $this->beside->other($first, $last);
            $isBeside = array_any($pers, static fn (array $g): bool => $g[0] < $to && $from < $g[1]);
            $isThere = array_any(array_slice($other->toks, $from, max(0, $to - $from)), static fn (Token $t): bool => $isWord($t->word));
            $f->odd = $f->odd || ($f->kind === 'per' && $f->value === 'day' && $isWord($word) && ! $isBeside && $isThere);
            foreach ($other->days as $k => $on) {
                $f->odd = $f->odd || (($on || $f->kind === 'per') && $from <= $k && $k < $to);
            }
            $f->odd = $f->odd || ($f->kind === 'day' && $isBeside);
        }
    }

    /**
     * A fact only one ear has. No doubt when the other ear has the same number behind a word that is no fact there ("one
     * thing", "1 thing"), or the very same words.
     *
     * @param  array{0: int, 1: int}  $span
     * @param  list<Fact>  $others
     * @param  list<array{0: int, 1: int}>  $spans
     */
    private function alone(bool $first, Fact $f, array $span, array $others, array $spans): void
    {
        [$own, $other] = $first ? [$this->a, $this->b] : [$this->b, $this->a];
        $v = Text::number($f->value);
        $said = false;
        $same = true;
        for ($n = $span[0]; $n < $span[1]; $n++) {
            $same = $same && $this->beside->blocks[$this->beside->block($first, $n)]['same'];
            [$from, $to] = $this->beside->other($first, $n);
            for ($m = $from; $m < $to && $v !== null && ! $said; $m++) {
                $said = Text::same($other->loose[$m], $v)
                    && ! array_any($others, static fn (Fact $o, int $k): bool => ! $o->weak && $spans[$k][0] <= $m && $m < $spans[$k][1]);
                if ($said) {
                    $this->know(! $first, [$m, $m + 1]);
                }
            }
        }
        $again = ! in_array($f->kind, KeyFacts::COUNT, true) && self::saidTwice($own->toks, $span);
        if ($said || $again || $same || ($f->weak && $v !== null && $v < 100)) {
            $this->know($first, $span);
        } elseif (! ($f->weak || $f->soft || $f->maybe)) {
            $this->know($first, $span);
            $this->doubts[] = $first ? new Doubt($f->kind, $f, null, 'only first') : new Doubt($f->kind, null, $f, 'only second');

            return;
        }
        // في اليوم الخامس beside اليوم: the fifth, a price a day, or today
        if ($f->odd && in_array($f->kind, ['per', 'day'], true)) {
            $this->odd[] = $first ? new Doubt($f->kind, $f, null, 'only first') : new Doubt($f->kind, null, $f, 'only second');
        }
    }

    /**
     * Words that are said twice ("I can't, I can't pay") and that one ear wrote once.
     *
     * @param  list<Token>  $toks
     * @param  array{0: int, 1: int}  $span
     */
    private static function saidTwice(array $toks, array $span): bool
    {
        [$from, $to] = $span;
        $count = $to - $from;
        $like = static function (int $at) use ($toks, $from, $count): bool {
            for ($k = 0; $k < $count; $k++) {
                if (($toks[$at + $k]->word ?? null) !== $toks[$from + $k]->word) {
                    return false;
                }
            }

            return true;
        };

        return $count > 0 && ($like($to) || ($from >= $count && $like($from - $count)));
    }

    /** @param  array{0: int, 1: int}  $span */
    private function know(bool $first, array $span): void
    {
        for ($i = $span[0]; $i < $span[1]; $i++) {
            if ($first) {
                $this->knownA[$i] = true;
            } else {
                $this->knownB[$i] = true;
            }
        }
    }

    private function notsByCount(): void
    {
        [$a, $b] = [$this->a->of(['not']), $this->b->of(['not'])];
        if (count($a) > count($b)) {
            $this->doubts[] = new Doubt('not', $a[count($a) - 1], null, 'only first');
        } elseif (count($a) < count($b)) {
            $this->doubts[] = new Doubt('not', null, $b[count($b) - 1], 'only second');
        }
    }

    /** Every "not" needs its partner at the same place. */
    private function nots(): void
    {
        [$a, $b] = [$this->a->of(['not']), $this->b->of(['not'])];
        $ra = array_map($this->a->span(...), $a);
        $rb = array_map($this->b->span(...), $b);
        /** @var array<int, int> $with */
        $with = [];
        foreach ($ra as $i => $span) {
            $j = array_find_key($rb, fn (array $other, int $j): bool => ! in_array($j, $with, true) && $this->beside->touch($span, $other));
            if ($j !== null) {
                $with[$i] = $j;
            }
        }
        // "not ninety, seventy" and "ninety, not seventy": the same words beside each other, and the "not" stands on the
        // other side of a number.
        foreach ($with as $i => $j) {
            if (array_any($this->pairs, static fn (array $p): bool => ($a[$i]->start < $p[0]->start) !== ($b[$j]->start < $p[1]->start))) {
                $this->doubts[] = new Doubt('not', $a[$i], null, 'only first');
                $this->doubts[] = new Doubt('not', null, $b[$j], 'only second');
            }
        }
        foreach ($a as $i => $f) {
            if (! isset($with[$i]) && ! $this->isIdle(true, $f, $ra[$i], array_intersect_key($ra, $with))) {
                $this->doubts[] = new Doubt('not', $f, null, 'only first');
            }
            $this->know(true, $ra[$i]);
        }
        foreach ($b as $j => $f) {
            if (! in_array($j, $with, true) && ! $this->isIdle(false, $f, $rb[$j], array_intersect_key($rb, array_flip($with)))) {
                $this->doubts[] = new Doubt('not', null, $f, 'only second');
            }
            $this->know(false, $rb[$j]);
        }
    }

    /**
     * A "not" without a partner that changes nothing: "no, no, we can't" and "no, we can't" say the same, and so do لا ما
     * نقدر and ما نقدر.
     *
     * @param  array{0: int, 1: int}  $span
     * @param  array<int, array{0: int, 1: int}>  $paired  the "nots" of this text that have a partner
     */
    private function isIdle(bool $first, Fact $f, array $span, array $paired): bool
    {
        // "The manager changed the price" and "not the price" are told apart by one double letter.
        if (($first ? $this->b : $this->a)->isChangedByALetter($this->beside->other($first, $span[0])[0])) {
            return false;
        }
        if ($f->reply && array_any($paired, static fn (array $s): bool => $s[0] === $span[1] || $s[1] === $span[0])) {
            return true;
        }
        $same = true;
        for ($n = $span[0]; $n < $span[1]; $n++) {
            $same = $same && $this->beside->blocks[$this->beside->block($first, $n)]['same'];
        }
        $block = $this->beside->blocks[$this->beside->block($first, $span[0])];
        // The whole run of words that only this ear has around it.
        [$own, $other] = $first ? [$block['a'], $block['b']] : [$block['b'], $block['a']];

        return $same || (! $block['same'] && $other[0] === $other[1] && self::saidTwice($first ? $this->a->toks : $this->b->toks, $own));
    }

    /** available / unavailable, ندفع / ماندفع. */
    private function opposites(): void
    {
        foreach ($this->beside->blocks as $block) {
            for ($i = $block['a'][0]; ! $block['same'] && $i < $block['a'][1]; $i++) {
                for ($j = $block['b'][0]; $j < $block['b'][1]; $j++) {
                    if (isset($this->knownA[$i]) || isset($this->knownB[$j])) {
                        continue;
                    }
                    [$x, $y] = [$this->a->toks[$i], $this->b->toks[$j]];
                    $not = static fn (Token $t): Fact => new Fact('not', 'not', text: $t->text, start: $t->start, end: $t->end);
                    if ($this->isOpposite($x->word, $y->word)) {
                        $this->doubts[] = new Doubt('not', $not($x), null, 'only first');
                    } elseif ($this->isOpposite($y->word, $x->word)) {
                        $this->doubts[] = new Doubt('not', null, $not($y), 'only second');
                    } else {
                        continue;
                    }
                    $this->know(true, [$i, $i + 1]);
                    $this->know(false, [$j, $j + 1]);
                }
            }
        }
    }

    private function isOpposite(string $x, string $y): bool
    {
        $long = mb_strlen($y);
        if (! str_ends_with($x, $y) || $long < ($this->book->lang === 'en' ? 4 : 3)) {
            return false;
        }
        $front = substr($x, 0, strlen($x) - strlen($y));

        return in_array($front, $this->book->notPrefix, true) || ($front !== '' && $this->book->has('not_listed', $x));
    }

    /** INV4721 and INV4271, "half" and "a quarter": two different numbers that no fact explains. */
    private function codes(): void
    {
        foreach ($this->beside->blocks as $block) {
            if ($block['same']) {
                continue;
            }
            $x = $this->glued($this->a, $this->knownA, $block['a']);
            $y = $this->glued($this->b, $this->knownB, $block['b']);
            if ($x !== null && $y !== null) {
                $this->doubts[] = new Doubt($x->kind, $x, $y, 'differs');
            }
        }
    }

    /**
     * The numbers among these words that no fact explains, with the letters written onto them.
     *
     * @param  array<int, true>  $known
     * @param  array{0: int, 1: int}  $span
     */
    private function glued(Line $line, array $known, array $span): ?Fact
    {
        $numbers = array_filter($line->numbers, static fn (int $i): bool => $i >= $span[0] && $i < $span[1] && ! isset($known[$i]), ARRAY_FILTER_USE_KEY);
        if ($numbers === []) {
            return null;
        }
        [$from, $to] = [array_key_first($numbers), array_key_last($numbers) + 1];
        while ($from > 0 && $line->toks[$from]->gap === '') {
            $from--;
        }
        while ($to < count($line->toks) && $line->toks[$to]->gap === '') {
            $to++;
        }

        return $line->words(in_array('digits', $numbers, true) ? 'code' : 'number', $from, $to);
    }
}
