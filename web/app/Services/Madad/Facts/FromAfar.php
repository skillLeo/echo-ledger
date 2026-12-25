<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * What takes a value back from outside its own part of the sentence: a laugh behind it, a "maybe" with a short stop after it, the
 * sentence before it that is about last time, the other side's line that said it first.
 */
final class FromAfar
{
    /** Two numbers that are this near to each other count the same things. */
    private const NEAR = 0.1;

    /** So many lines back the other side can have named what is repeated. */
    private const LINES = 2;

    /** @param  list<Line>  $before  what was said before this line */
    public static function find(Span $here, Fact $fact, string $kind, array $before = []): ?Refusal
    {
        return match (true) {
            self::isLaughedAt($here), self::isMaybe($here) => Refusal::Doubt,
            self::isSaidBack($here->line, $fact, $before) => Refusal::Not,
            self::isBehind($here, 'example') => Refusal::Use,
            in_array($kind, ['quantity', 'date'], true) && self::isExperience($here), $kind === 'quantity' && self::isCountedAgain($here, $fact) => Refusal::Use,
            default => null,
        };
    }

    /**
     * "A million dollars, haha", "Give me fifty thousand. Hahaha.": a laugh behind it in the same sentence, or a next sentence
     * that is nothing else. In front of a value it answers what was said before.
     */
    private static function isLaughedAt(Span $here): bool
    {
        $line = $here->line;
        $sentence = $here->sentence(PHP_INT_MAX);
        $laugh = array_find(Words::spans('laughs', $line->text, $line->lang()), static fn (array $span): bool => $span[0] >= $here->to);
        if ($laugh === null || $sentence->holds($laugh[0], $laugh[1])) {
            return $laugh !== null;
        }
        $next = (new Span($line, $laugh[0], $laugh[1]))->sentence(PHP_INT_MAX);

        return Nearby::words($line, $sentence->to, $next->from) === 0 && Nearby::isOnly(['laughs'], $next->text(), $line->lang());
    }

    /** "Maybe, maybe, two hundred boxes" */
    public static function isMaybe(Span $here): bool
    {
        return self::isBehind($here, 'maybe');
    }

    /** The parts of the sentence right in front of this one say nothing but words of [$list]: "Example: a gate for 300 riyals". */
    private static function isBehind(Span $here, string $list): bool
    {
        $line = $here->line;
        [$at, $from] = [$here->clause()->from, $here->sentence(PHP_INT_MAX)->from];
        foreach (array_reverse(Sentences::parts($line->text)) as [$start, $end]) {
            if ($end > $at) {
                continue;
            }
            $part = mb_substr($line->text, $start, $end - $start, 'UTF-8');
            if ($start < $from || ! Nearby::isOnly([$list, 'filler', 'and'], $part, $line->lang())) {
                return false;
            }
            if (Words::has($list, $part, $line->lang())) {
                return true;
            }
        }

        return false;
    }

    /**
     * "The gate is 900 riyals then." – "No, 900 riyals, come on.": behind a mere "no" somebody says the other side's own price
     * again. An answer to a question ("800 or 900?" – "No no, 900") names it, and so does another number.
     *
     * @param  list<Line>  $before
     */
    private static function isSaidBack(Line $line, Fact $fact, array $before): bool
    {
        $first = Sentences::parts($line->text)[0] ?? null;
        if ($first === null || $first[1] > $fact->start || $line->side === null) {
            return false;
        }
        $part = new Span($line, $first[0], $first[1]);
        $nots = Nearby::nots($part);
        if ($nots === [] || ! Nearby::isOnly(['filler', 'calls', 'called', 'friends', 'not_words'], $part->text(), $line->lang(), array_map(static fn (array $not): array => [$not[0] - $first[0], $not[1] - $first[0]], $nots))) {
            return false;
        }

        return array_any(array_slice($before, -self::LINES), static fn (Line $other): bool => $other->side !== null && $other->side !== $line->side
            && array_any($other->facts(), static fn (Fact $said): bool => KeyFacts::same($said, $fact) && ! Sentences::isAsked($other->text, $said->end)));
    }

    /** "Our welder has fifteen years of experience" praises somebody; "he must have two years of experience" asks for it. */
    public static function isExperience(Span $here): bool
    {
        return Nearby::stands('experience', $here, 'clause') && ! Words::has('must', $here->sentence(PHP_INT_MAX)->text(), $here->line->lang());
    }

    /**
     * "Last time we were forty people. Forty three, with the kids.": the next sentence only counts again what is over, unless it
     * says "now" or "we need".
     */
    private static function isCountedAgain(Span $here, Fact $fact): bool
    {
        $line = $here->line;
        $sentence = $here->sentence(PHP_INT_MAX);
        $last = array_find(array_reverse(Sentences::parts($line->text)), static fn (array $part): bool => $part[1] <= $sentence->from);
        if ($last === null || ! is_numeric($fact->value) || array_any(['for_the_moment', 'wished', 'must'], static fn (string $list): bool => Words::has($list, $sentence->text(), $line->lang()))) {
            return false;
        }
        $before = (new Span($line, $last[0], $last[1]))->sentence(PHP_INT_MAX);

        return array_any(Nearby::free('past', $line), static fn (array $span): bool => $before->holds($span[0], $span[1]))
            && array_any($line->facts(), static fn (Fact $other): bool => $before->holds($other->start, $other->end) && in_array($other->kind, ['number', 'duration'], true)
                && is_numeric($other->value) && abs($other->value - $fact->value) <= self::NEAR * max($other->value, $fact->value));
    }
}
