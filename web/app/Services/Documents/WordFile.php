<?php

declare(strict_types=1);

namespace App\Services\Documents;

/** What WordText found in a Word file: a state (PopplerTool's or SheetText's), and its lines when that is `ok`. */
final class WordFile
{
    /** @param list<WordLine> $lines from the top to the end; an empty paragraph is a line too */
    public function __construct(public readonly string $state, public readonly array $lines = []) {}

    public function ok(): bool
    {
        return $this->state === PopplerTool::OK;
    }
}
