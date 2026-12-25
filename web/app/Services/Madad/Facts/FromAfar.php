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

    /** Sums that people name when they mean "very much". */
    private const DREAMS = [1e6, 1e7, 1e9];

    /** Nobody who says "a hundred times" has counted. */
    private const TOO_OFTEN = 50;

    /** So many lines back the other side can have named what is repeated. */
    private const LINES = 2;

    /** @param  list<Line>  $before  what was said before this line */
    public static function find(Span $here, Fact $fact, string $kind, array $before = []): ?Refusal
    {
        return match (true) {
            self::isLaughedAt($here), self::isMaybe($here) => Refusal::Doubt,
            self::isSaidBack($here->line, $fact, $before) => Refusal::Not,
            self::isBehind($here, 'example'), self::isInExample($here) => Refusal::Use,
            in_array($kind, ['price', 'payment'], true) && (self::isDream($here, $fact) || self::isOthersRate($here)) => Refusal::Use,
            in_array($kind, ['price', 'payment', 'quantity'], true) && self::isWished($here) => Refusal::Doubt,
            $kind === 'quantity' && self::isMerelyMany($here, $fact) => Refusal::Use,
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
        $laugh = array_find(Nearby::free('laughs', $line), static fn (array $span): bool => $span[0] >= $here->to);
        if ($laugh === null || $sentence->holds($laugh[0], $laugh[1])) {
            return $laugh !== null;
        }
        $next = (new Span($line, $laugh[0], $laugh[1]))->sentence(PHP_INT_MAX);

        return Nearby::words($line, $sentence->to, $next->from) === 0 && Nearby::isOnly(['laughs'], $next->text(), $line->lang());
    }

    /** What stands around these words says that they are a guess, an example or a wish, whatever they hold. */
    public static function isAside(Span $here): bool
    {
        return self::isMaybe($here) || self::isLaughedAt($here) || self::isBehind($here, 'example') || self::isInExample($here) || self::isWished($here);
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
     * "Example: a wall of ten metres, painted twice, that would be 900", "Imagine you have five rooms, then it comes to 900": what
     * begins as an example is one to the end of its sentence, in a paper to the end of its row. "Imagine" with nothing behind it
     * only wonders.
     */
    private static function isInExample(Span $here): bool
    {
        [$line, $lang] = [$here->line, $here->line->lang()];
        $from = $line->written ? 0 : $here->sentence(PHP_INT_MAX)->from;

        return array_any(Sentences::parts($line->text), static function (array $part) use ($here, $line, $lang, $from): bool {
            if ($part[0] < $from || $part[0] > $here->from) {
                return false;
            }
            $text = mb_substr($line->text, $part[0], $part[1] - $part[0], 'UTF-8');
            if ($part[1] > $here->from) {
                return Words::startsWith('example_begins', $text, $lang);
            }

            return (Words::has('example_begins', $text, $lang) && Nearby::isOnly(['example_begins', 'filler', 'and'], $text, $lang))
                || (Words::startsWith('supposes', $text, $lang) && ! Nearby::isOnly(['supposes', 'filler', 'calls', 'friends', 'with_yes'], $text, $lang));
        });
    }

    /** "I'd give a million for a good coffee", "I feel like a million dollars": such a round sum is a way to speak. */
    private static function isDream(Span $here, Fact $fact): bool
    {
        return is_numeric($fact->value) && in_array((float) $fact->value, self::DREAMS, true) && Nearby::stands('dreams', $here, 'sentence');
    }

    /** "I wish somebody gave me ten thousand", "کاش سو روپے میں ہو جاتا". */
    private static function isWished(Span $here): bool
    {
        return Nearby::startsAt('if_only', $here->line, Nearby::firstWord($here->clause()));
    }

    /** "I told you a hundred times", "a thousand things to do". */
    private static function isMerelyMany(Span $here, Fact $fact): bool
    {
        if (! is_numeric($fact->value) || $fact->value < self::TOO_OFTEN) {
            return false;
        }
        $isRound = $fact->value >= 100 && preg_match('/^10+$/', (string) (int) $fact->value) === 1;

        return MoreNumbers::startsWith($here->line, 'times_of', $here->to) || ($isRound && MoreNumbers::startsWith($here->line, 'countless', $here->to));
    }

    /** "Others charge five thousand", "دوسرے پانچ ہزار مانگتے ہیں": between them and what they do stands at most the sum. */
    private static function isOthersRate(Span $here): bool
    {
        [$line, $clause] = [$here->line, $here->clause()];
        $verbs = array_filter(Words::spans('they_take', $line->text, $line->lang()), static fn (array $verb): bool => $clause->holds($verb[0], $verb[1]));

        return array_any(Nearby::free('others_alone', $line), static fn (array $who): bool => $clause->holds($who[0], $who[1]) && array_any($verbs, static fn (array $verb): bool => $verb[0] >= $who[1]
            && Nearby::words($line, $who[1], $verb[0]) - ($here->from >= $who[1] && $here->to <= $verb[0] ? Nearby::words($line, $here->from, $here->to) : 0) <= 1));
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
