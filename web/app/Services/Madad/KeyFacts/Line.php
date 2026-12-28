<?php

namespace App\Services\Madad\KeyFacts;

/** A line read for comparing it with another one. */
final class Line
{
    /**
     * More words than any line has: an engine that says the same words again and again. Lining them up would cost minutes,
     * so nothing is compared and every fact of the first text is a doubt.
     */
    private const LONGEST = 1_000;

    /**
     * @param  list<Token>  $toks
     * @param  list<Fact>  $every  the facts and the weak ones, in the order of the line
     * @param  array<int, string>  $numbers  the words that are a number or a part of one: "digits" or "number"
     * @param  list<int|float|null>  $loose  the number that starts at each word, also where it is no fact ("one thing")
     * @param  Fact|null  $maybeNot  "wrong", "free", "only": the other language may say it with a "not"
     * @param  bool  $include  "including", شامل
     * @param  bool  $but  a "but" that takes one thing out may stand in it: "every day but Friday"
     * @param  array<int, bool>  $days  the words في اليوم, اليوم with a day of the month behind them, and whether "on" stands before them
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toks,
        public readonly array $every,
        public readonly array $numbers,
        public readonly array $loose,
        public readonly ?Fact $maybeNot,
        public readonly bool $include,
        public readonly bool $but,
        public readonly array $days = [],
    ) {}

    /**
     * The facts of these kinds.
     *
     * @param  list<string>  $kinds
     * @return list<Fact>
     */
    public function of(array $kinds): array
    {
        return array_values(array_filter($this->every, static fn (Fact $f): bool => in_array($f->kind, $kinds, true)));
    }

    public function isTooLong(): bool
    {
        return count($this->toks) > self::LONGEST;
    }

    /**
     * Every fact as a doubt, for two texts that cannot be compared.
     *
     * @return list<Doubt>
     */
    public function doubts(): array
    {
        return array_values(array_map(
            static fn (Fact $f): Doubt => new Doubt($f->kind, $f, null, 'only first'),
            array_filter($this->every, static fn (Fact $f): bool => ! $f->weak && ! $f->soft),
        ));
    }

    /** "50,000 for a month" is 50,000 a month: whether this line says that "per" as one month, one day. */
    public function saysOne(Fact $per): bool
    {
        return array_any($this->every, static fn (Fact $f): bool => $f->kind === 'duration' && Text::same($f->value, 1) && $f->unit === $per->value);
    }

    /** غيّر with its double letter: "the manager changed the price". The same words without that letter are "not the price". */
    public function isChangedByALetter(int $i): bool
    {
        $t = $this->toks[$i] ?? null;

        return $t !== null && str_contains($t->text, "\u{0651}") && str_ends_with($t->word, 'غير');
    }

    /**
     * The words a fact covers: from and to.
     *
     * @return array{0: int, 1: int}
     */
    public function span(Fact $f): array
    {
        $from = count($this->toks);
        $to = 0;
        foreach ($this->toks as $i => $t) {
            if ($t->end > $f->start && $i < $from) {
                $from = $i;
            }
            if ($t->start < $f->end) {
                $to = $i + 1;
            }
        }

        return [$from, max($from, $to)];
    }

    /** The words from one token up to another as a fact of their own. */
    public function words(string $kind, int $from, int $to): Fact
    {
        [$start, $end] = [$this->toks[$from]->start, $this->toks[$to - 1]->end];
        $text = mb_substr($this->text, $start, $end - $start, 'UTF-8');

        return new Fact($kind, $text, text: $text, start: $start, end: $end);
    }

    /** The same as [words], with the folded words as its value: a limit or a day that a translation turns round. */
    public function said(int $from, int $to): Fact
    {
        $said = $this->words('word', $from, $to);
        $said->value = implode(' ', array_column(array_slice($this->toks, $from, $to - $from), 'word'));

        return $said;
    }
}
