<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;

/**
 * Gate 3: the other side said yes to exactly this. It counts only in a call, from the other side, as their first answer,
 * and when nothing else was asked, named or taken back in between. "Yes, but", "inshallah", a new number and a yes that
 * comes too late are none. It makes a fact `accepted`, never a deal: that needs a read back or the person's own "Right".
 */
final class AgreedGate
{
    private const MAX_LINES = 6;

    private const MAX_MS = 60_000;

    /** So many words may follow the price in its own sentence when they do not say what it is for. */
    private const MAX_WORDS_BEHIND = 4;

    /** "Yes." – "But only with the app.": what the same person says within this time belongs to the answer. */
    private const TAIL_MS = 4000;

    private const TAIL_LINES = 3;

    /** People talk over each other a little; an answer that starts earlier was to something else. */
    private const OVERLAP_MS = 1000;

    private const ECHO_MS = 200;

    /**
     * @param  list<Line>  $lines  the whole call, in order
     * @param  Span  $offer  the words that name the value
     * @param  list<string>  $topicWords  what the source calls the thing it is about
     * @return Span|Refusal the words of the yes, cut from our own line
     */
    public static function find(array $lines, Span $offer, Value $value, string $yesRef, string $yesQuote, array $topicWords = []): Span|Refusal
    {
        $refs = array_map(static fn (Line $line): string => $line->ref, $lines);
        [$at, $yesAt] = [array_search($offer->line->ref, $refs, true), array_search($yesRef, $refs, true)];
        if ($at === false || $yesAt === false) {
            return Refusal::NoLine;
        }
        [$said, $line] = [$offer->line, $lines[$yesAt]];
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
        $wait = (int) $line->startMs - (int) $said->endMs;
        $isNext = $yesAt > $at && $yesAt - $at <= self::MAX_LINES && $wait >= -self::OVERLAP_MS && $wait <= self::MAX_MS;
        if (! $isNext) {
            return Refusal::Later;
        }
        if ($value->soft || self::isChoice($offer, $value)) {
            return Refusal::Doubt;
        }
        if (self::goesOn($offer, $value, $topicWords)) {
            return Refusal::Later;
        }
        for ($i = $at + 1; $i < $yesAt; $i++) {
            $between = $lines[$i];
            if (! $between->clear || $between->side === null) {
                return Refusal::Unclear;
            }
            if ($between->side === $line->side ? ! self::isNothing($between) : ! self::isAboutOffer($between, 0, $value, $topicWords)) {
                return Refusal::Later;
            }
        }
        $asked = array_filter(array_slice($lines, $at + 1, $yesAt - $at - 1), static fn (Line $between): bool => $between->side === $said->side && Nearby::asksAnything($between->text, $between->lang())) !== []
            || Nearby::asksAnything(mb_substr($said->text, $offer->to, null, 'UTF-8'), $said->lang());
        if (self::isQuestion($offer) ? ! self::asksForYes($offer, $value) : $asked && self::has('asks_again', $offer)) {
            return Refusal::NoYes;
        }

        return self::isAgreed($lines, $at, $yesAt, $value, $topicWords) ? $yes : Refusal::NoYes;
    }

    /**
     * The answer is a yes to this and nothing but a yes, and what is said in the next lines does not take it back.
     *
     * @param  list<Line>  $lines
     * @param  list<string>  $topicWords
     */
    private static function isAgreed(array $lines, int $offerAt, int $yesAt, Value $value, array $topicWords): bool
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
        foreach (array_filter([$line->text, $line->second], is_string(...)) as $heard) {
            if (! Answers::isClearYes($heard, $rest, $line->lang(), $value, $topicWords, mustBeStrong: $isReminder)) {
                return false;
            }
        }

        return AfterYes::isStillYes($lines, $offerAt, $yesAt, $i, $value, $topicWords);
    }

    /**
     * The side that offers talks on before the answer comes: asks something else, names another value, or says "I will
     * send you the offer". In the sentence itself it may still say what the price is for.
     *
     * @param  list<string>  $topicWords
     */
    private static function goesOn(Span $offer, Value $value, array $topicWords): bool
    {
        $line = $offer->line;
        $end = $offer->sentence(PHP_INT_MAX)->to;
        if (! self::isAboutOffer($line, $end, $value, $topicWords)) {
            return true;
        }
        $sentence = mb_substr($line->text, 0, $end, 'UTF-8');
        if (self::isAboutOffer(new Line(ref: '', text: $sentence, language: $line->lang()), $offer->to, $value, $topicWords)) {
            return false;
        }
        $rest = new Line(ref: '', text: mb_substr($sentence, $offer->to, null, 'UTF-8'), language: $line->lang());
        // Behind "for you" a question can begin without a comma: "for you can you also do the app".
        $known = [...Words::spans('tags', $rest->text, $line->lang()), ...Words::spans('links', $rest->text, $line->lang())];
        foreach (['moves_on', 'asks', 'asks_first'] as $list) {
            foreach (Nearby::free($list, $rest) as [$from, $to]) {
                if (! Nearby::isInside($from, $to, $known)) {
                    return true;
                }
            }
        }

        // "2,000 riyals | a month | for the support": how often it is paid stands in between.
        $often = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $rest->text, $line->lang()), Belongs::HOW_OFTEN));
        $at = max([0, ...array_column(array_filter($often, static fn (array $span): bool => Nearby::words($rest, 0, $span[0]) === 0), 1)]);
        $what = mb_substr($rest->text, $at, null, 'UTF-8');

        return ! Words::startsWith('describes', $what, $line->lang()) && count(Text::tokens($what, $line->lang())) > self::MAX_WORDS_BEHIND;
    }

    /**
     * Behind character [$from] the line holds only "okay?", the same value again, what belongs to it and what it is for.
     *
     * @param  list<string>  $topicWords
     */
    private static function isAboutOffer(Line $line, int $from, Value $value, array $topicWords): bool
    {
        $rest = mb_substr($line->text, $from, null, 'UTF-8');
        $lang = $line->lang();

        return Nearby::isOnly(['tags', 'filler', 'ends_offer'], $rest, $lang, Answers::again($rest, $lang, $value, $topicWords)) || Belongs::isAdded($rest, $lang);
    }

    private static function isQuestion(Span $offer): bool
    {
        return $offer->isAsked() || Nearby::asks($offer);
    }

    /**
     * "Shall we say 5,000?", "5,000, okay?" and "do we cancel it?" ask for a yes. "Did you say 5,000?" and "is 5,000 a
     * problem?" do not.
     */
    private static function asksForYes(Span $offer, Value $value): bool
    {
        return ! self::has('asks_again', $offer) && ($value->value === 'cancelled' || self::has('asks_agreement', $offer) || self::has('tags', $offer));
    }

    /** The sentence of the offer holds a phrase of [$list]. */
    private static function has(string $list, Span $offer): bool
    {
        $sentence = $offer->sentence(PHP_INT_MAX);

        return array_filter(Nearby::free($list, $offer->line), static fn (array $span): bool => $sentence->holds($span[0], $span[1])) !== [];
    }

    /** "5,000, or 4,000 without the app": a yes to that does not say to which one. A price that is given up is no choice. */
    private static function isChoice(Span $offer, Value $value): bool
    {
        $sentence = $offer->sentence(PHP_INT_MAX);
        $kinds = self::isQuestion($offer) ? ['amount', 'percent', 'number'] : ['amount', 'percent'];
        $others = array_filter($offer->line->facts(), static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end) && ! OtherValues::isGone($offer->line, $fact));

        return Answers::isOther(array_values($others), $value, $kinds);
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
