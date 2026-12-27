<?php

namespace App\Services\Madad\KeyFacts;

/**
 * The limits of a text in its order: "at least", "more than" (side 0), "at most", "less than" (side 1). A "not" of the same
 * part of the sentence makes some of them the other side: "will not be more than 5,000" is "at most 5,000", and never "more
 * than 5,000".
 */
final class Limits
{
    /** How far a "not" reaches to its limit, in words: in front of it, and behind it in Urdu. */
    private const array NOT_REACHES = [8, 5];

    /** @var list<array{from: int, to: int, side: int, not: Fact|null}> */
    public private(set) array $all = [];

    private readonly Book $book;

    private readonly bool $urdu;

    /** @var list<array{0: Fact, 1: int, 2: int}> each fact with the place of its words */
    private readonly array $facts;

    public function __construct(private readonly Line $line, string $lang)
    {
        [$this->book, $this->urdu] = [Book::for($lang), str_starts_with($lang, 'ur')];
        $this->facts = array_map(static fn (Fact $f): array => [$f, ...$line->span($f)], $line->every);
        $to = 0;
        while (($from = $to) < count($line->toks)) {
            [$length, $group] = [$this->book->at('no_limit', $line->toks, $from)[1] ?? 0, null];
            foreach ($this->book->limits as $each) {
                $hit = $each['words']->at($line->toks, $from, true)[1] ?? 0;
                if ($hit > $length) {
                    [$length, $group] = [$hit, $each];
                }
            }
            $to = $from + max($length, 1);
            if ($group !== null && $this->counts($group['number'], $from, $to)) {
                $this->all[] = ['from' => $from, 'to' => $to, 'side' => $group['side'], 'not' => $group['turns'] ? $this->notOf($from, $to) : null];
            }
        }
    }

    /** @param  array{from: int, to: int, side: int, not: Fact|null}  $limit */
    public static function means(array $limit): int
    {
        return $limit['not'] === null ? $limit['side'] : 1 - $limit['side'];
    }

    /**
     * "At least 5,000" that became "at most", or "will not be more than" that became "will not be less than": the numbers
     * are right and the limit is turned round. [$not]: the "not" that is already a doubt.
     */
    public static function turned(self $a, self $b, ?Fact $not): ?Doubt
    {
        [$ofA, $ofB, $same] = [$a->count(0), $b->count(0), count($a->all) === count($b->all)];
        $turned = $same ? $ofA !== $ofB : $a->hasOneSide() && $b->hasOneSide() && ($ofA === 0) !== ($ofB === 0);
        // "I don't think it will take more than" and مجھے نہیں لگتا کہ: the same "nots" and the same words
        if (! $turned || ($same && $a->written() === $b->written() && $a->nots() === $b->nots() && $a->areNotsInFront() && $b->areNotsInFront())) {
            return null;
        }
        $more = $ofA <= $ofB ? 1 : 0; // the side that the first text has more of
        foreach ($a->all as $i => $x) {
            $y = $b->all[$i] ?? null;
            if ($y !== null && self::means($x) === $more && self::means($y) !== $more) {
                $isKnown = $not !== null && ($x['not'] === $not || $y['not'] === $not);

                return $isKnown ? null : new Doubt('word', $a->line->said($x['from'], $x['to']), $b->line->said($y['from'], $y['to']), 'differs');
            }
        }

        return null;
    }

    /** Whether the other language may say this "not" without one: "at most" for "not more than", and never "more than". */
    public function mayBeNothing(Fact $not, self $other): bool
    {
        $limits = array_filter($this->all, static fn (array $limit): bool => $limit['not'] === $not);

        return $limits === [] ? $not->soft : array_all($limits, fn (array $limit): bool => $other->says(self::means($limit), $this));
    }

    /**
     * Whether this text says what a "not more than" of the other one means: by its own limits, or by a word such as تک
     * beside a number when it has fewer of them.
     */
    private function says(int $side, self $other): bool
    {
        if ($this->count($side) >= $other->count($side)) {
            return true;
        }
        $word = function (int $i) use ($side): bool {
            $length = $this->book->limitSays[$side]->at($this->line->toks, $i)[1] ?? 0;

            return $length > 0 && array_any($this->facts, static fn (array $f): bool => $f[0]->kind !== 'not' && ($f[1] === $i + $length || $f[2] === $i));
        };

        return count($this->all) < count($other->all) && array_any(array_keys($this->line->toks), $word);
    }

    private function count(int $side): int
    {
        return count(array_filter($this->all, static fn (array $limit): bool => self::means($limit) === $side));
    }

    private function hasOneSide(): bool
    {
        return $this->all !== [] && min($this->count(0), $this->count(1)) === 0;
    }

    /** The limits of side 0 as they are written, whatever a "not" makes of them. */
    private function written(): int
    {
        return count(array_filter($this->all, static fn (array $limit): bool => $limit['side'] === 0));
    }

    /**
     * Every "not" of the sentence stands before a limit or belongs to one: "I don't think it will take more than". In "more
     * than 5,000, not 4,000" it belongs to something else.
     */
    private function areNotsInFront(): bool
    {
        $last = max([0, ...array_column($this->all, 'from')]);
        $own = array_column($this->all, 'not');

        return array_all($this->line->every, fn (Fact $f): bool => $f->kind !== 'not' || $f->reply || $f->soft || in_array($f, $own, true) || $this->line->span($f)[0] < $last);
    }

    /** The "nots" of the sentence, a polite one only when it makes a limit: "not more than". */
    private function nots(): int
    {
        $makesLimit = fn (Fact $f): bool => array_any($this->all, static fn (array $limit): bool => $limit['not'] === $f);

        return count(array_filter($this->line->every, static fn (Fact $f): bool => $f->kind === 'not' && ! $f->reply && (! $f->soft || $makesLimit($f))));
    }

    /** Not a part of a fact, as "before" is in "before a prayer". [$number]: only beside a number, "over 5,000". */
    private function counts(bool $number, int $from, int $to): bool
    {
        $isInside = array_any($this->facts, static fn (array $f): bool => $f[0]->kind !== 'not' && $f[1] <= $from && $from < $f[2]);

        return ! $isInside && (! $number || array_any($this->facts, fn (array $f): bool => in_array($f[0]->kind, ['amount', 'percent', 'number', 'duration'], true)
            && ($f[1] === $to || ($this->urdu && $f[2] === $from))));
    }

    /**
     * The "not" in the same part of the sentence: in front of the limit, in Urdu mostly behind it. One that may be no "not"
     * at all in the other language counts only right beside it.
     */
    private function notOf(int $from, int $to): ?Fact
    {
        [$found, $nearest] = [null, PHP_INT_MAX];
        foreach ($this->facts as [$fact, $start, $end]) {
            $far = match (true) {
                $fact->kind !== 'not' || $fact->reply => null,
                $from <= $start && $start < $to => 0, // مايزيد عن
                $end <= $from => $this->between($fact, $end, $from, self::NOT_REACHES[0]),
                $start >= $to && $this->urdu => $this->between($fact, $to, $start, self::NOT_REACHES[1]),
                default => null,
            };
            if ($far !== null && $far < $nearest) {
                [$found, $nearest] = [$fact, $far];
            }
        }

        return $found;
    }

    /** The number of words between a "not" and its limit, or null when they do not belong together. */
    private function between(Fact $not, int $from, int $to, int $most): ?int
    {
        if ($to - $from > $most || ($to > $from && $not->soft)) {
            return null;
        }
        for ($i = $from; $i <= $to; $i++) {
            if (preg_match('/[,،.!?؟;؛:۔—–]/u', $this->line->toks[$i]->gap) === 1 || ($i < $to && $this->book->has('limit_clause', $this->line->toks[$i]->word))) {
                return null;
            }
        }

        return $to - $from;
    }
}
