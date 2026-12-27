<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * Gate 3: the other side said yes to exactly this. It counts only in a call and from the other side. There are two ways to
 * tell what a yes is for. It says the value again ("twelve nine it is"): then it counts also after some talk about it. Or it
 * is the first thing they answer, and the side that named the value has given reasons at most since then. "Yes, but",
 * "inshallah" and a new number are none. It makes a fact `accepted`, never a deal: that needs a read back or the person's
 * own "Right".
 */
final class AgreedGate
{
    /** A bare yes comes within so many lines, and so long after the last word about the value. */
    private const MAX_LINES = 6;

    private const MAX_MS = 60_000;

    /** One that says the value again: people haggle in between. */
    private const NAMED_LINES = 12;

    private const NAMED_MS = 180_000;

    /** "Yes." – "But only with the app.": what the same person says within this time belongs to the answer. */
    private const TAIL_MS = 4000;

    private const TAIL_LINES = 3;

    /** People talk over each other a little; an answer that starts earlier was to something else. */
    private const OVERLAP_MS = 1000;

    private const ECHO_MS = 200;

    /** So many words may follow a price in its own sentence when they do not say what it is for. */
    private const MAX_WORDS_BEHIND = 4;

    /** What is asked with nothing in it but these words asks about the value itself. */
    private const ABOUT_IT = ['tags', 'filler', 'ends_offer', 'links', 'asks_agreement'];

    /**
     * @param  list<Line>  $lines  the whole call, in order
     * @return Span|Refusal the words of the yes, cut from our own line
     */
    public static function find(array $lines, Offer $offer, string $yesRef, string $yesQuote): Span|Refusal
    {
        $refs = array_map(static fn (Line $line): string => $line->ref, $lines);
        [$at, $yesAt] = [array_search($offer->quote->line->ref, $refs, true), array_search($yesRef, $refs, true)];
        if ($at === false || $yesAt === false) {
            return Refusal::NoLine;
        }
        $found = self::isAnswered($lines, $at, $yesAt, $offer, $yesQuote);
        if ($found !== Refusal::Later) {
            return $found;
        }
        // People come back to a value: "let us meet in the middle, and the eight stay as they are". The yes is for that then.
        for ($i = $yesAt - 1; $i > $at; $i--) {
            $again = $lines[$i]->side === $offer->quote->line->side && $lines[$i]->clear ? self::again($lines[$i], $offer) : null;
            if ($again !== null) {
                $nearer = self::isAnswered($lines, $i, $yesAt, $again, $yesQuote);

                return $nearer instanceof Span ? $nearer : $found;
            }
        }

        return $found;
    }

    /**
     * The yes closes the deal and is for this day, or, when a weak one is enough, says the day again: "If we start on the first …"
     * – "The first. Okay, good." But "the shop opened on the sixteenth" – "the sixteenth, okay" agrees to nothing.
     */
    public static function isForDay(Span $yes, Offer $offer, bool $mustBeNamed): bool
    {
        $answer = new Answer($yes->line->text, $yes->line->lang(), $offer, [$yes->from, $yes->to]);

        return $mustBeNamed ? $answer->isNamed() : $answer->isStrong();
    }

    /** The same offer where [$line] says its value again, and does not turn it down, look back at it or make it depend on something. */
    private static function again(Line $line, Offer $offer): ?Offer
    {
        foreach (array_reverse($offer->said($line->text, $line->lang())) as [$from, $to]) {
            $here = new Span($line, $from, $to);
            if (Nearby::nots($here) === [] && ! array_any(['rejected', 'past', 'condition', 'maybe', 'elsewhere'], static fn (string $list): bool => Nearby::stands($list, $here, 'clause'))) {
                return $offer->at($here);
            }
        }

        return null;
    }

    /** @param  list<Line>  $lines */
    private static function isAnswered(array $lines, int $at, int $yesAt, Offer $offer, string $yesQuote): Span|Refusal
    {
        [$said, $line] = [$lines[$at], $lines[$yesAt]];
        if ($said->side === null || $line->side === null || $said->side === $line->side) {
            return Refusal::Side;
        }
        $yes = QuoteGate::find($line, $yesQuote);
        if ($yes instanceof Refusal) {
            return $yes;
        }
        if (self::isEcho($said, $line)) {
            return Refusal::Echo;
        }
        if ($yesAt <= $at || (int) $line->startMs - (int) $said->endMs < -self::OVERLAP_MS) {
            return Refusal::Later;
        }
        if ($offer->value?->soft === true || self::isChoice($offer)) {
            return Refusal::Doubt;
        }
        $answer = new Answer($line->text, $line->lang(), $offer, [$yes->from, $yes->to]);
        if ($answer->isForAnother(array_values(array_filter(array_slice($lines, max(0, $at - self::NAMED_LINES), $yesAt - max(0, $at - self::NAMED_LINES)), static fn (Line $one): bool => $one->side === $said->side)))) {
            return Refusal::NoYes;
        }
        // One word of a condition says too little to look past other answers: "the papers are in the car".
        $isNamed = ($answer->isNamed() && $offer->value?->fact !== null) || ($answer->isForTopic() && self::isLastPrice($lines, $at, $yesAt, $offer));
        $between = $isNamed ? self::isTooFar($lines, $at, $yesAt, $answer) : self::cameFirst($lines, $at, $yesAt, $offer);
        if ($between !== null) {
            return $between;
        }

        return self::asksForYes($lines, $at, $yesAt, $answer) && self::isAgreed($lines, $at, $yesAt, $answer) ? $yes : Refusal::NoYes;
    }

    /**
     * Nobody named another price since. The one who asks may have tried a number, but the side that offers did not take it up.
     *
     * @param  list<Line>  $lines
     */
    private static function isLastPrice(array $lines, int $at, int $yesAt, Offer $offer): bool
    {
        return array_all(range($at + 1, max($at + 1, $yesAt - 1)), static fn (int $i): bool => $i >= $yesAt || ($lines[$i]->clear && array_all($offer->withMore($lines[$i])->facts(), static fn (Fact $fact): bool => self::isNoPrice($lines, $i, $fact, $offer))));
    }

    /** @param  list<Line>  $lines */
    private static function isNoPrice(array $lines, int $at, Fact $fact, Offer $offer): bool
    {
        $line = $lines[$at];

        return match ($fact->kind) {
            'amount' => $offer->isIt($fact),
            'number' => $line->side !== $offer->quote->line->side || $offer->said($line->text, $line->lang()) !== [] || ! $offer->isRival($line, $fact) || Nearby::stands('id_before', new Span($line, $fact->start, $fact->end), [1, null])
                // "We close at twelve." – "Good, then we make it twelve for you."
                || array_any($lines[$at - 1]->facts(), static fn (Fact $said): bool => in_array($said->kind, ['time', 'date', 'duration'], true) && Words::places([$fact->text], $said->text, $line->lang()) !== []),
            default => true,
        };
    }

    /**
     * The answer is a yes to this and nothing but a yes, and what is said in the next lines does not take it back.
     *
     * @param  list<Line>  $lines
     */
    private static function isAgreed(array $lines, int $offerAt, int $yesAt, Answer $answer): bool
    {
        $line = $lines[$yesAt];
        $rest = '';
        for ($i = $yesAt + 1; $i <= $yesAt + self::TAIL_LINES; $i++) {
            $next = $lines[$i] ?? null;
            if ($next === null || $next->side !== $line->side || (int) $next->startMs - (int) $lines[$i - 1]->endMs > self::TAIL_MS) {
                break;
            }
            if (! $next->clear) {
                return false;
            }
            $rest .= ' '.$next->text;
        }
        // "I told you, 5,000. Do you hear me?" – "Yes.": it says only that they hear.
        $isReminder = Words::has('reminds', $lines[$offerAt]->text, $lines[$offerAt]->lang());
        // What a second engine heard here must be a yes too.
        foreach ([$answer, ...($line->second === null ? [] : [new Answer($line->second, $line->lang(), $answer->offer)])] as $heard) {
            if (! $heard->isClearYes($rest, mustBeStrong: $isReminder)) {
                return false;
            }
        }

        return AfterYes::isStillYes($lines, $offerAt, $yesAt, $i, $answer);
    }

    /**
     * A yes that says the value again is for it, also when it comes after some haggling, unless the offer was taken back
     * meanwhile. From far away it must close the deal by itself, and the side that offers may not have said the value again
     * nearer to it.
     *
     * @param  list<Line>  $lines
     */
    private static function isTooFar(array $lines, int $at, int $yesAt, Answer $answer): ?Refusal
    {
        for ($i = $at + 1; $i < $yesAt; $i++) {
            $between = $lines[$i];
            if (! $between->clear || $between->side === null) {
                return Refusal::Unclear;
            }
            if ($between->side === $lines[$at]->side && (AfterYes::isReplaced($between, $answer->offer, $lines[$i - 1]) || AfterYes::isCalledOff($between->text, $between->lang(), $answer->offer))) {
                return Refusal::Later;
            }
        }
        $isNear = $yesAt - $at <= self::NAMED_LINES && (int) $lines[$yesAt]->startMs - (int) $lines[$at]->endMs <= self::NAMED_MS;
        if ($isNear) {
            return null;
        }
        $isNearer = array_any(array_slice($lines, $at + 1, $yesAt - $at - 1), static fn (Line $line): bool => $line->side === $lines[$at]->side && $answer->offer->said($line->text, $line->lang()) !== []);

        return $answer->isStrong() && ! $isNearer ? null : Refusal::Later;
    }

    /**
     * A yes that does not say what it is for is the next thing the other side says, and meanwhile the side that named the
     * value asked for nothing else and named nothing else.
     *
     * @param  list<Line>  $lines
     */
    private static function cameFirst(array $lines, int $at, int $yesAt, Offer $offer): ?Refusal
    {
        [$said, $line] = [$lines[$at], $lines[$yesAt]];
        $behind = mb_substr($said->text, $offer->quote->sentence(PHP_INT_MAX)->to, null, 'UTF-8');
        if ($yesAt - $at > self::MAX_LINES || self::goesOn($offer) || self::turnsAway($behind, $said->lang(), $offer)) {
            return Refusal::Later;
        }
        $last = $said;
        for ($i = $at + 1; $i < $yesAt; $i++) {
            $between = $lines[$i];
            if (! $between->clear || $between->side === null) {
                return Refusal::Unclear;
            }
            if ($between->side === $line->side ? ! self::isNothing($between) : self::turnsAway($between->text, $between->lang(), $offer)) {
                return Refusal::Later;
            }
            $last = $between->side === $said->side ? $between : $last;
        }

        return (int) $line->startMs - (int) $last->endMs > self::MAX_MS ? Refusal::Later : null;
    }

    /**
     * In the sentence of the value itself the side that names it goes on to something else: asks for another thing, or says so
     * much about a price that a "yes" may be for that. It may still say what the price is for and how often it is paid.
     */
    private static function goesOn(Offer $offer): bool
    {
        $line = $offer->quote->line;
        $lang = $line->lang();
        $text = mb_substr($line->text, $offer->quote->to, max(0, $offer->quote->sentence(PHP_INT_MAX)->to - $offer->quote->to), 'UTF-8');
        if (self::isAboutIt($text, $lang, $offer)) {
            return false;
        }
        $rest = $offer->read($text, $lang);
        // Behind "for you" a question can begin without a comma: "for you can you also do the app".
        $known = [...Words::spans('tags', $text, $lang), ...Words::spans('links', $text, $lang)];
        foreach (['moves_on', 'asks', 'asks_first'] as $list) {
            if (array_any(Nearby::free($list, $rest), static fn (array $span): bool => ! Nearby::isInside($span[0], $span[1], $known))) {
                return true;
            }
        }
        if (! $offer->isMoney()) {
            return self::namesAnother($rest, $offer);
        }

        // "2,000 riyals | a month | for the support": how often it is paid stands in between.
        $often = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $text, $lang), Belongs::HOW_OFTEN));
        $at = max([0, ...array_column(array_filter($often, static fn (array $span): bool => Nearby::words($rest, 0, $span[0]) === 0), 1)]);
        $what = mb_substr($text, $at, null, 'UTF-8');

        return ! Words::startsWith('describes', $what, $lang) && count(Text::tokens($what, $lang)) > self::MAX_WORDS_BEHIND;
    }

    /**
     * The sentences behind it, and the next lines of the same side, turn to something else: they ask for another thing, name
     * another value, or say "I will send you the offer". Behind a price whatever is not about it does: "the weather is nice
     * today". Behind a day, a number or a condition there may be a reason: "after that I have bought the lamb".
     */
    private static function turnsAway(string $text, string $lang, Offer $offer): bool
    {
        if (self::isAboutIt($text, $lang, $offer)) {
            return false;
        }
        if ($offer->isMoney()) {
            return true;
        }
        $rest = $offer->read($text, $lang);
        foreach (Sentences::parts($text) as [$from, $to]) {
            $part = new Span($rest, $from, $to);
            $isAsked = preg_match('/^\s*[?؟]/u', mb_substr($text, $to, null, 'UTF-8')) === 1 || Nearby::asks($part);
            if ($isAsked && ! Nearby::isOnly(self::ABOUT_IT, $part->text(), $lang, $offer->again($part->text(), $lang))) {
                return true;
            }
        }
        $known = [...Words::spans('tags', $text, $lang), ...Words::spans('links', $text, $lang)];

        return array_any(Nearby::free('moves_on', $rest), static fn (array $span): bool => ! Nearby::isInside($span[0], $span[1], $known)) || self::namesAnother($rest, $offer);
    }

    /** It holds only "okay?", the same value again, what belongs to it and what it is for. */
    private static function isAboutIt(string $text, string $lang, Offer $offer): bool
    {
        return Nearby::isOnly(['tags', 'filler', 'ends_offer'], $text, $lang, $offer->again($text, $lang)) || Belongs::isAdded($text, $lang) || self::isSamePlan($text, $lang, $offer);
    }

    /**
     * "Half now | and half after the test run. Okay, done.": the shares of one payment are agreed to together. What costs
     * something of its own is no share.
     */
    private static function isSamePlan(string $text, string $lang, Offer $offer): bool
    {
        if ($offer->kind !== 'payment' || $offer->value?->kind !== 'percent' || Nearby::asksAnything($text, $lang) || Words::has('or_words', $text, $lang)) {
            return false;
        }
        $line = $offer->read($text, $lang);

        return array_all(Sentences::parts($text), static function (array $part) use ($text, $lang, $line): bool {
            $said = mb_substr($text, $part[0], $part[1] - $part[0], 'UTF-8');
            $facts = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->start >= $part[0] && $fact->end <= $part[1]);
            $isShare = Words::has('halves', $said, $lang) || Words::startsWith('the_rest', $said, $lang) || array_any($facts, static fn (Fact $fact): bool => $fact->kind === 'percent');

            return ($isShare && ! array_any($facts, static fn (Fact $fact): bool => $fact->kind === 'amount')) || Nearby::isOnly(['filler', 'with_yes', 'tags'], $said, $lang, Answers::yes($said, $lang));
        });
    }

    /** "Hosting is 300 riyals." behind a price, "or on Monday" behind a day: the yes is for that then. "Forty pages" is no price. */
    private static function namesAnother(Line $rest, Offer $offer): bool
    {
        $kinds = match (true) {
            $offer->value === null, $offer->value->fact === null => [],
            $offer->isMoney() => ['amount', 'percent', 'number'],
            default => [$offer->value->kind],
        };
        $same = $offer->said($rest->text, $rest->lang());

        return array_any($rest->facts(), static fn (Fact $fact): bool => in_array($fact->kind, $kinds, true) && ! Nearby::isInside($fact->start, $fact->end, $same)
            && ($fact->kind !== 'number' || $offer->value?->kind === 'number' || ! Offer::isCount($rest, $fact->end)));
    }

    /**
     * "Shall we say 5,000?", "5,000, okay?" and "do we cancel it?" ask for a yes, and so does a question for a day, a number
     * or a thing. "Did you say 5,000?" and "is 5,000 a problem?" do not. "Five thousand?" does when the answer says it again.
     *
     * @param  list<Line>  $lines
     */
    private static function asksForYes(array $lines, int $at, int $yesAt, Answer $answer): bool
    {
        $offer = $answer->offer;
        $said = $offer->quote->line;
        if (! $offer->quote->isAsked() && ! Nearby::asks($offer->quote)) {
            $isAskedLater = Nearby::asksAnything(mb_substr($said->text, $offer->quote->to, null, 'UTF-8'), $said->lang())
                || array_any(array_slice($lines, $at + 1, $yesAt - $at - 1), static fn (Line $between): bool => $between->side === $said->side && Nearby::asksAnything($between->text, $between->lang()));

            return ! $isAskedLater || ! self::has('asks_again', $offer);
        }
        if (self::has('asks_again', $offer)) {
            return false;
        }

        return ! $offer->isMoney() || $answer->isNamed() || self::has('asks_agreement', $offer) || self::has('tags', $offer);
    }

    /** The sentence of the offer holds a phrase of [$list]. */
    private static function has(string $list, Offer $offer): bool
    {
        $sentence = $offer->quote->sentence(PHP_INT_MAX);

        return array_any(Nearby::free($list, $offer->quote->line), static fn (array $span): bool => $sentence->holds($span[0], $span[1]));
    }

    /**
     * "5,000, or 4,000 without the app": a yes to that does not say to which one. A price that is given up is no choice, but the yes
     * behind "5,000, sorry, 4,000" is none to the 5,000 either.
     */
    private static function isChoice(Offer $offer): bool
    {
        if ($offer->value === null) {
            return false;
        }
        [$sentence, $line] = [$offer->quote->sentence(PHP_INT_MAX), $offer->quote->line];
        if ($offer->isMoney() && self::isOneOfTwo($offer, $sentence)) {
            return true;
        }
        if ($offer->kind === 'price' && array_any($line->facts(), static fn (Fact $fact): bool => $offer->isIt($fact) && $offer->quote->holds($fact->start, $fact->end) && OtherValues::isGone($line, $fact))) {
            return true;
        }
        $isQuestion = $offer->quote->isAsked() || Nearby::asks($offer->quote);
        $isPlan = self::isSamePlan(mb_substr($line->text, $sentence->from, $sentence->to - $sentence->from, 'UTF-8'), $line->lang(), $offer);
        $kinds = $isQuestion ? ['amount', 'percent', 'number'] : ($isPlan ? ['amount'] : ['amount', 'percent']);

        return array_any($line->facts(), static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end) && in_array($fact->kind, $kinds, true)
            && ! OtherValues::isGone($line, $fact) && ! $offer->isIt($fact));
    }

    /** "Half now, or all of it at the end": there is another way to pay it on the other side of the "or". "By cheque or cash" is none. */
    private static function isOneOfTwo(Offer $offer, Span $sentence): bool
    {
        $line = $offer->quote->line;

        return array_any(Nearby::free('or_words', $line), static function (array $or) use ($offer, $line, $sentence): bool {
            if (! $sentence->holds($or[0], $or[1])) {
                return false;
            }
            [$from, $to] = $offer->quote->from >= $or[1] ? [$sentence->from, $or[0]] : [$or[1], $sentence->to];
            $other = mb_substr($line->text, $from, max(0, $to - $from), 'UTF-8');

            return array_any(['all_of_it', 'halves', 'the_rest', 'for_free'], static fn (string $list): bool => Words::has($list, $other, $line->lang()));
        });
    }

    /** "Hmm", or a first short yes before the one that is quoted. */
    private static function isNothing(Line $line): bool
    {
        return Nearby::isOnly(['filler'], $line->text, $line->lang(), Answers::yes($line->text, $line->lang()));
    }

    /** A loudspeaker brings the offer's own words back on the other side while they are still being said. */
    private static function isEcho(Line $said, Line $line): bool
    {
        if ($line->startMs >= $said->endMs - self::ECHO_MS) {
            return false;
        }
        $words = static fn (Line $l): array => array_map(static fn ($token): string => $token->word, Text::tokens($l->text, $l->lang()));

        return array_diff($words($line), $words($said)) === [];
    }
}
