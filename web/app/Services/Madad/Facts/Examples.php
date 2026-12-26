<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/** A page that says of itself that it is no real one: "Sample invoice", "EXAMPLE ONLY", "نمونہ رسید". Nothing under it is a fact. */
final class Examples
{
    /** One of so many first rows says it for the whole page. */
    private const TOP = 3;

    /** Further down it is the heading of the next rows only. */
    private const NEXT = 4;

    /** A heading is short. */
    private const WORDS = 9;

    /**
     * @param  list<Line>  $lines
     * @return array<string, true> by the line's ref
     */
    public static function among(array $lines): array
    {
        $found = $rows = [];
        foreach ($lines as $line) {
            $line->written ? $rows[$line->page ?? 0][] = $line : null;
        }
        foreach ($rows as $page) {
            foreach ($page as $at => $line) {
                foreach (self::isHeading($line) ? array_slice($page, $at, $at < self::TOP ? null : 1 + self::NEXT) : [] as $under) {
                    $found[$under->ref] = true;
                }
            }
        }

        return $found;
    }

    /** "Sample order, 50 pieces" sells something: only words that no deal needs say it inside of other words. */
    private static function isHeading(Line $line): bool
    {
        if ($line->isTooLong() || Nearby::words($line, 0, mb_strlen($line->text, 'UTF-8')) > self::WORDS) {
            return false;
        }

        return Words::has('sample_page', $line->text, $line->lang())
            || (Words::has('example', $line->text, $line->lang()) && Nearby::isOnly(['example', 'filler', 'links'], $line->text, $line->lang()));
    }
}
