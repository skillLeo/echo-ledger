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
        // Nobody hides behind a polite "okay" when it is about a day or a wish, so there it holds as well once they talk of the next thing.
        $canTurn = $isFirm || ! $offer->isMoney();
        $turn = $canTurn ? max([$answer->turn(), ...array_map(static fn (Line $line): int => self::turn($line->text, $line->lang(), $offer), array_slice($lines, $yesAt + 1, $from - $yesAt - 1))]) : 0;
        for ($i = $from; $i <= $yesAt + self::LINES && isset($lines[$i]); $i++) {
            $line = $lines[$i];
            if ($line->side === $said->side) {
                // "No, sorry, I was wrong", "wait, not like that": who offers can take it back as well, right behind the yes.
                if ($turn === 0 && $i === $from && self::takesItBack($line, $lines[$i - 1], $offer)) {
                    return false;
                }
                if ($turn === 0 && (self::isOfferChanged($line, $offer, $isFirm, $offer->kind === 'price' && $offer->value?->fact !== null ? Change::isOf($lines, $i, $offer->value->fact, $offer->topicWords) : null) || ($isOpen && ! self::isNothing($line)))) {
                    return false;
                }
                $turn = max($turn, self::turn($line->text, $line->lang(), $offer));
                $isOpen = false;
                // "Okay, done." – "Done! Clever.": both sides have said it now.
                $isFirm = $isFirm || self::isYesBack($line, $offer);
                $canTurn = $canTurn || $isFirm;
            } elseif ($line->side !== null) {
                if (self::asksIntoIt($line, $offer)) {
                    continue;
                }
                if ($offer->kind === 'price' && $offer->value?->fact !== null && Change::isGone($line, $offer->value->fact)) {
                    return false;
                }
                // "And the spare parts are not included, only if a belt breaks": the next thing.
                $turn = $isFirm && Words::startsWithAnd($line->text, $line->lang()) ? max($turn, 1) : $turn;
                // A bare "okay" is a weaker word than "agreed", so it is taken back more easily.
                $isTaken = self::isCalledOff($line->text, $line->lang(), $offer) || match ($turn + ($isFirm ? 1 : 0)) {
                    0, 1 => self::isOpenAgain($line, $lines[$i - 1], $offer),
                    2 => self::startsBack($line, $lines[$i - 1], $offer),
                    default => false,
                };
                if ($isTaken) {
                    return false;
                }
                $turn = $canTurn ? max($turn, self::turn($line->text, $line->lang(), $offer)) : $turn;
            }
        }

        return true;
    }

    /** "Can't that be inside the ninety?" asks for another thing to go into the price they agreed to: the ninety stays. */
    private static function asksIntoIt(Line $line, Offer $offer): bool
    {
        [$text, $lang] = [$line->text, $line->lang()];
        if (preg_match('/^[^.!?؟۔,،;؛]*[?؟]\s*$/u', $text) !== 1 || Words::has('change', $text, $lang) || Words::has('rejected', $text, $lang) || Words::has('condition', $text, $lang)) {
            return false;
        }

        return array_any($offer->said($text, $lang), static fn (array $span): bool => preg_match('/\b(?:in|inside|within|part of) the $/ui', mb_substr($text, 0, $span[0], 'UTF-8')) === 1);
    }

    /** The side that offers says yes in its turn, in the first thing it says. */
    private static function isYesBack(Line $line, Offer $offer): bool
    {
        [$text, $lang] = [self::sentences($line)[0]->text ?? '', $line->lang()];

        return (Answers::yes($text, $lang) !== [] || Words::has('yes_strong', $text, $lang)) && ! Nearby::asksAnything($text, $lang) && self::turn($text, $lang, $offer) === 0 && Answers::no($text, $lang) === [];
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
        $line = $offer->read($text, $lang);
        $isOther = array_any($line->facts(), static fn (Fact $fact): bool => $offer->isRival($line, $fact) || ($fact->kind === 'amount' && ! $offer->isIt($fact)));

        // "Cash or online?" is still about this deal.
        $asks = array_any(self::sentences(new Line(ref: '', text: $text, language: $lang)), static fn (Line $one): bool => Nearby::asksAnything($one->text, $lang) && ! Answers::asksHow($one->text, $lang));

        return $isOther || $asks ? 2 : 1;
    }

    /** "Forget it", "I did not agree", or the value again with a "not" or "too much". */
    public static function isCalledOff(string $text, string $lang, Offer $offer): bool
    {
        $line = $offer->read($text, $lang);
        // "Don't cancel it."
        $isDenied = static fn (array $span): bool => array_any(Nearby::nots(new Span($line, $span[0], $span[1]), [$span]), static fn (array $not): bool => $not[1] <= $span[0] && Nearby::words($line, $not[1], $span[0]) === 0
            && ! Nearby::isOnly(['take_back'], mb_substr($text, $not[0], $not[1] - $not[0], 'UTF-8'), $lang));
        // "Ink cancel kar dein": in Urdu what is called off stands in front of it.
        $known = in_array($lang, ['ur', 'ur-Latn'], true) ? [...Words::places($offer->topicWords, $text, $lang), ...array_merge(...array_map(static fn (string $list): array => Words::spans($list, $text, $lang), ['it_words', 'not_wanted', 'whole_deal']))] : [];
        $isOther = static function (array $span) use ($line, $lang, $known): bool {
            $before = Nearby::wordBefore((new Span($line, $span[0], $span[1]))->clause(), $span[0]);

            return in_array($lang, ['ur', 'ur-Latn'], true) && $before !== null && ! Nearby::isInside($before[0], $before[1], $known) && Offer::names(mb_substr($line->text, $before[0], $before[1] - $before[0], 'UTF-8'), $lang) !== [];
        };
        if (array_any(Nearby::free('calls_off', $line), static fn (array $span): bool => ! $isDenied($span) && ! $isOther($span))) {
            return true;
        }
        // "Put some bread out, will you." – "Then no bread for anybody.": words that hold no value are called off by their thing.
        $said = $offer->value === null ? Words::places($offer->topicWords, $text, $lang) : $offer->said($text, $lang);
        foreach ($said as [$from, $to]) {
            $here = new Span($line, $from, $to);
            if (Nearby::nots($here) !== [] || Nearby::stands('rejected', $here, 'clause') || Nearby::isTurnedDown($here)) {
                return true;
            }
        }

        // "But the curtain, I don't agree to that", "let me think about the curtain again": the thing by its name.
        foreach (self::sentences($line) as $one) {
            $isNamed = Words::places($offer->topicWords, $one->text, $lang) !== [];
            $isOpen = Nearby::free('hesitates', $one) !== [] || array_any(Words::spans('yes_strong', $one->text, $lang), static fn (array $yes): bool => Nearby::nots(new Span($one, $yes[0], $yes[1]), [$yes]) !== []);
            if ($isNamed && $isOpen && ! Nearby::asksAnything($one->text, $lang)) {
                return true;
            }
        }

        return $offer->value !== null && self::isCancelled($line, $offer);
    }

    /**
     * "Cancel the kitchen", "no, cancel that": the thing by its name or by "it", and no other one in that part, or right behind the
     * word ("cancel the kitchen and send the ink"). "Cancel the cable for the printer" is for the cable, and "don't cancel the
     * printer", "without the printer" cancel nothing.
     */
    private static function isCancelled(Line $line, Offer $offer): bool
    {
        $lang = $line->lang();
        $cancels = array_values(array_filter(Nearby::free('cancel', $line), static fn (array $span): bool => ! Words::startsWith('without', mb_substr($line->text, $span[0], $span[1] - $span[0], 'UTF-8'), $lang)));
        $names = $cancels === [] ? [] : Words::places($offer->topicWords, $line->text, $lang);

        return array_any($cancels, static function (array $cancel) use ($line, $lang, $cancels, $names): bool {
            $part = (new Span($line, $cancel[0], $cancel[1]))->clause();
            $isDenied = array_any(Nearby::nots($part, $cancels), static fn (array $not): bool => ! Nearby::isOnly(['take_back'], mb_substr($line->text, $not[0], $not[1] - $not[0], 'UTF-8'), $lang) || ($not[0] >= $cancel[1] && Nearby::words($line, $cancel[1], $not[0]) <= 1));
            if ($isDenied) {
                return false;
            }
            $goesOn = static fn (array $name): bool => ($next = Nearby::wordAfter($part, $name[1])) === null || Nearby::isOnly(['and', 'links', 'filler', 'with_yes'], mb_substr($line->text, $next[0], $next[1] - $next[0], 'UTF-8'), $lang);
            if (array_any($names, static fn (array $name): bool => $name[0] >= $cancel[1] && $part->holds($name[0], $name[1]) && Nearby::words($line, $cancel[1], $name[0]) <= 1
                && Offer::names(mb_substr($line->text, $cancel[1], $name[0] - $cancel[1], 'UTF-8'), $lang) === [] && $goesOn($name))) {
                return true;
            }
            $known = [...$names, ...$cancels, ...Words::spans('it_words', $line->text, $lang)];
            $others = array_filter(Offer::names($part->text(), $lang), static fn (Token $token): bool => ! Nearby::isInside($part->from + $token->start, $part->from + $token->end, $known));

            return $others === [] && (array_any($names, static fn (array $name): bool => $part->holds($name[0], $name[1])) || Words::has('it_words', $part->text(), $lang));
        });
    }

    /**
     * It begins with "no", "actually", "but", "only if" or "too much". "And if" goes on to the next thing, and the "no" behind
     * "do you need hosting?" is for the hosting.
     */
    private static function startsBack(Line $line, Line $before, Offer $offer): bool
    {
        $rest = self::withoutNo($line, $before, $offer);
        if ($rest !== $line || self::namesAnother($line, $offer)) {
            return self::isTakenBack($rest, $offer);
        }
        $start = Nearby::start($line);
        if (self::isOnlyIf($line)) {
            return true;
        }
        if (Words::startsWithAnd(mb_substr($line->text, $start, null, 'UTF-8'), $line->lang()) || (self::isAsked($line, $before) && self::isMereNo($line, $before))) {
            return false;
        }

        return array_any(['take_back', 'but', 'condition', 'rejected', 'hesitates'], static fn (string $list): bool => Nearby::startsAt($list, $line, $start)) || Nearby::isRefusal($line->text, $line->lang());
    }

    /**
     * "No, sorry, I was wrong", "wait, not like that", "but I have to ask the owner": the first thing that the side of the offer says behind
     * the yes. "No extra cost" and "no problem" are no such "no", and the "no" to a question is for the question.
     */
    private static function takesItBack(Line $line, Line $before, Offer $offer): bool
    {
        $first = self::sentences($line)[0] ?? null;
        if ($first === null || self::isAsked($line, $before) || Nearby::asksAnything($first->text, $first->lang()) || self::withoutNo($line, $before, $offer) !== $line) {
            return false;
        }
        [$text, $lang, $start] = [$first->text, $first->lang(), Nearby::start($first)];
        // "Sorry, I mean 5,000" is another price, and those have their own rule.
        if (array_any($first->facts(), static fn (Fact $fact): bool => $offer->isRival($first, $fact))) {
            return false;
        }
        // "But the app is extra" says what costs more beside it. "But only this week", "but I have to ask the owner", "but not the curtain" are for this one.
        if (Nearby::startsAt('but', $first, $start)) {
            $isOpen = array_any(['hesitates', 'condition', 'only_if', 'rejected'], static fn (string $list): bool => Nearby::free($list, $first) !== []);
            $isThis = $offer->again($text, $lang) !== [] || $offer->touched($text, $lang) !== [] || Words::places($offer->topicWords, $text, $lang) !== [];

            return $isOpen || $isThis;
        }
        $backs = [...Words::spans('take_back', $text, $lang), ...Words::spans('slip', $text, $lang)];
        $yes = Answers::yes($text, $lang);
        $word = array_find($backs, static fn (array $span): bool => $span[0] === $start && ! Nearby::isInside($span[0], $span[1], $yes));
        // "No, thank you" and "no, no, all good" take nothing back.
        if ($word === null || $yes !== [] || array_any(['thanks', 'trusts', 'yes_named'], static fn (string $list): bool => Words::has($list, $text, $lang))) {
            return false;
        }
        $next = Nearby::wordAfter(new Span($first, 0, mb_strlen($text, 'UTF-8')), $word[1]);
        if (Nearby::isInside($word[0], $word[1], Answers::no($text, $lang))) {
            return $next === null || Nearby::isInside($next[0], $next[1], $backs) || preg_match('/[,،.!–—-]/u', mb_substr($text, $word[1], $next[0] - $word[1], 'UTF-8')) === 1;
        }
        // "Sorry, my phone rang" and "wait, I write it down" are about something else, "wait, not like that" is not.
        $small = [...$backs, ...Words::spans('rejected', $text, $lang)];

        return array_any($first->facts(), static fn (Fact $fact): bool => $fact->kind === 'not') || Answers::no($text, $lang) !== []
            || ! array_any(Offer::names($text, $lang), static fn (Token $token): bool => ! Nearby::isInside($token->start, $token->end, $small));
    }

    /** "And only if my partner agrees": it goes on with the deal, whatever word it begins with. */
    private static function isOnlyIf(Line $line): bool
    {
        return array_any(Nearby::free('only_if', $line), static fn (array $span): bool => $span[0] === 0 || Nearby::isOnly(['and', 'but', 'filler', 'with_yes', 'links'], mb_substr($line->text, 0, $span[0], 'UTF-8'), $line->lang()));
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

        return self::isTakenBack(self::withoutNo($line, $before, $offer), $offer) && ! ($isAsked && self::isMereNo($line, $before));
    }

    /**
     * "My tools stay in the car, the street is not safe." – "No no, the street is safe.": the "no" that begins the line is for
     * what the other side said right before it, when it goes on with a word of that which is none of the offer, or only
     * tells them not to worry. Nothing else in the line may speak against the deal: "no no, the wood is not needed any more".
     */
    private static function withoutNo(Line $line, Line $before, Offer $offer): Line
    {
        $lang = $line->lang();
        $no = Answers::no($line->text, $lang);
        $whole = new Span($line, 0, mb_strlen($line->text, 'UTF-8'));
        $at = 0;
        $next = Nearby::wordAfter($whole, 0);
        while ($next !== null && Nearby::isInside($next[0], $next[1], $no, touching: true)) {
            $at = $next[1];
            $next = Nearby::wordAfter($whole, $at);
        }
        if ($next === null || $at === 0 || $before->side === $line->side) {
            return $line;
        }
        $behind = static fn (string $text): Line => new Line(ref: $line->ref, text: $text, side: $line->side, speaker: $line->speaker, language: $lang);
        $end = Sentences::around($line->text, $next[0], $next[1], clauses: false)[1];
        $first = mb_substr($line->text, $at, $end - $at, 'UTF-8');
        if (Words::has('trusts', $first, $lang) && Nearby::isOnly(['trusts', 'filler', 'with_yes', 'links', 'thanks', 'friends'], $first, $lang, Answers::names($first, $lang))) {
            return $behind(mb_substr($line->text, $end, null, 'UTF-8'));
        }

        return self::isForThat($behind(mb_substr($line->text, $at, null, 'UTF-8')), mb_strlen($first, 'UTF-8'), $before, $offer) ? $behind('') : $line;
    }

    /**
     * What stands behind the "no" takes up a word of the line [$before] that has nothing to do with the offer, in its first
     * sentence of [$length] letters, and says nothing against the deal. "The dog does not bite" is for the dog; "we do not want
     * more paint" can be for all of it.
     */
    private static function isForThat(Line $rest, int $length, Line $before, Offer $offer): bool
    {
        [$text, $lang] = [$rest->text, $rest->lang()];
        $said = array_map(static fn (Token $token): string => $token->word, Text::tokens($before->text, $before->lang()));
        $own = [...$offer->again($text, $lang), ...$offer->touched($text, $lang)];
        $taken = array_filter(Offer::names($text, $lang), static fn (Token $token): bool => ! Nearby::isInside($token->start, $token->end, $own) && array_any($said, static fn (string $word): bool => Words::isAlike($word, $token->word, $lang)));
        if (! array_any($taken, static fn (Token $token): bool => $token->end <= $length) || self::isCalledOff($text, $lang, $offer) || self::isOtherPrice($rest, $offer)
            || array_any(['rejected', 'condition', 'hesitates'], static fn (string $list): bool => Nearby::free($list, $rest) !== [])
            || Words::has('elsewhere', $text, $lang) || Words::has('other_one', $text, $lang)) {
            return false;
        }

        return array_all(Sentences::parts($text), static function (array $part) use ($rest, $taken, $lang): bool {
            $here = new Span($rest, $part[0], $part[1]);

            return Nearby::nots($here) === [] || (array_any($taken, static fn (Token $token): bool => $here->holds($token->start, $token->end)) && ! Words::has('not_wanted', $here->text(), $lang));
        });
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
     *
     * @param  bool|null  $isGone  for a price: the line names it as gone. No other number takes the yes away: "sorry, the ink is 340"
     */
    private static function isOfferChanged(Line $line, Offer $offer, bool $isFirm, ?bool $isGone): bool
    {
        if (Belongs::isAdded($line->text, $line->lang())) {
            return true;
        }
        if ($offer->value?->kind === 'scope' && ScopeGate::isTakenBack($line, $offer->value)) {
            return true;
        }
        $start = Nearby::start($line);
        $isMore = $isFirm && ($offer->value?->fact === null || Words::startsWithAnd(mb_substr($line->text, $start, null, 'UTF-8'), $line->lang()));

        // "Okay. What if a glass is broken?" asks, and a question changes no offer. "If you take three of them, okay?" does.
        $end = Sentences::around($line->text, $start, $start, clauses: false)[1];
        $isAsked = preg_match('/[?؟]\s*$/u', mb_substr($line->text, $start, $end - $start, 'UTF-8')) === 1 && Words::has('goes_wrong', mb_substr($line->text, $start, $end - $start, 'UTF-8'), $line->lang());

        return (! $isMore && ! $isAsked && Nearby::startsAt('condition', $line, $start)) || self::isOnlyIf($line) || ($isGone ?? self::isReplaced($line, $offer));
    }

    /**
     * "Sorry, ten thousand.", "for you 8,500": the side that offers puts another value in its place. In "no, on Monday we are
     * full" the other day is the one they were asked for in the line [$before]. Behind a question of the other side the "no" can be
     * an answer that ends with its sentence: "is that every year?" – "No, only once. The support is 35 a month."
     */
    public static function isReplaced(Line $line, Offer $offer, ?Line $before = null): bool
    {
        if ($before !== null && self::isAsked($line, $before)) {
            $isEmpty = false;
            foreach (self::sentences($line) as $sentence) {
                if (($isEmpty && self::isOtherValue($sentence, $offer, $before)) || self::isReplacedIn($sentence, $offer, $before)) {
                    return true;
                }
                $isEmpty = Nearby::isOnly(['take_back', 'slip', 'filler', 'with_yes', 'links', 'thanks', 'not_words'], $sentence->text, $sentence->lang(), Answers::no($sentence->text, $sentence->lang()));
            }

            return false;
        }

        return self::isReplacedIn($line, $offer, $before);
    }

    /** @return list<Line> */
    private static function sentences(Line $line): array
    {
        $sentences = [];
        for ($at = 0, $length = mb_strlen($line->text, 'UTF-8'); $at < $length; $at = max($to, $at + 1)) {
            [$from, $to] = Sentences::around($line->text, $at, $at, clauses: false);
            $text = mb_substr($line->text, $from, max(0, $to - $from), 'UTF-8');
            if (preg_match('/[\p{L}\p{N}]/u', $text) === 1) {
                $sentences[] = new Line(ref: $line->ref, text: $text, side: $line->side, speaker: $line->speaker, language: $line->lang());
            }
        }

        return $sentences;
    }

    private static function isReplacedIn(Line $line, Offer $offer, ?Line $before): bool
    {
        $start = Nearby::start($line);
        if (! Nearby::startsAt('take_back', $line, $start) && ! Nearby::startsAt('gives_way', $line, $start)) {
            return false;
        }

        return self::isOtherValue($line, $offer, $before);
    }

    private static function isOtherValue(Line $line, Offer $offer, ?Line $before): bool
    {
        $asked = $before === null || $before->side === $line->side ? [] : $before->facts();
        $facts = array_values(array_filter($offer->withMore($line)->facts(), static fn (Fact $fact): bool => ! array_any($asked, static fn (Fact $other): bool => KeyFacts::same($fact, $other))));

        return self::isOther($facts, $offer, 'amount') || array_any($facts, static fn (Fact $fact): bool => $offer->isRival($line, $fact));
    }

    /**
     * "Actually no, that is too much.", "but only with the app", "I did not say that.": every "not" is taken for one that is
     * meant for the yes.
     */
    private static function isTakenBack(Line $line, Offer $offer): bool
    {
        $isAnother = self::namesAnother($line, $offer);
        if ($isAnother && self::saysNoBeside($line, $offer)) {
            return true;
        }
        $line = $isAnother ? self::withoutStart($line) : $line;
        foreach (['rejected', 'condition', 'hesitates'] as $list) {
            if (Nearby::free($list, $line) !== []) {
                return true;
            }
        }
        if ($isAnother) {
            return Words::has('not_wanted', $line->text, $line->lang()) && Answers::isDenied($line->text, $line->lang(), $offer);
        }
        $start = Nearby::start($line);

        // "بس" is "but" and "well": as the first word it is a "but".
        $but = array_filter(Nearby::free('but', $line), static fn (array $span): bool => $span[0] <= $start);

        return $but !== [] || Nearby::startsAt('take_back', $line, $start)
            || Answers::isDenied($line->text, $line->lang(), $offer) || self::isOtherPrice($line, $offer);
    }

    /**
     * "Sorry, the ink is 340", "no, 1,000": who said yes to a price names another number. The yes stays, and the other number waits
     * for the person; only words that do not want the thing, or that name the old price as gone, take the yes back.
     */
    private static function namesAnother(Line $line, Offer $offer): bool
    {
        return $offer->kind === 'price' && $offer->value?->fact !== null && self::isOtherValue($line, $offer, null);
    }

    /**
     * "No way, 7,000", "no, I don't agree, 1,000": beside the other number the line says no in a part of its own, and that part is about
     * nothing else. A mere "no" that it begins with is none ("no, the ink is 340"), and what names another thing is for that one:
     * "I am not in the office, the ink is 340".
     */
    private static function saysNoBeside(Line $line, Offer $offer): bool
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $start = mb_strlen($text, 'UTF-8') - mb_strlen(self::withoutStart($line)->text, 'UTF-8');
        if (array_any(Nearby::free('rejected', $line), static fn (array $span): bool => $span[0] < $start && $span[1] > $start)) {
            return true;
        }
        $free = Words::spans('not_included', $text, $lang);
        $sums = array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number'], true));
        // «ما أوافق»: one "no" for the reader, and more than the small word.
        $isWhole = static fn (string $said): bool => array_any(Answers::no($said, $lang), static fn (array $no): bool => ! Nearby::isOnly(['take_back', 'not_words', 'filler'], mb_substr($said, $no[0], $no[1] - $no[0], 'UTF-8'), $lang));
        // "No thanks, 1,000": nothing but the deal is in the whole line. "No thanks, the ink is 340" is for the ink.
        $isAlone = self::isOnlyDeal($text, $lang, $offer, array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $sums));

        // "No printer, just the ink for 340."
        $names = $lang === 'en' ? Words::places($offer->topicWords, $text, $lang) : [];
        $isNoThing = static fn (Span $here): bool => array_any(Nearby::nots($here, $free), static fn (array $not): bool => array_any($names, static fn (array $name): bool => $name[0] >= $not[1] && Nearby::words($line, $not[1], $name[0]) === 0));

        return array_any(Sentences::parts($text), static function (array $part) use ($line, $offer, $lang, $start, $free, $sums, $isWhole, $isAlone, $isNoThing): bool {
            $here = new Span($line, $part[0], $part[1]);
            if (array_any($sums, static fn (Fact $fact): bool => $fact->start < $part[1] && $fact->end > $part[0])) {
                return false;
            }
            $said = $here->text();
            $hasNo = $isWhole($said) || $isNoThing($here) || array_any(Nearby::nots($here, $free), static fn (array $not): bool => $not[0] >= $start);

            return ($hasNo && self::isOnlyDeal($said, $lang, $offer)) || ($isAlone && $part[1] > $start && Nearby::isRefusal($said, $lang));
        });
    }

    /** "Agreed. I don't want it.", "منظور ہے۔ مجھے نہیں چاہیے": right behind the yes a part of [$text] says no, and to nothing else. */
    public static function saysNo(string $text, string $lang, Offer $offer): bool
    {
        return self::saysNoBeside(new Line(ref: '', text: $text, language: $lang), $offer);
    }

    /**
     * [$text] names nothing but the thing of the offer and what one says about a deal: want, take, agree, pay.
     *
     * @param  list<array{0: int, 1: int}>  $known
     */
    private static function isOnlyDeal(string $text, string $lang, Offer $offer, array $known = []): bool
    {
        $deal = [...$known, ...Nearby::nots(new Span(new Line(ref: '', text: $text, language: $lang), 0, mb_strlen($text, 'UTF-8'))), ...Words::places($offer->topicWords, $text, $lang), ...Answers::yes($text, $lang), ...Answers::no($text, $lang),
            ...array_merge(...array_map(static fn (string $list): array => Words::spans($list, $text, $lang), ['rejected', 'not_words', 'not_wanted', 'more_of']))];

        return array_all(Offer::names($text, $lang), static fn (Token $name): bool => Nearby::isInside($name->start, $name->end, $deal, touching: true));
    }

    /** The line without the "no", "wait", "sorry" or "but" that it begins with. */
    private static function withoutStart(Line $line): Line
    {
        [$text, $lang] = [$line->text, $line->lang()];
        $small = [...Answers::no($text, $lang), ...array_merge(...array_map(static fn (string $list): array => Words::spans($list, $text, $lang), ['take_back', 'but', 'filler', 'slip']))];
        $whole = new Span($line, 0, mb_strlen($text, 'UTF-8'));
        $next = Nearby::wordAfter($whole, 0);
        while ($next !== null && Nearby::isInside($next[0], $next[1], $small, touching: true)) {
            $next = Nearby::wordAfter($whole, $next[1]);
        }

        return $next === null ? $line : new Line(ref: $line->ref, text: mb_substr($text, $next[0], null, 'UTF-8'), side: $line->side, speaker: $line->speaker, language: $lang);
    }

    /** "Can we make it 4,500?"; "I pay 1,000 now" is a part of it. */
    private static function isOtherPrice(Line $line, Offer $offer): bool
    {
        $others = array_filter($offer->withMore($line)->facts(), static fn (Fact $fact): bool => ! Nearby::stands('part', new Span($line, $fact->start, $fact->end), 'clause'));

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

        return array_any($facts, static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && ! $offer->isIt($fact) && ! $offer->isSameDay($fact));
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
