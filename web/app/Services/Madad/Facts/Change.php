<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * Whether a line says itself that a price takes the place of another one. It does only when it names the old price as gone, and the
 * new one: "not 1,200 but 1,000", "1,000 instead of 1,200", in digits or in words. "Sorry, 1,000", "I can do 1,000" and "without the
 * printer it is 340" change nothing: a model can give the price of something else to a thing, and no list of words finds every such
 * sentence. So the price that is there stays, and the other one waits for the person.
 */
final class Change
{
    /** Words that say nothing about any thing. No "for", "with", "without" or "on" is among them: with these it can be another price. */
    private const SMALL = ['filler', 'links', 'is_words', 'rate_words', 'take_back', 'slip', 'but', 'thanks', 'instead_before', 'instead_after'];

    /** What can be said between a price and its change without a word about anything else. */
    private const TALK = ['filler', 'yes_weak', 'yes_strong', 'yes_named', 'thanks', 'friends', 'links', 'rejected', 'asks_less', 'not_words', 'haggles', 'looks', 'take_back'];

    /** They point at the price itself. "That one" can be another thing. */
    private const IT = ['it', "it's"];

    /** «اس کی قیمت» is "its price", and nobody knows whose. */
    private const ITS = '/(?<!\p{L})(?:[اُ]?س|is|us) (?:ک[ایے]|k[aei])(?!\p{L})/ui';

    /** Small words that join another thing to the name, and stand in no list as such. */
    private const JOINS = '/(?<!\p{L})(?:پر|par|[وف]?(?:لل|بال|عال)\p{L}+)(?!\p{L})/ui';

    private const SUMS = ['amount', 'number'];

    /** So many lines before it the price can stand that a line means without naming its thing. */
    private const WITHIN = 4;

    /**
     * The value that line [$at] says is no more, for the price [$value] in it.
     *
     * @param  list<Line>  $lines
     * @param  list<string>  $names  what the thing is called
     * @return list<int|float|string>|null null: the line says no such thing
     */
    public static function of(array $lines, int $at, Fact $value, array $names): ?array
    {
        $line = $lines[$at];
        $sentence = (new Span($line, $value->start, $value->end))->sentence(PHP_INT_MAX);
        $old = self::old($line, $sentence, $value);
        if ($old === null || Sentences::isAsked($line->text, $value->end) || ! self::isSmall($line, $sentence, self::SMALL, $names, [$value, $old])) {
            return null;
        }
        // "The table? Not 1,200 but 340." – "And the table?" – "Not 1,200 but 340.": without its name it is the price right before it, or none.
        $isIt = self::places($names, $sentence) !== [] || (! self::points(new Span($line, 0, mb_strlen($line->text, 'UTF-8'))) && self::isOnlySaid($line, $sentence) && self::isRightBefore($lines, $at, $old));

        return $isIt ? [$old->value] : null;
    }

    /**
     * One of the sums in line [$at] takes the place of [$price].
     *
     * @param  list<Line>  $lines
     * @param  list<string>  $names
     */
    public static function isOf(array $lines, int $at, Fact $price, array $names): bool
    {
        return array_any($lines[$at]->facts(), static fn (Fact $new): bool => in_array($new->kind, self::SUMS, true) && in_array($price->value, self::of($lines, $at, $new, $names) ?? [], false));
    }

    /**
     * "Not 1,200 but 1,000", "1,000 instead of 1,200": the line names [$price] as gone, whatever else it says. Enough for who said
     * yes to it, to take that back.
     */
    public static function isGone(Line $line, Fact $price): bool
    {
        return array_any($line->facts(), static function (Fact $new) use ($line, $price): bool {
            $old = in_array($new->kind, self::SUMS, true) ? self::old($line, (new Span($line, $new->start, $new->end))->sentence(PHP_INT_MAX), $new) : null;

            return $old !== null && $old->value == $price->value;
        });
    }

    /**
     * "The printer is 1,200. Sorry, not 1,200 but 1,000": further on in its own line the price is named as gone, in a sentence that says
     * nothing about another thing.
     *
     * @param  list<string>  $names
     */
    public static function isGoneLater(Line $line, Fact $price, array $names): bool
    {
        return array_any($line->facts(), static function (Fact $new) use ($line, $price, $names): bool {
            if ($new->start < $price->end || ! in_array($new->kind, self::SUMS, true) || Sentences::isAsked($line->text, $new->end)) {
                return false;
            }
            $all = (new Span($line, $new->start, $new->end))->sentence(PHP_INT_MAX);
            $sentence = new Span($line, max($all->from, $price->end), $all->to);
            $old = self::old($line, $sentence, $new);

            return $old !== null && $old->value == $price->value && ! self::points($sentence) && self::isSmall($line, $sentence, self::SMALL, $names, [$new, $old]);
        });
    }

    /**
     * "1,200. No, the cable is 340": the "no" behind the first price begins the next one, and turns nothing down. "1,200, no, that
     * is too much, I pay 900" does.
     */
    public static function isBeside(Line $line, Fact $fact): bool
    {
        $next = self::next($line, $fact, $fact->end);
        $between = $next === null ? '' : mb_substr($line->text, $fact->end, $next->start - $fact->end, 'UTF-8');

        return $next !== null && ! Words::has('rejected', $between, $line->lang()) && ! Words::has('thanks', $between, $line->lang());
    }

    /**
     * "The printer is 1,200, sorry, 1,000", "1,200, but it is 1,000": the number behind the price [$quote] that can be a price of the
     * same thing, for the line takes something back before it or says nothing else. The first one stays all the same.
     *
     * @param  list<string>  $names
     */
    public static function second(Span $quote, array $names): ?Fact
    {
        $line = $quote->line;
        // "200 flyers for 1,000": of the numbers in the words that were claimed one is the price.
        foreach (array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::SUMS, true) && $quote->holds($fact->start, $fact->end)) as $fact) {
            $next = self::next($line, $fact, $quote->to);
            if ($next !== null && (OtherValues::isGone($line, $fact) || self::isBare($line, $fact, $next, $names))) {
                return $next;
            }
        }

        return null;
    }

    /**
     * Between the two numbers and behind the second one stands nothing about any thing: "1,200, but it is 1,000".
     *
     * @param  list<string>  $names
     */
    private static function isBare(Line $line, Fact $fact, Fact $next, array $names): bool
    {
        $rest = new Span($line, $fact->end, (new Span($line, $next->start, $next->end))->clause()->to);

        return $next->kind === $fact->kind && ! Sentences::isAsked($line->text, $next->end) && ! self::points($rest) && self::isSmall($line, $rest, [...self::SMALL, 'with_yes', 'yes_weak', 'gives_way', 'comes_to'], $names, [$next]);
    }

    /** The first other sum behind [$from]. */
    private static function next(Line $line, Fact $fact, int $from): ?Fact
    {
        return array_find($line->facts(), static fn (Fact $next): bool => $next->start >= $from && in_array($next->kind, self::SUMS, true) && ! KeyFacts::same($next, $fact));
    }

    /**
     * The sentence names the thing and says its price, and not one word more: "The printer is 1,200 riyals." Of two prices for one
     * thing in one call this one is surely meant for it.
     *
     * @param  list<string>  $names
     */
    public static function isPlain(string $sentence, ?string $language, array $names, mixed $value): bool
    {
        $line = new Line(ref: '', text: $sentence, language: $language);
        $all = new Span($line, 0, mb_strlen($sentence, 'UTF-8'));
        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::SUMS, true) && $fact->value == $value));

        return $facts !== [] && self::places($names, $all) !== [] && self::isSmall($line, $all, ['links', 'is_words', 'rate_words'], $names, $facts);
    }

    /** The value that the sentence says is no more: "not 1,200 but 1,000", "1,000 instead of 1,200". */
    private static function old(Line $line, Span $sentence, Fact $value): ?Fact
    {
        $lang = $line->lang();

        return array_find($line->facts(), static function (Fact $fact) use ($line, $sentence, $value, $lang): bool {
            if (! in_array($fact->kind, self::SUMS, true) || ! $sentence->holds($fact->start, $fact->end) || $fact->start === $value->start || KeyFacts::same($fact, $value)) {
                return false;
            }

            return array_any(Words::spans('instead_before', $line->text, $lang), static fn (array $span): bool => $span[1] <= $fact->start && Nearby::words($line, $span[1], $fact->start) === 0)
                || array_any(Words::spans('instead_after', $line->text, $lang), static fn (array $span): bool => $span[0] >= $fact->end && Nearby::words($line, $fact->end, $span[0]) === 0)
                || (Nearby::isDenied(new Span($line, $fact->start, $fact->end)) && ! Nearby::isDenied(new Span($line, $value->start, $value->end)));
        });
    }

    /** What the line says besides this sentence is only talk. */
    private static function isOnlySaid(Line $line, Span $sentence): bool
    {
        return Nearby::isOnly(self::TALK, mb_substr($line->text, 0, $sentence->from, 'UTF-8'), $line->lang()) && Nearby::isOnly(self::TALK, mb_substr($line->text, $sentence->to, null, 'UTF-8'), $line->lang());
    }

    /**
     * [$old] is the last price of the same side, and nothing in between is about anything else: "5,000 a year?" and "Is that the last
     * price?" ask about that price.
     *
     * @param  list<Line>  $lines
     */
    private static function isRightBefore(array $lines, int $at, Fact $old): bool
    {
        $line = $lines[$at];
        $between = [];
        for ($n = $at - 1; $n >= max(0, $at - self::WITHIN); $n--) {
            $said = $lines[$n];
            $sums = array_values(array_filter($said->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::SUMS, true)));
            if ($said->side === $line->side && $said->speaker === $line->speaker && $sums !== []) {
                $last = $sums[count($sums) - 1];

                return $last->value == $old->value && preg_match('/[?؟]/u', mb_substr($said->text, $last->end, null, 'UTF-8')) !== 1 && array_all($between, static fn (Line $talk): bool => self::isAbout($talk, $last));
            }
            $between[] = $said;
        }

        return false;
    }

    /** The line says nothing about anything but the price [$value]. */
    private static function isAbout(Line $line, Fact $value): bool
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $isTime = static fn (Fact $fact): bool => $fact->kind === 'per' || ($fact->kind === 'duration' && Words::has('each', $text, $lang));
        $isIt = static fn (Fact $fact): bool => in_array($fact->kind, self::SUMS, true) && $fact->value == $value->value;
        $known = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'not' || $isTime($fact) || $isIt($fact));
        if (Nearby::asksAnything($text, $lang) && ! array_any($known, static fn (Fact $fact): bool => $fact->kind !== 'not') && ! Words::has('asks_less', $text, $lang)) {
            return false;
        }

        return Nearby::isOnly([...self::TALK, 'each'], $text, $lang, array_values(array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $known)));
    }

    /** "That one is not 1,200 but 340": something is pointed at, and nobody knows what. */
    private static function points(Span $area): bool
    {
        $text = $area->line->text;

        return preg_match(self::ITS, $area->text()) === 1 || array_any(Words::spans('this_one', $text, $area->line->lang()), static fn (array $span): bool => $area->holds($span[0], $span[1]) && ! in_array(mb_strtolower(mb_substr($text, $span[0], $span[1] - $span[0], 'UTF-8'), 'UTF-8'), self::IT, true));
    }

    /**
     * Every word there is one of [$lists], the name of the thing or one of [$values]. Another number is another thing or another
     * count of it.
     *
     * @param  list<string>  $lists
     * @param  list<string>  $names
     * @param  list<Fact>  $values
     */
    private static function isSmall(Line $line, Span $area, array $lists, array $names, array $values): bool
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $isKnown = static fn (Fact $fact): bool => in_array($fact->kind, ['not', 'per'], true) || array_any($values, static fn (Fact $value): bool => $fact->start < $value->end && $fact->end > $value->start);
        $facts = array_filter($line->facts(), static fn (Fact $fact): bool => $area->holds($fact->start, $fact->end));
        // "Without" is a "not" to the reader, «پر» is "but" and "on", and «للطابعة» is "for the printer" in one word.
        if (! array_all($facts, $isKnown) || preg_match(self::JOINS, $area->text()) === 1 || array_any(Words::spans('without', $text, $lang), static fn (array $span): bool => $area->holds($span[0], $span[1]))) {
            return false;
        }
        $free = [...self::places($names, $area), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_values($facts))];
        foreach ($lists as $list) {
            array_push($free, ...Words::spans($list, $text, $lang));
        }

        return array_all(Text::tokens($area->text(), $lang), static fn (object $token): bool => array_any($free, static fn (array $span): bool => $area->from + $token->start < $span[1] && $area->from + $token->end > $span[0]));
    }

    /**
     * @param  list<string>  $names
     * @return list<array{0: int, 1: int}> where the thing is named there
     */
    private static function places(array $names, Span $area): array
    {
        return $names === [] ? [] : array_values(array_filter(Words::places($names, $area->line->text, $area->line->lang()), static fn (array $place): bool => $area->holds($place[0], $place[1])));
    }
}
