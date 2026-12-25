<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * People go on talking after a yes. What either side says in the next lines can still take it back, or show that the
 * offer was not finished when the yes came.
 */
final class AfterYes
{
    /** So many lines are read on. */
    private const LINES = 3;

    /** The words of a question about the deal itself: "so you take it?", "shall we start?". */
    private const DEAL = ['filler', 'with_yes', 'links', 'tags', 'asks', 'asks_first', 'asks_else', 'asks_agreement', 'any', 'thanks', 'ends_offer'];

    /**
     * @param  list<Line>  $lines
     * @param  int  $offerAt  the line of the offer
     * @param  int  $from  the first line behind the yes and what belongs to it
     * @param  list<string>  $topicWords  what the source calls the thing it is about
     */
    public static function isStillYes(array $lines, int $offerAt, int $yesAt, int $from, Value $value, array $topicWords): bool
    {
        $offer = $lines[$offerAt];
        $isOpen = preg_match('/[.!?؟۔]["”»)]*\s*$/u', $offer->text) !== 1;
        for ($i = $from; $i <= $yesAt + self::LINES && isset($lines[$i]); $i++) {
            $line = $lines[$i];
            if ($line->side === $offer->side) {
                if (self::isOfferChanged($line, $value) || ($isOpen && ! self::isNothing($line))) {
                    return false;
                }
                $isOpen = false;
            } elseif ($line->side !== null && self::isOpenAgain($line, $lines[$i - 1], $value, $topicWords)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The side that said yes takes it back, or has another answer than yes when it is asked about the deal: "so we agree?"
     * – "on what?".
     *
     * @param  list<string>  $topicWords
     */
    private static function isOpenAgain(Line $line, Line $before, Value $value, array $topicWords): bool
    {
        $isAsked = $before->side !== $line->side && Nearby::asksAnything($before->text, $before->lang());
        if ($isAsked && self::isAboutDeal($before, $value, $topicWords)) {
            return Answers::yes($line->text, $line->lang()) === [] || Nearby::asksAnything($line->text, $line->lang()) || self::isTakenBack($line, $value);
        }

        return self::isTakenBack($line, $value) && ! ($isAsked && self::isMereNo($line, $before));
    }

    /**
     * "So you take it?", "shall we go on?": the question names no other thing, nor a time ("when do we start?").
     *
     * @param  list<string>  $topicWords
     */
    private static function isAboutDeal(Line $question, Value $value, array $topicWords): bool
    {
        [$text, $lang] = [$question->text, $question->lang()];

        return ! Words::has('seals', $text, $lang) && Nearby::isOnly(self::DEAL, $text, $lang, [...Answers::again($text, $lang, $value, $topicWords), ...Answers::yes($text, $lang)]);
    }

    /** "Per month.", "Plus VAT.", "Sorry, I mean 5,000 riyals.", "Sorry, it is not included.", "Only if you pay today." */
    private static function isOfferChanged(Line $line, Value $value): bool
    {
        if (Belongs::isAdded($line->text, $line->lang())) {
            return true;
        }
        if ($value->kind === 'scope' && ScopeGate::isTakenBack($line, $value)) {
            return true;
        }
        $start = Nearby::start($line);
        $isReplaced = Nearby::startsAt('take_back', $line, $start) || Nearby::startsAt('gives_way', $line, $start);

        return Nearby::startsAt('condition', $line, $start) || ($isReplaced && Answers::isOther($line->facts(), $value, [$value->kind, 'amount']));
    }

    /**
     * "Actually no, that is too much.", "but only with the app", "I did not say that.": every "not" is taken for one that is
     * meant for the yes.
     */
    private static function isTakenBack(Line $line, Value $value): bool
    {
        foreach (['rejected', 'condition', 'hesitates'] as $list) {
            if (Nearby::free($list, $line) !== []) {
                return true;
            }
        }
        $start = Nearby::start($line);

        // "بس" is "but" and "well": as the first word it is a "but".
        $but = array_filter(Nearby::free('but', $line), static fn (array $span): bool => $span[0] <= $start);

        return $but !== [] || Nearby::startsAt('take_back', $line, $start)
            || Answers::isDenied($line->text, $line->lang(), $value) || self::isOtherPrice($line, $value);
    }

    /** "Can we make it 4,500?"; "I pay 1,000 now" is a part of it. */
    private static function isOtherPrice(Line $line, Value $value): bool
    {
        $others = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === $value->kind && ! Nearby::stands('part', new Span($line, $fact->start, $fact->end), 'clause'));

        return Answers::isOther(array_values($others), $value, [$value->kind]);
    }

    /**
     * "Do you need hosting?" – "No, we don't need hosting.": the "no" is for the other thing that was asked for, and says
     * no more than that.
     */
    private static function isMereNo(Line $line, Line $question): bool
    {
        $lang = $question->lang();
        if (! Words::has('asks_else', $question->text, $lang) && ! Words::has('any', $question->text, $lang)) {
            return false;
        }
        $asked = array_map(static fn (Token $token): string => $token->word, Text::tokens($question->text, $lang));
        $again = array_filter(Text::tokens($line->text, $line->lang()), static fn (Token $token): bool => in_array($token->word, $asked, true));
        $nots = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'not');
        $free = array_map(static fn (Token|Fact $piece): array => [$piece->start, $piece->end], [...$again, ...$nots]);

        return Nearby::isOnly(['filler', 'with_yes', 'thanks', 'not_words'], $line->text, $line->lang(), [...Answers::no($line->text, $line->lang()), ...$free]);
    }

    private static function isNothing(Line $line): bool
    {
        return Nearby::isOnly(['filler', 'tags', 'thanks', 'with_yes'], $line->text, $line->lang(), Answers::yes($line->text, $line->lang()));
    }
}
