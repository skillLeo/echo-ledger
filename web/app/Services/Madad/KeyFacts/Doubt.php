<?php

namespace App\Services\Madad\KeyFacts;

/** A fact the two readings do not agree on: [first] (ear 1, or the line) and [second] (ear 2, or its translation). */
final class Doubt
{
    public function __construct(
        public readonly string $kind,
        public readonly ?Fact $first,
        public readonly ?Fact $second,
        /** differs, only first, only second */
        public readonly string $reason,
    ) {}
}
