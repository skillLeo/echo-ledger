<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;

/**
 * People go on talking after a yes. What either side says in the next lines can still take it back, or show that the
 * offer was not finished when the yes came. The further the talk has gone on to something else, the clearer it must be said:
 * the "no" behind "do you need hosting?" is for the hosting.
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
     */
    public static function isStillYes(array $lines, int $offerAt, int $yesAt, int $from, Answer $answer): bool
    {
        $said = $lines[$offerAt];
        $offer = $answer->offer;
        $isFirm = $answer->isFirm();
        $isOpen = preg_match('/[.!?؟۔]["”»)]*\s*$/u', $said->text) !== 1;
        $turn = $isFirm ? $answer->turn() : 0;
        for ($i = $from; $i <= $yesAt + self::LINES && isset($lines[$i]); $i++) {
            $line = $lines[$i];
            if ($line->side === $said->side) {
                if ($turn === 0 && (self::isOfferChanged($line, $offer, $isFirm) || ($isOpen && ! self::isNothing($line)))) {
                    return false;
                }
                $turn = max($turn, self::turn($line->text, $line->lang(), $offer));
                $isOpen = false;
            } elseif ($line->side !== null) {
                // A bare "okay" is a weaker word than "agreed", so it is taken back more easily.
                $isTaken = match ($turn + ($isFirm ? 1 : 0)) {
                    0, 1 => self::isOpenAgain($line, $lines[$i - 1], $offer),
                    2 => self::startsBack($line, $lines[$i - 1]) || self::isCalledOff($line->text, $line->lang(), $offer),
                    default => self::isCalledOff($line->text, $line->lang(), $offer),
                };
                if ($isTaken) {
                    return false;
                }
                $turn = $isFirm ? max($turn, self::turn($line->text, $line->lang(), $offer)) : $turn;
            }
        }

        return true;
    }

    /**
     * How far [$text] goes on to something else: 0 not at all, 1 it says something else, 2 it asks for another thing or names
     * another value. The next step ("when do we start?") still belongs to the deal.
     */
    public static function turn(string $text, string $lang, Offer $offer): int
    {
        if (trim($text) === '' || Answers::seals($text, $lang) !== []) {
            return 0;
        }
        $known = [...$offer->again($text, $lang), ...Answers::yes($text, $lang), ...Answers::no($text, $lang), ...Answers::names($text, $lang)];
        if (Nearby::isOnly([...self::DEAL, 'asks_next', 'take_back', 'not_words'], $text, $lang, $known)) {
            return 0;
        }
        $line = new Line(ref: '', text: $text, language: $lang);
        $isOther = array_any($line->facts(), static fn (Fact $fact): bool => $offer->isRival($line, $fact) || ($fact->kind === 'amount' && ! $offer->isIt($fact)));

        return $isOther || Nearby::asksAnything($text, $lang) ? 2 : 1;
    }

    /** "Forget it", "I did not agree", or the value again with a "not" or "too much". */
    public static function isCalledOff(string $text, string $lang, Offer $offer): bool
    {
        if (Words::has('calls_off', $text, $lang)) {
            return true;
        }
        $line = new Line(ref: '', text: $text, language: $lang);
        foreach ($offer->said($text, $lang) as [$from, $to]) {
            $here = new Span($line, $from, $to);
            if (Nearby::nots($here) !== [] || Nearby::stands('rejected', $here, 'clause') || Nearby::isTurnedDown($here)) {
                return true;
            }
        }

        return false;
    }

    /**
     * It begins with "no", "actually", "but", "only if" or "too much". "And if" goes on to the next thing, and the "no" behind
     * "do you need hosting?" is for the hosting.
     */
    private static function startsBack(Line $line, Line $before): bool
    {
        $start = Nearby::start($line);
        if (Words::startsWithAnd(mb_substr($line->text, $start, null, 'UTF-8'), $line->lang()) || (self::isAsked($line, $before) && self::isMereNo($line, $before))) {
            return false;
        }

        return array_any(['take_back', 'but', 'condition', 'rejected', 'hesitates'], static fn (string $list): bool => Nearby::startsAt($list, $line, $start)) || Nearby::isRefusal($line->text, $line->lang());
    }

    private static function isAsked(Line $line, Line $before): bool
    {
        return $before->side !== $line->side && Nearby::asksAnything($before->text, $before->lang());
    }

    /**
     * The side that said yes takes it back, or has another answer than yes when it is asked about the deal: "so we agree?"
     * – "on what?".
     */
    private static function isOpenAgain(Line $line, Line $before, Offer $offer): bool
    {
        $isAsked = self::isAsked($line, $before);
        if ($isAsked && self::isAboutDeal($before, $offer)) {
            return Answers::yes($line->text, $line->lang()) === [] || Nearby::asksAnything($line->text, $line->lang()) || self::isTakenBack($line, $offer);
        }

        return self::isTakenBack($line, $offer) && ! ($isAsked && self::isMereNo($line, $before));
    }

    /** "So you take it?", "shall we go on?": the question names no other thing, nor a time ("when do we start?"). */
    private static function isAboutDeal(Line $question, Offer $offer): bool
    {
        [$text, $lang] = [$question->text, $question->lang()];

        return Answers::seals($text, $lang) === [] && Nearby::isOnly(self::DEAL, $text, $lang, [...$offer->again($text, $lang), ...Answers::yes($text, $lang)]);
    }

    /**
     * "Per month.", "Plus VAT.", "Sorry, I mean 5,000 riyals.", "Sorry, it is not included.", "Only if you pay today." But "and if
     * something breaks, we come the same day" says one thing more, and so does any "if" behind words that have no value.
     */
    private static function isOfferChanged(Line $line, Offer $offer, bool $isFirm): bool
    {
        if (Belongs::isAdded($line->text, $line->lang())) {
            return true;
        }
        if ($offer->value?->kind === 'scope' && ScopeGate::isTakenBack($line, $offer->value)) {
            return true;
        }
        $start = Nearby::start($line);
        $isMore = $isFirm && ($offer->value?->fact === null || Words::startsWithAnd(mb_substr($line->text, $start, null, 'UTF-8'), $line->lang()));

        return (! $isMore && Nearby::startsAt('condition', $line, $start)) || self::isReplaced($line, $offer);
    }

    /**
     * "Sorry, ten thousand.", "for you 8,500": the side that offers puts another value in its place. In "no, on Monday we are
     * full" the other day is the one they were asked for in the line [$before].
     */
    public static function isReplaced(Line $line, Offer $offer, ?Line $before = null): bool
    {
        $start = Nearby::start($line);
        if (! Nearby::startsAt('take_back', $line, $start) && ! Nearby::startsAt('gives_way', $line, $start)) {
            return false;
        }
        $asked = $before === null || $before->side === $line->side ? [] : $before->facts();
        $facts = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => ! array_any($asked, static fn (Fact $other): bool => KeyFacts::same($fact, $other))));

        return self::isOther($facts, $offer, 'amount') || array_any($facts, static fn (Fact $fact): bool => $offer->isRival($line, $fact));
    }

    /**
     * "Actually no, that is too much.", "but only with the app", "I did not say that.": every "not" is taken for one that is
     * meant for the yes.
     */
    private static function isTakenBack(Line $line, Offer $offer): bool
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
            || Answers::isDenied($line->text, $line->lang(), $offer) || self::isOtherPrice($line, $offer);
    }

    /** "Can we make it 4,500?"; "I pay 1,000 now" is a part of it. */
    private static function isOtherPrice(Line $line, Offer $offer): bool
    {
        $others = array_filter($line->facts(), static fn (Fact $fact): bool => ! Nearby::stands('part', new Span($line, $fact->start, $fact->end), 'clause'));

        return $offer->value !== null && self::isOther(array_values($others), $offer);
    }

    /**
     * One of [$facts] is another value of the kind that was offered, or of [$also].
     *
     * @param  list<Fact>  $facts
     */
    private static function isOther(array $facts, Offer $offer, string ...$also): bool
    {
        $kinds = [...$also, ...($offer->value === null ? [] : [$offer->value->kind])];

        return array_any($facts, static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && ! $offer->isIt($fact));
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
