<?php

namespace App\Services\Madad\KeyFacts;

/** A line read for comparing it with another one. */
final class Line
{
    /**
     * @param  list<Token>  $toks
     * @param  list<Fact>  $every  the facts and the weak ones, in the order of the line
     * @param  array<int, string>  $numbers  the words that are a number or a part of one: "digits" or "number"
     * @param  list<int|float|null>  $loose  the number that starts at each word, also where it is no fact ("one thing")
     * @param  Fact|null  $maybeNot  "wrong", "free", "only": the other language may say it with a "not"
     * @param  bool  $include  "including", شامل
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toks,
        public readonly array $every,
        public readonly array $numbers,
        public readonly array $loose,
        public readonly ?Fact $maybeNot,
        public readonly bool $include,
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
}
