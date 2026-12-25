<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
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

    /** What the side that offers may still say before the answer, without a question or a number. */
    private const MAX_WORDS_BETWEEN = 12;

    /** "Yes." – "But only with the app.": what the same person says within this time belongs to the answer. */
    private const TAIL_MS = 4000;

    private const TAIL_LINES = 3;

    /** People talk over each other a little; an answer that starts earlier was to something else. */
    private const OVERLAP_MS = 1000;

    private const ECHO_MS = 200;

    private const NUMBERS = ['amount', 'percent', 'number', 'duration', 'date', 'time', 'code'];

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
        if (! $isNext || self::goesOn($said, $value, $offer->sentence(PHP_INT_MAX)->to)) {
            return Refusal::Later;
        }
        if ($value->soft || self::isChoice($offer, $value)) {
            return Refusal::Doubt;
        }
        $words = 0;
        for ($i = $at + 1; $i < $yesAt; $i++) {
            $between = $lines[$i];
            if (! $between->clear || $between->side === null) {
                return Refusal::Unclear;
            }
            if ($between->side === $line->side) {
                if (! self::isNothing($between)) {
                    return Refusal::Later;
                }
            } elseif (self::goesOn($between, $value) || ($words += count(Text::tokens($between->text, $between->lang()))) > self::MAX_WORDS_BETWEEN) {
                return Refusal::Later;
            }
        }

        return self::isClearYes($lines, $yesAt, $value, $topicWords) ? $yes : Refusal::NoYes;
    }

    /**
     * The answer is a yes and nothing but a yes, and what the same person says right after it does not take it back.
     *
     * @param  list<Line>  $lines
     * @param  list<string>  $topicWords
     */
    private static function isClearYes(array $lines, int $at, Value $value, array $topicWords): bool
    {
        $line = $lines[$at];
        $lang = $line->lang();
        foreach (array_filter([$line->text, $line->second], is_string(...)) as $heard) {
            if (! self::isOnlyYes($heard, $lang, $value, $topicWords)) {
                return false;
            }
        }
        $all = $line->text;
        for ($i = $at + 1; $i <= $at + self::TAIL_LINES; $i++) {
            $next = $lines[$i] ?? null;
            if ($next === null || $next->side !== $line->side || (int) $next->startMs - (int) $lines[$i - 1]->endMs > self::TAIL_MS) {
                break;
            }
            $all .= ' '.$next->text;
            $takesBack = array_filter(['rejected', 'condition', 'hesitates', 'take_back'], static fn (string $list): bool => Words::has($list, $next->text, $lang)) !== [];
            if (! $next->clear || $takesBack || KeyFacts::answer($all, $lang) !== 'yes' || self::names($next->facts(), $value, ['amount', 'percent', 'number'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every word of the answer is known to belong to a yes: the yes itself, the same value again, what it is about, "that
     * works for me". No list of words could name everything that takes a yes back: "okay, I will ask my boss".
     *
     * @param  list<string>  $topicWords
     */
    private static function isOnlyYes(string $text, string $lang, Value $value, array $topicWords): bool
    {
        if (KeyFacts::answer($text, $lang) !== 'yes' || preg_match('/[?؟]/u', $text) === 1) {
            return false;
        }
        $again = array_filter(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => ($value->fact !== null && KeyFacts::same($value->fact, $fact)) || ($fact->kind === 'per' && $fact->value === $value->per));
        $free = [...Answers::yes($text, $lang), ...Words::places($topicWords, $text, $lang), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], array_values($again))];
        if ($value->kind === 'scope') {
            array_push($free, ...Words::spans($value->value === 'cancelled' ? 'cancel' : (string) $value->value, $text, $lang));
        }

        return self::isOnly(['filler', 'with_yes'], $text, $lang, $free);
    }

    /**
     * The side that offers asks something else, or names a value that is not this one, in [$line] after character [$from].
     * "Okay?", "right?" and "تمام؟" still ask about the offer.
     */
    private static function goesOn(Line $line, Value $value, int $from = 0): bool
    {
        $rest = mb_substr($line->text, $from, null, 'UTF-8');
        $lang = $line->lang();
        if (self::isOnly(['tags', 'filler'], $rest, $lang)) {
            return false;
        }

        return preg_match('/[?؟]/u', $rest) === 1 || Words::has('asks', $rest, $lang) || self::names($line->facts(), $value, self::NUMBERS, $from);
    }

    /**
     * Every word of [$text] belongs to a phrase of these lists.
     *
     * @param  list<string>  $lists
     * @param  list<array{0: int, 1: int}>  $free  more places that count as such
     */
    private static function isOnly(array $lists, string $text, string $lang, array $free = []): bool
    {
        foreach ($lists as $list) {
            array_push($free, ...Words::spans($list, $text, $lang));
        }
        foreach (Text::tokens($text, $lang) as $token) {
            if (array_filter($free, static fn (array $span): bool => $token->start >= $span[0] && $token->end <= $span[1]) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * One of [$facts] is a value of these kinds, and not this one.
     *
     * @param  list<Fact>  $facts
     * @param  list<string>  $kinds
     */
    private static function names(array $facts, Value $value, array $kinds, int $from = 0): bool
    {
        foreach ($facts as $fact) {
            if ($fact->start >= $from && in_array($fact->kind, $kinds, true) && ($value->fact === null || ! KeyFacts::same($value->fact, $fact))) {
                return true;
            }
        }

        return false;
    }

    /** "5,000, or 4,000 without the app?": a yes to that does not say to which one. */
    private static function isChoice(Span $offer, Value $value): bool
    {
        $sentence = $offer->sentence(PHP_INT_MAX);

        return $offer->isAsked() && array_filter($offer->line->facts(), static fn (Fact $fact): bool => $sentence->holds($fact->start, $fact->end) && in_array($fact->kind, ['amount', 'percent', 'number'], true)
            && ($value->fact === null || ! KeyFacts::same($value->fact, $fact))) !== [];
    }

    /** "Hmm", or a first short yes before the one that is quoted. */
    private static function isNothing(Line $line): bool
    {
        return self::isOnly(['filler'], $line->text, $line->lang(), Answers::yes($line->text, $line->lang()));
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
