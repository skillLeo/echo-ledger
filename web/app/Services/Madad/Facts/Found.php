<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/** A fact that passed its gates. Everything in it is cut from our own text or read from it by code. */
final readonly class Found
{
    /**
     * @param  string  $status  said | offered | accepted
     * @param  list<int|float|string>|null  $changes  the old price that the line of a price names as gone (Change::of)
     * @param  bool  $look  its line was read with doubt, so the person looks at it, whatever kind of fact it is
     */
    public function __construct(
        public string $source,
        public string $kind,
        public string $status,
        public ?string $topic,
        public Span $quote,
        public ?Value $value,
        public ?Span $yes = null,
        public string $reader = '',
        public ?array $changes = null,
        public bool $look = false,
    ) {}

    /** The same fact from a line that was read with doubt. */
    public function toLookAt(): self
    {
        return new self($this->source, $this->kind, $this->status, $this->topic, $this->quote, $this->value, $this->yes, $this->reader, $this->changes, look: true);
    }

    /** The same fact about another thing, or about none. */
    public function about(?string $topic): self
    {
        return new self($this->source, $this->kind, $this->status, $topic, $this->quote, $this->value, $this->yes, $this->reader, $this->changes, $this->look);
    }

    /** The same fact, cut out of [$line], which has the same words. */
    public function in(Line $line): self
    {
        return new self($this->source, $this->kind, $this->status, $this->topic, new Span($line, $this->quote->from, $this->quote->to), $this->value, $this->yes, $this->reader, $this->changes, $this->look);
    }

    /**
     * Whether its words hold a number or a day that not every reader of the paper saw. A rule has no value of its own, so nothing else
     * asks: "five years of guarantee" is as wrong as a price when it was fifteen.
     */
    public function hasUnseenNumber(): bool
    {
        $line = $this->quote->line;
        $seen = array_map(Text::key(...), $line->numbers ?? []);

        return $line->written && $this->value === null && array_any($line->facts(), fn (Fact $fact): bool => $fact->value !== null && $this->quote->touches($fact->start, $fact->end)
            && preg_match('/\p{Nd}/u', $fact->value.$fact->text) === 1 && ! in_array(Text::key($fact->value), $seen, true));
    }

    /** Whether nobody has to look at it: its line was read without doubt, and so was its value. */
    public function isSure(): bool
    {
        return ! $this->look && ! $this->value?->check;
    }

    /**
     * The columns of a fact that these gates know. The file, the topic's id, when it was said and who saves it come from
     * the caller's own rows.
     *
     * @return array<string, mixed>
     */
    public function columns(): array
    {
        $line = $this->quote->line;
        [$from, $to] = $this->quote->utf16();

        return [
            'kind' => $this->kind,
            'value' => $this->value?->toArray(),
            'status' => $this->status,
            'said_by' => $line->side,
            'speaker' => $line->speaker,
            'source_type' => $this->source,
            'segment_index' => $line->index,
            'line_ref' => $line->index === null ? $line->ref : null,
            'page' => $line->page,
            'start_ms' => $line->startMs,
            'end_ms' => $line->endMs,
            'quote_start' => $from,
            'quote_end' => $to,
            'quote' => $this->quote->text(),
            'answer' => $this->yes === null ? null : self::answer($this->yes),
            'language' => $line->language ?? $line->lang(),
            'proof_state' => $this->isSure() ? 'ok' : 'waiting',
            'second' => $this->value?->check && $line->seenOnly !== [] ? $line->seenOnly : null,
            'reader' => $this->reader,
        ];
    }

    /** @return array<string, mixed> */
    private static function answer(Span $yes): array
    {
        [$from, $to] = $yes->utf16();

        return ['segment_index' => $yes->line->index, 'said_by' => $yes->line->side, 'quote' => $yes->text(), 'quote_start' => $from, 'quote_end' => $to,
            'start_ms' => $yes->line->startMs, 'end_ms' => $yes->line->endMs];
    }
}
