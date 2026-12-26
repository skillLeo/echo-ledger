<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/** A fact that passed its gates. Everything in it is cut from our own text or read from it by code. */
final readonly class Found
{
    /**
     * @param  string  $status  said | offered | accepted
     * @param  true|list<int|float|string>|null  $changes  a price whose line says that it takes the place of another one, and of which (Change::of)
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
        public true|array|null $changes = null,
    ) {}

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
            'proof_state' => $this->value?->check ? 'waiting' : 'ok',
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
