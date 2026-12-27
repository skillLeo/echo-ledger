<?php

declare(strict_types=1);

namespace App\Services\Documents;

/** One line of a Word file as a person reads it: a paragraph (or its part before a line break), or a row of a table. */
final class WordLine
{
    /**
     * @param  string  $text  what a person sees of it; of a row, its cells with a tab between them
     * @param  list<string>  $cells  of a row: a cell for each column, empty ones too
     * @param  int|null  $table  the table a row belongs to; null for a paragraph
     * @param  bool  $sure  false: the page may show something else here, so no value of this line counts before a person looked
     */
    public function __construct(
        public readonly string $text,
        public readonly array $cells = [],
        public readonly ?int $table = null,
        public readonly bool $sure = true,
    ) {}
}
