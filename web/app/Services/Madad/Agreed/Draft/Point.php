<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

/**
 * One point of a call that may become a line of a page. Its value and its proof come from our own code and our own lines; only
 * its words will be written by a model.
 *
 * @phpstan-type Value array{money?: int, unit?: string, percent?: int, of?: string, date?: string, time?: string}
 */
final readonly class Point
{
    /**
     * @param  string  $group  one of Body::GROUPS
     * @param  string  $kind  the kind of the fact it was made from
     * @param  string|null  $who  me | them, when somebody has to do it
     * @param  array<string, string>  $topic  the name of the thing, by language; empty: nobody named it
     * @param  Value  $value
     * @param  non-empty-list<array{0: string, 1: string}>  $proof  a line of the call and its words: what says it first, then a yes to it
     * @param  array{0: string, 1: string}  $beside  the sentence it stands in, and its language
     * @param  array{0: int, 1: int}  $place  its line in the call, and where in it
     * @param  bool  $needsYes  a price or a day holds for both; a promise is the promise of one
     * @param  array<string, string>  $note  what code says beside the value: "each month"
     * @param  list<Problem>  $asks  what the owner must be asked before it may stand on the page
     * @param  list<Value>  $options  the values to choose from
     * @param  bool  $accepted  the gate of the reading found that the yes in the proof is one to exactly this
     * @param  bool  $waits  a promise or a rule that says that something is free, or that stands right beside a gift: its owner is asked first
     * @param  list<string>  $later  what was said about that later, for the owner alone (GiftWords::later)
     */
    public function __construct(
        public string $id,
        public string $group,
        public string $kind,
        public ?string $who,
        public array $topic,
        public ?string $topicId,
        public array $value,
        public array $proof,
        public array $beside,
        public int $startMs,
        public int $endMs,
        public array $place,
        public bool $needsYes,
        public array $note = [],
        public array $asks = [],
        public array $options = [],
        public ?string $factId = null,
        public ?string $says = null,
        public bool $accepted = false,
        public bool $waits = false,
        public array $later = [],
    ) {}

    /**
     * @param  Value|null  $value
     * @param  list<Problem>|null  $asks  added to those it has
     * @param  list<Value>|null  $options
     */
    public function with(?array $value = null, ?array $asks = null, ?array $options = null, ?bool $waits = null): self
    {
        return new self($this->id, $this->group, $this->kind, $this->who, $this->topic, $this->topicId, $value ?? $this->value, $this->proof, $this->beside, $this->startMs, $this->endMs, $this->place, $this->needsYes,
            $this->note, $asks === null ? $this->asks : array_values(array_unique([...$this->asks, ...$asks], SORT_REGULAR)), $options ?? $this->options, $this->factId, $this->says, $this->accepted, $waits ?? $this->waits, $this->later);
    }

    /**
     * The point as PointGate asks for it, with the words of a line in one language; null: none are written yet.
     *
     * @return array{lang: string, text: string|null, value: Value, proof: non-empty-list<array{0: string, 1: string}>, both_yes: bool, accepted: bool, beside: list<array{0: string, 1: string}>, options: list<Value>}
     */
    public function asked(?string $text, string $lang): array
    {
        return ['lang' => $lang, 'text' => $text, 'value' => array_diff_key($this->value, ['of' => 0]), 'proof' => $this->proof, 'both_yes' => $this->needsYes, 'accepted' => $this->accepted, 'beside' => [$this->beside], 'options' => $this->options];
    }
}
