<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/** A second value in the same line that takes the place of the first. */
final class OtherValues
{
    private const NUMBERS = ['amount', 'number', 'percent', 'duration', 'date', 'time', 'code'];

    private const DAYS = ['date', 'day', 'weekday', 'month'];

    private const SUMS = ['amount', 'number'];

    /** What takes the place of a sum is at most so many times as much, or as little. */
    private const TIMES = 2;

    /** "Eighteen people, well, nineteen": two counts of the same are this near to each other. */
    private const NEAR = 0.2;

    /** So many words may stand between a value and the "sorry" that takes it back. */
    private const SORRY = 4;

    /**
     * A second value takes the place of this one: "four thousand, sorry, five thousand", "it is 5,000 but for you 4,500",
     * "four thousand uh five thousand".
     */
    public static function isGone(Line $line, Fact $fact): bool
    {
        $lang = $line->lang();
        $sentence = (new Span($line, $fact->start, $fact->end))->sentence(PHP_INT_MAX);
        if (self::isGivenUp($line, $sentence, $fact) || self::isCountedAnew($line, $fact) || self::isSaidAnew($line, $fact)) {
            return true;
        }
        $isDay = in_array($fact->kind, self::DAYS, true);
        foreach ($line->facts() as $next) {
            if ($next->start < $fact->end || ! in_array($next->kind, $isDay ? [...self::NUMBERS, ...self::DAYS] : self::NUMBERS, true)) {
                continue;
            }
            $between = mb_substr($line->text, $fact->end, $next->start - $fact->end, 'UTF-8');
            $free = [...Words::spans('harmless', $between, $lang), ...Words::spans('no_what', $between, $lang), ...Answers::yes($between, $lang)];
            $sorry = array_filter(Words::spans('take_back', $between, $lang), static fn (array $span): bool => ! Nearby::isInside($span[0], $span[1], $free));
            $words = Text::tokens($between, $lang);
            // "Sorry" right behind the value is for it, however long the excuse is. Behind a day there is often a second one that
            // is about something else: "on Monday, sorry for the delay, Tuesday was a holiday".
            if ($sorry !== [] && (count($words) <= self::SORRY || (! $isDay && current($sorry)[0] === $words[0]->start))) {
                return true;
            }
            if ($next->kind !== $fact->kind || ! $sentence->holds($next->start, $next->end)) {
                return false;
            }

            // "5,000 or do we make it 4,500?" leaves both open.
            return ! KeyFacts::same($fact, $next) && ! Sentences::isAsked($line->text, $next->end) && (self::givesWay($between, $lang) || ($words !== [] && Nearby::isOnly(['filler'], $between, $lang)) || self::isCountedAgain($line, $fact, $next));
        }

        return false;
    }

    /**
     * The days of the line that this one takes the place of: "Tuesday I come … no, Tuesday is full, Wednesday then".
     *
     * @return list<Fact>
     */
    public static function before(Line $line, Fact $fact): array
    {
        return array_values(array_filter($line->facts(), static fn (Fact $first): bool => $first->end <= $fact->start && in_array($first->kind, self::DAYS, true) && ! KeyFacts::same($first, $fact) && self::isSaidAnew($line, $first)));
    }

    /**
     * "Forty chairs, no, wait, the drivers eat with us as well, so forty six chairs": behind a "no" that begins its part the same
     * things are counted again, or a number stands there alone. "Make it thirty" needs no "no".
     */
    private static function isCountedAnew(Line $line, Fact $fact): bool
    {
        if (! in_array($fact->kind, self::SUMS, true)) {
            return false;
        }
        $others = array_values(array_filter($line->facts(), static fn (Fact $other): bool => $other->start >= $fact->end && in_array($other->kind, self::SUMS, true)));
        if ($others !== [] && self::isNear($fact, $others[0], self::TIMES) && self::isMadeIt($line, $others[0]) && ! Sentences::isAsked($line->text, $others[0]->end)) {
            return true;
        }
        $what = $fact->kind === 'number' ? MoreNumbers::next($line, $fact->end)[2] ?? null : null;
        $no = $what === null ? null : self::no($line, $fact->end);

        return $no !== null && array_any($others, static function (Fact $other) use ($line, $fact, $what, $no): bool {
            $next = MoreNumbers::next($line, $other->end)[2] ?? null;

            return $other->kind === 'number' && $other->start >= $no[1] && ! KeyFacts::same($other, $fact) && ($next === $what || ($next === null && self::isNear($fact, $other, self::TIMES)) || self::isMadeIt($line, $other));
        });
    }

    /** "Eighteen people, well, nineteen with the baby": what is counted stands between them, and "well". */
    private static function isCountedAgain(Line $line, Fact $fact, Fact $next): bool
    {
        $what = $fact->kind === 'number' ? MoreNumbers::next($line, $fact->end) : null;
        if ($what === null || $what[1] > $next->start || ! self::isNear($fact, $next, 1 + self::NEAR) || MoreNumbers::isCounted($line, $next->end)) {
            return false;
        }

        return Nearby::words($line, $what[1], $next->start) > 0 && Nearby::isOnly(['filler'], mb_substr($line->text, $what[1], $next->start - $what[1], 'UTF-8'), $line->lang());
    }

    /**
     * "240 for the boiler, hang on, no, 260 with the valve", "I can do Thursday, oh wait, that is the bank holiday, so Friday
     * morning": behind a word that takes back and begins its part, a part that says nothing else says the value anew.
     */
    private static function isSaidAnew(Line $line, Fact $fact): bool
    {
        $isDay = in_array($fact->kind, self::DAYS, true);
        $no = $isDay || in_array($fact->kind, self::SUMS, true) ? self::no($line, $fact->end) : null;

        return $no !== null && array_any($line->facts(), static fn (Fact $other): bool => $other->start >= $no[1] && in_array($other->kind, $isDay ? self::DAYS : self::SUMS, true) && ! KeyFacts::same($other, $fact)
            && ! Sentences::isAsked($line->text, $other->end) && ($isDay || self::isNear($fact, $other, self::TIMES)) && self::isWholePart($line, $other));
    }

    /**
     * The first word behind [$at] that takes back and begins its part of the sentence.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function no(Line $line, int $at): ?array
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $free = [...Words::spans('harmless', $text, $lang), ...Words::spans('no_what', $text, $lang), ...Answers::yes($text, $lang)];
        $starts = [];
        foreach (Sentences::parts($text) as $part) {
            $span = new Span($line, $part[0], $part[1]);
            array_push($starts, Nearby::wordAfter($span, $part[0])[0] ?? null, Nearby::firstWord($span));
        }

        return array_find(Words::spans('take_back', $text, $lang), static fn (array $span): bool => $span[0] >= $at && in_array($span[0], $starts, true) && ! Nearby::isInside($span[0], $span[1], $free));
    }

    private static function isNear(Fact $fact, Fact $other, float $times): bool
    {
        return is_numeric($fact->value) && is_numeric($other->value) && $other->value > 0 && max($fact->value / $other->value, $other->value / max($fact->value, 1e-9)) <= $times;
    }

    /** The part of the sentence is the value and small words: "so Friday morning", "260 with the valve". "3,000 for the app" is another thing. */
    private static function isWholePart(Line $line, Fact $fact): bool
    {
        [$clause, $lang] = [(new Span($line, $fact->start, $fact->end))->clause(), $line->lang()];
        $behind = mb_substr($line->text, $fact->end, max(0, $clause->to - $fact->end), 'UTF-8');

        return Nearby::isOnly(['filler', 'links', 'with_yes', 'take_back', 'and', 'make_it', 'comes_to', 'day_word'], mb_substr($line->text, $clause->from, max(0, $fact->start - $clause->from), 'UTF-8'), $lang)
            && (Nearby::isOnly(['filler', 'links', 'with_yes', 'around_day'], $behind, $lang) || Words::startsWith('with_thing', $behind, $lang));
    }

    /** "No wait, more people are coming, make it thirty", "تیس کر لیں": the part says how many it shall be now, and no other thing. */
    private static function isMadeIt(Line $line, Fact $fact): bool
    {
        $clause = (new Span($line, $fact->start, $fact->end))->clause();

        return Nearby::isOnly(['make_it', 'filler', 'with_yes', 'links'], $clause->text(), $line->lang(), [[$fact->start - $clause->from, $fact->end - $clause->from]]) && Words::has('make_it', $clause->text(), $line->lang());
    }

    /** "That makes 5,000. But as you take two, I give you both for 4,500.": the next sentence makes a better offer for the same. */
    private static function isGivenUp(Line $line, Span $sentence, Fact $fact): bool
    {
        if (! in_array($fact->kind, ['amount', 'number'], true) || ! is_numeric($fact->value)) {
            return false;
        }
        $lang = $line->lang();
        $first = array_find(Sentences::parts($line->text), static fn (array $part): bool => $part[0] >= $sentence->to);
        if ($first === null) {
            return false;
        }
        $next = (new Span($line, $first[0], $first[1]))->sentence(PHP_INT_MAX);

        return Words::startsWith('but_then', $next->text(), $lang) && Words::has('gives_for', $next->text(), $lang)
            && array_any($line->facts(), static fn (Fact $other): bool => $next->holds($other->start, $other->end) && $other->kind === $fact->kind && is_numeric($other->value) && $other->value < $fact->value && $other->value >= $fact->value / 2);
    }

    /** "But for you I make it": and then the second value follows. "And we can do the app for" names another thing. */
    public static function givesWay(string $between, string $lang): bool
    {
        foreach (Words::spans('gives_way', $between, $lang) as [$from]) {
            $behind = mb_substr($between, $from, null, 'UTF-8');
            if (Nearby::isOnly(['gives_way', 'filler', 'with_yes', 'yes_weak', 'links', 'ends_offer', 'fee'], $behind, $lang)) {
                return true;
            }
        }

        return false;
    }
}
