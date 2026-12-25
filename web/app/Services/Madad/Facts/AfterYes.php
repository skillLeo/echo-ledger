<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/**
 * People go on talking after a yes. What either side says in the next lines can still take it back, or show that the
 * offer was not finished when the yes came.
 */
final class AfterYes
{
    /** So many lines are read on. */
    private const LINES = 3;

    /**
     * @param  list<Line>  $lines
     * @param  int  $offerAt  the line of the offer
     * @param  int  $from  the first line behind the yes and what belongs to it
     */
    public static function isStillYes(array $lines, int $offerAt, int $yesAt, int $from, Value $value): bool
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
            } elseif ($line->side !== null && self::isTakenBack($line, $lines[$i - 1], $value)) {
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
        $isTakenBack = Nearby::startsAt('take_back', $line, $start) && Answers::isOther($line->facts(), $value, [$value->kind, 'amount']);

        return $isTakenBack || Nearby::startsAt('condition', $line, $start) || Nearby::startsAt('gives_way', $line, $start);
    }

    /**
     * "Actually no, that is too much.", "I did not say that.": every "not" is taken for one that is meant for the yes. Only
     * a mere "no" to another question ("do you need hosting?") takes nothing back.
     */
    private static function isTakenBack(Line $line, Line $before, Value $value): bool
    {
        $lang = $line->lang();
        foreach (['rejected', 'condition', 'hesitates'] as $list) {
            if (Nearby::free($list, $line) !== []) {
                return true;
            }
        }
        if (! Nearby::startsAt('take_back', $line, Nearby::start($line)) && ! Answers::isDenied($line->text, $lang, $value)) {
            return Nearby::free('gives_way', $line) !== [] && Answers::isOther($line->facts(), $value, [$value->kind]);
        }
        $isAnswer = $before->side !== $line->side && (preg_match('/[?؟]/u', $before->text) === 1 || Nearby::asks(new Span($before, 0, mb_strlen($before->text, 'UTF-8'))));

        return ! ($isAnswer && Nearby::isOnly(['filler', 'with_yes', 'thanks'], $line->text, $lang, Answers::no($line->text, $lang)));
    }

    private static function isNothing(Line $line): bool
    {
        return Nearby::isOnly(['filler', 'tags', 'thanks', 'with_yes'], $line->text, $line->lang(), Answers::yes($line->text, $line->lang()));
    }
}
