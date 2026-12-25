<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Documents\PageText;
use App\Services\Madad\Facts\Line;

/**
 * What it costs to read a paper for facts, known before anything is asked. Its pages are counted by code: a file that says
 * something else about itself, or tells a model to, changes nothing.
 */
final class PaperPrice
{
    /** A new paper with at most so many pages is read by itself; of a longer one the person sees the price first. */
    public const BY_ITSELF = 10;

    /** USD for a page: its picture and its part of the question. Estimated, not measured yet. */
    private const USD_A_PAGE = 0.03;

    /** Word, Excel and a text have no pages: so many letters count as one. */
    private const LETTERS = 3000;

    public function __construct(private readonly PageText $pages) {}

    /** How many pages of a PDF have something on them; null when it cannot be opened: then nothing of it is asked either. */
    public function pagesOf(string $pdf): ?int
    {
        return $this->pages->filled($pdf);
    }

    /**
     * How many pages the lines of a file without pages make, as they are asked about: in a sheet the head of the column and the
     * first cell of the row go with each cell.
     *
     * @param  list<Line>  $lines
     */
    public static function pagesFor(array $lines): int
    {
        return max(1, (int) ceil(array_sum(array_map(static fn (Line $line): int => mb_strlen($line->text), $lines)) / self::LETTERS));
    }

    /** What the person sees, in USD, rounded up to a cent. */
    public static function usd(int $pages): float
    {
        return ceil(round($pages * self::USD_A_PAGE * 100, 6)) / 100;
    }
}
