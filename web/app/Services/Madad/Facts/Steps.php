<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;

/**
 * "Ninety riyals for the first ten, seventy for the rest", "ninety a head for more than twenty people": the price holds only for so
 * many of them. In the file it would be the price of each one, so it is no price that can stand there alone. "5,000 riyals, up to ten
 * pages" says what one gets for it: a highest or a lowest number behind the price is no step.
 */
final class Steps
{
    /** Before the number of things, and behind it with their name between: "twenty people or more". */
    private const BEFORE = ['first', 'limit_before'];

    private const BEHIND = ['limit_after'];

    private const INCLUDED = ['ceiling', 'limit_in_clause', 'until_then'];

    public static function isFor(Span $price): bool
    {
        $line = $price->line;
        $sentence = $price->sentence(PHP_INT_MAX);
        $clause = $price->clause();

        return array_any($line->facts(), static function (Fact $fact) use ($line, $sentence, $clause, $price): bool {
            if ($fact->kind !== 'number' || ! is_int($fact->value) || $fact->value < 2 || ! $sentence->holds($fact->start, $fact->end) || $price->touches($fact->start, $fact->end)) {
                return false;
            }
            $limit = self::limit($line, $fact);
            if ($limit === null || ($fact->start >= $price->to && $limit[2])) {
                return false;
            }
            if ($clause->holds($fact->start, $fact->end)) {
                return true;
            }
            // "Up to ten chairs, ninety riyals." In "the first ten are here, the chair is ninety" that part says something of its own.
            $part = (new Span($line, $fact->start, $fact->end))->clause();

            return $part->to <= $price->from && Nearby::words($line, $part->to, $clause->from) === 0 && Nearby::words($line, $part->from, $limit[0]) + Nearby::words($line, $limit[1], $part->to) <= 1;
        });
    }

    /** @return array{int, int, bool}|null from where to where the number and its "first" or "more than" stand, and whether it is an "up to" or "at least" */
    private static function limit(Line $line, Fact $fact): ?array
    {
        $isIncluded = static fn (int $from, int $to): bool => array_any(self::INCLUDED, static fn (string $list): bool => Words::has($list, mb_substr($line->text, $from, $to - $from, 'UTF-8'), $line->lang()));
        foreach (self::BEFORE as $list) {
            foreach (Words::spans($list, $line->text, $line->lang()) as [$from, $to]) {
                if ($to <= $fact->start && Nearby::words($line, $to, $fact->start) === 0) {
                    return [$from, $fact->end, $isIncluded($from, $to)];
                }
            }
        }
        foreach (self::BEHIND as $list) {
            foreach (Words::spans($list, $line->text, $line->lang()) as [$from, $to]) {
                if ($from >= $fact->end && Nearby::words($line, $fact->end, $from) <= 1) {
                    return [$fact->start, $to, $isIncluded($from, $to)];
                }
            }
        }

        return null;
    }
}
