<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Text;

/** A piece of a line, `[from, to)` in characters. Cut from our own text by code. */
final readonly class Span
{
    public function __construct(public Line $line, public int $from, public int $to) {}

    public function text(): string
    {
        return mb_substr($this->line->text, $this->from, $this->to - $this->from, 'UTF-8');
    }

    /** @return array{0: int, 1: int} its place in UTF-16 units, as the call record counts */
    public function utf16(): array
    {
        return [Text::utf16($this->line->text, $this->from), Text::utf16($this->line->text, $this->to)];
    }

    public function holds(int $from, int $to): bool
    {
        return $from >= $this->from && $to <= $this->to;
    }

    public function touches(int $from, int $to): bool
    {
        return $from < $this->to && $to > $this->from;
    }

    /** The sentence it stands in; the piece itself when that is longer than [$max] characters. */
    public function sentence(int $max = 300): self
    {
        [$from, $to] = Sentences::around($this->line->text, $this->from, $this->to, clauses: false);

        return $to - $from > $max ? $this : new self($this->line, $from, $to);
    }

    /** The part of the sentence between two commas it stands in: a "not" in another part says nothing about it. */
    public function clause(): self
    {
        [$from, $to] = Sentences::around($this->line->text, $this->from, $this->to, clauses: true);

        return new self($this->line, $from, $to);
    }

    /** The sentence ends with a question mark. */
    public function isAsked(): bool
    {
        return Sentences::isAsked($this->line->text, $this->to);
    }
}
