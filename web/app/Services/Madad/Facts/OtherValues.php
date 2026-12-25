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
        if (self::isGivenUp($line, $sentence, $fact) || self::isCountedAnew($line, $fact)) {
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
            return ! KeyFacts::same($fact, $next) && ! Sentences::isAsked($line->text, $next->end) && (self::givesWay($between, $lang) || ($words !== [] && Nearby::isOnly(['filler'], $between, $lang)));
        }

        return false;
    }

    /**
     * "Forty chairs, no, wait, the drivers eat with us as well, so forty six chairs": behind a "no" that begins its part the same
     * things are counted again.
     */
    private static function isCountedAnew(Line $line, Fact $fact): bool
    {
        $what = $fact->kind === 'number' ? MoreNumbers::next($line, $fact->end)[2] ?? null : null;
        if ($what === null) {
            return false;
        }
        [$text, $lang] = [$line->text, $line->lang()];
        $free = [...Words::spans('harmless', $text, $lang), ...Words::spans('no_what', $text, $lang), ...Answers::yes($text, $lang)];
        $starts = array_map(static fn (array $part): ?int => Nearby::wordAfter(new Span($line, $part[0], $part[1]), $part[0])[0] ?? null, Sentences::parts($text));
        $no = array_find(Words::spans('take_back', $text, $lang), static fn (array $span): bool => $span[0] >= $fact->end && in_array($span[0], $starts, true) && ! Nearby::isInside($span[0], $span[1], $free));

        return $no !== null && array_any($line->facts(), static fn (Fact $other): bool => $other->kind === 'number' && $other->start >= $no[1] && ! KeyFacts::same($other, $fact)
            && ((MoreNumbers::next($line, $other->end)[2] ?? null) === $what || self::isMadeIt($line, $other)));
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
