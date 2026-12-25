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
    /** So many lines back the talk was about the same thing. */
    private const LINES = 3;

    /** @param  list<string>  $topicWords  what the source calls the thing it is about */
    public static function counts(Span $here, Fact $fact, array $topicWords): bool
    {
        $line = $here->line;
        $clause = $here->clause();
        if (Nearby::stands('called_off', $here, 'clause') || (in_array($fact->kind, ['weekday', 'day'], true) && self::isEach($here))) {
            return false;
        }
        $names = array_filter(Words::places($topicWords, $line->text, $line->lang()), static fn (array $span): bool => $clause->holds($span[0], $span[1]));
        if ($names !== [] || Nearby::stands('happens', $here, 'clause') || Verbs::isAhead($clause, onlyFuture: $fact->kind === 'duration') || self::isOn($here, $fact)) {
            return true;
        }
        $sentence = $here->sentence(PHP_INT_MAX);

        return self::isOnlyDay($clause) && (self::isOnlyDay($sentence) || Nearby::stands('happens', $here, 'sentence'));
    }

    /**
     * "The new prices start from 5 March", "کام پانچ مارچ سے شروع ہوگا": the day something begins is its day. "Waiting since" and a
     * day that is called off are none. When the line before said that it begins, the day alone is enough: "Yes, from 5 March."
     *
     * @param  list<Line>  $before
     */
    public static function begins(Span $here, array $before): bool
    {
        $line = $here->line;
        $isFrom = Nearby::stands('from_day', $here, [1, null]) || Nearby::stands('from_day_behind', $here, [null, 0]);
        if (! $isFrom || Nearby::stands('called_off', $here, 'clause') || self::isEach($here)) {
            return false;
        }
        $clause = $here->clause();
        $last = end($before);
        $froms = array_filter(Words::spans('from_day', $line->text, $line->lang()), static fn (array $span): bool => $clause->holds($span[0], $span[1]) && $span[1] <= $here->from);
        $from = $froms === [] ? $here->from : end($froms)[0];

        return Nearby::stands('begins', $here, 'sentence') || ($last !== false && Words::has('begins', $last->text, $last->lang())
            && Nearby::words($line, $clause->from, $from) <= 1 && self::isOnlyDay(new Span($line, $from, $clause->to), ['from_day', 'from_day_behind']));
    }

    /**
     * The day of a payment: money is named with it, or it answers what was said about money ("And the balance?" – "Make it 7
     * May."). Every Sunday is no day.
     *
     * @param  list<Line>  $before
     */
    public static function isPaidOn(Span $here, array $before): bool
    {
        if (Nearby::stands('called_off', $here, 'clause') || self::isEach($here)) {
            return false;
        }

        return Nearby::stands('money_day', $here, 'sentence') || (self::isOnlyDay($here->clause(), ['make_it', 'of_the_month', 'every_month']) && self::isAboutMoney($here->line, $before));
    }

    /** "The binding takes a week", "ہفتہ لگے گا": the words beside it say that this long is needed. */
    public static function lasts(Span $here): bool
    {
        return MoreNumbers::isBehind($here->line, 'takes', $here->from) || MoreNumbers::startsWith($here->line, 'takes_behind', $here->to);
    }

    /** "Let us meet in April. The ninth, around noon.": the sentence before says what happens, this one only when. */
    public static function goesOn(Span $here): bool
    {
        $line = $here->line;
        $start = $here->sentence(PHP_INT_MAX)->from;
        $before = $start === 0 ? null : Nearby::wordBefore(new Span($line, 0, $start), $start);
        if ($before === null || ! self::isOnlyDay($here->clause()) || Nearby::stands('called_off', $here, 'sentence')) {
            return false;
        }
        $last = new Span($line, $before[0], $before[1]);

        return Nearby::stands('happens', $last, 'sentence') && ! Nearby::isDenied($last) && ! $last->isAsked()
            && array_any($line->facts(), static fn (Fact $fact): bool => $last->sentence(PHP_INT_MAX)->holds($fact->start, $fact->end) && in_array($fact->kind, ['month', 'date', 'weekday', 'day'], true));
    }

    /**
     * The line or one of the last ones speaks of paying.
     *
     * @param  list<Line>  $before
     */
    public static function isAboutMoney(Line $line, array $before): bool
    {
        return array_any([$line, ...array_slice($before, -self::LINES)], static fn (Line $one): bool => array_any(['money_day', 'share', 'pays'], static fn (string $list): bool => Words::has($list, $one->text, $one->lang())));
    }

    /** "The appointment is on 9 April", "ملاقات نو اپریل کو ہے": something is on that day. */
    private static function isOn(Span $here, Fact $fact): bool
    {
        if ($fact->kind === 'duration') {
            return false;
        }
        $clause = $here->clause();
        [$text, $lang] = [$here->line->text, $here->line->lang()];
        $words = [...Words::spans('is_on', $text, $lang)];

        return array_filter($words, static fn (array $span): bool => $clause->holds($span[0], $span[1]) && ($span[1] <= $here->from ? $span[0] > $clause->from && Nearby::words($here->line, $span[1], $here->from) === 0
            : $here->from > $clause->from && Nearby::words($here->line, $here->to, $span[0]) === 0)) !== [];
    }

    /** "Every Thursday" is no day but a habit. */
    private static function isEach(Span $here): bool
    {
        return Nearby::stands('each', $here, [0, null]);
    }

    /** @param  list<string>  $more  lists of more words that say nothing else */
    private static function isOnlyDay(Span $part, array $more = []): bool
    {
        $facts = array_filter($part->line->facts(), static fn (Fact $fact): bool => $part->holds($fact->start, $fact->end));

        return Nearby::isOnly(['around_day', 'filler', 'with_yes', 'yes_weak', 'harmless', 'day_after', 'tags', 'thanks', 'but', 'take_back', 'not_words', ...$more], $part->text(), $part->line->lang(),
            array_map(static fn (Fact $fact): array => [$fact->start - $part->from, $fact->end - $part->from], array_values($facts)));
    }
}
