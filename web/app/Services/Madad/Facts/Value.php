<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;

/** What the number reader found inside a quote, in the shape of the call record. A model never writes one. */
final readonly class Value
{
    /**
     * @param  Fact|null  $fact  the reader's own fact; null for "included", "separate price", "cancelled"
     * @param  string|null  $per  hour, day, week, month, year or piece
     * @param  bool  $soft  "about five thousand": may be shown, never compared or agreed
     * @param  string|null  $tax  plus | included, when it was said
     * @param  int|float|string|null  $time  the time said with a day, in minutes after midnight
     * @param  bool  $check  the second reader of the page did not find this number: the person must look at the page
     */
    public function __construct(
        public string $kind,
        public int|float|string $value,
        public ?Fact $fact = null,
        public ?string $per = null,
        public bool $soft = false,
        public ?string $tax = null,
        public int|float|string|null $time = null,
        public bool $check = false,
    ) {}

    /** @return array<string, int|float|string|bool> without what was not said */
    public function toArray(): array
    {
        return array_filter([
            'kind' => $this->kind, 'value' => $this->value, 'unit' => $this->fact?->unit, 'per' => $this->per,
            'soft' => $this->soft ?: null, 'tax' => $this->tax, 'time' => $this->time,
        ], static fn (mixed $part): bool => $part !== null);
    }
}
