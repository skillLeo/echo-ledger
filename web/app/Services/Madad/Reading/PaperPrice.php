<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Documents\DocumentText;
use App\Services\Documents\PageText;
use App\Services\Documents\PopplerTool;
use App\Services\Documents\SheetText;
use App\Services\Madad\Facts\Line;

/**
 * What it costs to read a paper for facts, known before anything is asked. Its pages are counted by code: a file that says
 * something else about itself, or tells a model to, changes nothing.
 */
final class PaperPrice
{
    /** A new paper with at most so many pages is read by itself; of a longer one the person sees the price first. */
    public const BY_ITSELF = 10;

    /** More letters than this, about 300 full pages, is no paper of a project, and no person reads so many on one page. */
    public const MOST_LETTERS = 1_000_000;

    private const MOST_ON_A_PAGE = 20_000;

    /** A full page of a PDF, in small print; one with more counts as several. */
    private const FULL_PAGE = 6000;

    /**
     * USD for each question about up to five pages, and for each page. Of the first 13 papers that were paid, one page cost up to 0.177, two up
     * to 0.190 and three 0.163: it goes with the number of facts on them, which nobody knows before. The person says yes to this number, so
     * it is never the lower one.
     */
    private const USD_A_QUESTION = 0.15;

    private const USD_A_PAGE = 0.05;

    /** Word, Excel and a text have no pages: so many letters count as one. */
    private const LETTERS = 3000;

    public function __construct(private readonly PageText $pages) {}

    /**
     * A PDF before anything of it is asked: the pages with something on them, the only ones that may be asked about, and as
     * how many they count. In any other state than `ok` nothing of it may be asked: nobody knows what it would cost.
     *
     * @return array{state: string, pages: list<int>, count: int}
     */
    public function ofPdf(string $pdf): array
    {
        ['state' => $state, 'pages' => $pages] = $this->pages->filled($pdf);
        if ($pages !== [] && (max($pages) > self::MOST_ON_A_PAGE || array_sum($pages) > self::MOST_LETTERS)) {
            $state = SheetText::TOO_LARGE;
        }

        return $state !== PopplerTool::OK ? ['state' => $state, 'pages' => [], 'count' => 0]
            : ['state' => $state, 'pages' => array_keys($pages), 'count' => (int) array_sum(array_map(static fn (int $letters): int => max(1, (int) ceil($letters / self::FULL_PAGE)), $pages))];
    }

    /**
     * A photo of a paper is one page. Its header says whether it can be opened at all; nothing of it is decoded for that.
     *
     * @return array{state: string, pages: list<int>, count: int}
     */
    public static function ofPhoto(string $photo): array
    {
        $pixels = DocumentText::photoPixels($photo);
        $state = match (true) {
            $pixels === null => PopplerTool::BROKEN,
            $pixels > DocumentText::MAX_PHOTO_PIXELS => SheetText::TOO_LARGE,
            default => PopplerTool::OK,
        };

        return $state === PopplerTool::OK ? ['state' => $state, 'pages' => [1], 'count' => 1] : ['state' => $state, 'pages' => [], 'count' => 0];
    }

    /**
     * How many pages the lines of a file without pages make, as they are asked about: in a sheet the head of the column and the
     * first cell of the row go with each cell. Many short lines are more questions than their letters say, so they count as the
     * number of pages that costs as much.
     *
     * @param  list<Line>  $lines
     */
    public static function pagesFor(array $lines, int $questions): int
    {
        $pages = max(1, (int) ceil(array_sum(array_map(static fn (Line $line): int => mb_strlen($line->text), $lines)) / self::LETTERS));
        $usd = round($questions * self::USD_A_QUESTION + $pages * self::USD_A_PAGE, 6);
        while (self::usd($pages) < $usd) {
            $pages++;
        }

        return $pages;
    }

    /**
     * What it costs to read these papers, each with so many pages: every paper asks its own questions, so ten short ones cost more than
     * one with as many pages.
     */
    public static function usd(int ...$pages): float
    {
        $usd = array_sum(array_map(static fn (int $of): float => (int) ceil($of / PageQuestion::PAGES) * self::USD_A_QUESTION + $of * self::USD_A_PAGE, $pages));

        return ceil(round($usd * 100, 6)) / 100;
    }
}
