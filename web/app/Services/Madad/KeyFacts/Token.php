<?php

namespace App\Services\Madad\KeyFacts;

/** One word, number or sign of a line, as heard ([text]) and folded ([word]); [start] and [end] in characters. */
final class Token
{
    public function __construct(
        public readonly string $text,
        public readonly string $word,
        public readonly int $start,
        public readonly int $end,
        /** What stands between the token before and this one. */
        public readonly string $gap,
        public readonly bool $latin,
    ) {}
}
