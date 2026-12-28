<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use DateTimeImmutable;

/**
 * The one answer that a question about a line has already, so the owner can say yes to a whole line at once. It is shown and never
 * printed: the question stays open until the tap. Where the call says nothing about it, or two things can be meant, there is none.
 * What was not heard well, an amount with two readings, two answers of a call, and a "not" or "if" that can be another are never
 * suggested: each of them is looked at alone.
 *
 * @phpstan-import-type Draft from PageLines
 */
final class Suggested
{
    /** "Does the line say it right?": the words of the line are the answer. */
    private const WORDS = [Problem::Agreed, Problem::OneSide, Problem::Maybe, Problem::Fits];

    private const TIMES = ['duration', 'per', 'event', 'prayer', 'month'];

    /**
     * @param  Draft  $line
     * @param  string|null  $who  who does it, as the second reader says
     * @param  Line|null  $said  the line of the call it was made of
     * @param  string  $day  the one of the call
     * @return array<string, string|true> by question: "me" or "them", a day, or true for the words of the line
     */
    public static function to(array $line, ?string $who, ?Line $said, string $day): array
    {
        return array_filter(array_combine($line['asks'], array_map(static fn (string $ask): string|true|null => match (true) {
            in_array(Problem::from($ask), self::WORDS, true) => true,
            $ask === Problem::Who->value => $who,
            $ask === Problem::TwoDays->value => self::day(array_column($line['options'], 'date'), $day),
            $ask === Problem::Time->value => $said !== null && self::holdsTheTime($line, $said) ? true : null,
            default => null,
        }, $line['asks'])), static fn (string|true|null $one): bool => $one !== null);
    }

    /**
     * The only day there is, or the coming Friday where "Friday" was said and no other week near it: then the days to tap are the one
     * before the call, the coming one and the one after it (DayOnPage). On a Friday nobody knows whether today is meant.
     *
     * @param  list<string>  $days
     */
    private static function day(array $days, string $call): ?string
    {
        sort($days);
        if (count($days) === 1) {
            return $days[0] >= $call ? $days[0] : null;
        }
        $isWeekLater = static fn (string $one, string $other): bool => new DateTimeImmutable($one)->modify('+7 days')->format('Y-m-d') === $other;

        return count($days) === 3 && $days[0] < $call && $days[1] > $call && $isWeekLater($days[0], $days[1]) && $isWeekLater($days[1], $days[2]) ? $days[1] : null;
    }

    /**
     * "For six months" stands in the words, so nothing about the time is missing there.
     *
     * @param  Draft  $line
     */
    private static function holdsTheTime(array $line, Line $said): bool
    {
        $quote = QuoteGate::find($said, $line['proof'][0][1]);
        $lang = (string) array_key_first($line['text']);
        if (! $quote instanceof Span || $lang === '') {
            return false;
        }
        $times = static fn (string $text, string $lang): array => array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => in_array($fact->kind, self::TIMES, true));
        $sentence = $quote->sentence()->text();
        [$heard, $written] = [$times($sentence, Said::language($sentence, $said->lang())), $times($line['text'][$lang], $lang)];

        return $heard !== [] && array_all($heard, static fn (Fact $one): bool => array_any($written, static fn (Fact $other): bool => KeyFacts::same($one, $other)));
    }
}
