<?php

namespace App\Services\Madad\KeyFacts;

/** A fact the two readings do not agree on: [first] (ear 1, or the line) and [second] (ear 2, or its translation). */
final class Doubt
{
    public function __construct(
        public readonly string $kind,
        public readonly ?Fact $first,
        public readonly ?Fact $second,
        /** differs, only first, only second; odd: both have it, written as nobody says it */
        public readonly string $reason,
    ) {}

    /** A "per" that the other text says as one month, one day is none. */
    public function isForOne(Line $a, Line $b): bool
    {
        [$per, $other] = $this->second === null ? [$this->first, $b] : ($this->first === null ? [$this->second, $a] : [null, $b]);

        return $per !== null && $per->kind === 'per' && $other->saysOne($per);
    }
}
