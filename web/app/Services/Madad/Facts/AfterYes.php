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
    private const DEAL = ['filler', 'with_yes', 'links', 'tags', 'asks', 'asks_first', 'asks_else', 'asks_agreement', 'seals', 'any', 'thanks', 'ends_offer'];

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
            } elseif ($line->side !== null && self::isTakenBack($line, $value) && ! self::isAboutAnother($line, $lines[$i - 1], $value, $topicWords)) {
                return false;
            }
        }

        return true;
    }

    /** "Per month.", "Plus VAT.", "Sorry, I mean 5,000 riyals.", "Only if you pay today." */
    private static function isOfferChanged(Line $line, Value $value): bool
    {
        if (Belongs::isAdded($line->text, $line->lang())) {
            return true;
        }
        $start = Nearby::start($line);
        $isReplaced = Nearby::startsAt('take_back', $line, $start) || Nearby::startsAt('gives_way', $line, $start);

        return Nearby::startsAt('condition', $line, $start) || ($isReplaced && Answers::isOther($line->facts(), $value, [$value->kind, 'amount']));
    }

    /** "Actually no, that is too much.", "I did not say that.": every "not" is taken for one that is meant for the yes. */
    private static function isTakenBack(Line $line, Value $value): bool
    {
        foreach (['rejected', 'condition', 'hesitates'] as $list) {
            if (Nearby::free($list, $line) !== []) {
                return true;
            }
        }

        return Nearby::startsAt('take_back', $line, Nearby::start($line))
            || Answers::isDenied($line->text, $line->lang(), $value)
            || (Nearby::free('gives_way', $line) !== [] && Answers::isOther($line->facts(), $value, [$value->kind]));
    }

    /**
     * "Do you need hosting?" – "No, we don't need hosting.": the "no" is for the other thing the question names, and says
     * no more than that. "So you take it?" – "No." names no other thing: it is about the deal.
     *
     * @param  list<string>  $topicWords
     */
    private static function isAboutAnother(Line $line, Line $question, Value $value, array $topicWords): bool
    {
        $lang = $question->lang();
        $isElse = $question->side !== $line->side && Nearby::asksAnything($question->text, $lang) && (Words::has('asks_else', $question->text, $lang) || Words::has('any', $question->text, $lang));
        if (! $isElse || Nearby::isOnly(self::DEAL, $question->text, $lang, [...Answers::again($question->text, $lang, $value, $topicWords), ...Answers::yes($question->text, $lang)])) {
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
