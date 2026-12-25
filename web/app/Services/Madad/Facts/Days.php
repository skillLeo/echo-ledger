<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;

/**
 * A day or a time counts only when something is to happen then: a word for ready, deliver, start, pay, send or meet stands
 * with it, or what the source calls the topic, or the sentence is nothing but the day (the answer to "when?"). People name
 * days for many other reasons: "I am busy on Thursday", "ten years of experience".
 */
final class Days
{
    /** @param  list<string>  $topicWords  what the source calls the thing it is about */
    public static function counts(Span $here, Fact $fact, array $topicWords): bool
    {
        $line = $here->line;
        $clause = $here->clause();
        if (Nearby::stands('called_off', $here, 'clause') || (in_array($fact->kind, ['weekday', 'day'], true) && self::isEach($here))) {
            return false;
        }
        $names = array_filter(Words::places($topicWords, $line->text, $line->lang()), static fn (array $span): bool => $clause->holds($span[0], $span[1]));
        if ($names !== [] || Nearby::stands('happens', $here, 'clause')) {
            return true;
        }
        $sentence = $here->sentence(PHP_INT_MAX);

        return self::isOnlyDay($clause) && (self::isOnlyDay($sentence) || Nearby::stands('happens', $here, 'sentence'));
    }

    /** "Every Thursday" is no day but a habit. */
    private static function isEach(Span $here): bool
    {
        return Nearby::stands('each', $here, [0, null]);
    }

    private static function isOnlyDay(Span $part): bool
    {
        $facts = array_filter($part->line->facts(), static fn (Fact $fact): bool => $part->holds($fact->start, $fact->end));

        return Nearby::isOnly(['around_day', 'filler', 'with_yes', 'yes_weak', 'harmless', 'day_after', 'tags', 'thanks', 'but', 'take_back', 'not_words'], $part->text(), $part->line->lang(),
            array_map(static fn (Fact $fact): array => [$fact->start - $part->from, $fact->end - $part->from], array_values($facts)));
    }
}
