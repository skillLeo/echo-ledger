<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * A better engine heard the call again after the page was made. Whether the prices, days, numbers and "nots" behind its lines are
 * still heard, around the moment they were said. The words may be others: "five thousand" and "5,000" are one price.
 *
 * @phpstan-import-type Draft from PageLines
 */
final class LaterWords
{
    /** Two engines cut the same talk into other lines, and put a line a little earlier or later. */
    private const AROUND_MS = 6_000;

    private const KINDS = ['amount', 'percent', 'number', 'date', 'weekday', 'day', 'duration', 'time', 'not'];

    /**
     * @param  list<Draft>  $lines  of the page
     * @param  list<Line>  $call  as it is heard now
     * @return list<string> the ids of the lines whose key facts are not heard any more
     */
    public static function changed(array $lines, array $call): array
    {
        $changed = array_filter($lines, static function (array $line) use ($call): bool {
            $near = array_values(array_filter($call, static fn (Line $said): bool => (int) $said->startMs <= $line['end_ms'] + self::AROUND_MS && (int) ($said->endMs ?? $said->startMs) >= $line['start_ms'] - self::AROUND_MS));
            $heard = array_merge([], ...array_map(static fn (Line $said): array => self::facts($said->text, $said->lang()), $near));

            return ! array_all(self::facts($line['proof'][0][1], Said::language($line['proof'][0][1], null)), static fn (Fact $was): bool => array_any($heard, static fn (Fact $is): bool => $was->kind === 'not' ? $is->kind === 'not' : self::isSame($was, $is)));
        });

        return array_column(array_values($changed), 'id');
    }

    /** "5,000" and "5,000 riyals" are one number: an engine leaves the coin away. */
    private static function isSame(Fact $was, Fact $is): bool
    {
        $isNumber = static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true);

        return KeyFacts::same($was, $is) || ($isNumber($was) && $isNumber($is) && $was->value == $is->value && ($was->unit === null || $is->unit === null || $was->unit === $is->unit));
    }

    /** @return list<Fact> */
    private static function facts(string $text, string $lang): array
    {
        return array_values(array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => in_array($fact->kind, self::KINDS, true) && ! ($fact->kind === 'not' && $fact->reply)));
    }
}
