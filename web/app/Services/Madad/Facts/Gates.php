<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use Illuminate\Support\Carbon;

/**
 * Three gates for every fact, by code. A model may only point: at a line, at words in it, at what they are about. The
 * quote must stand in the line (QuoteGate), the number reader must find the value in it (ValueGate), and a yes must be the
 * other side's own answer to it (AgreedGate). What fails is thrown away and counted, never repaired.
 *
 * No source says "agreed" here. A call gives said, offered or accepted; a document, a voice note and a web page give said
 * or offered, whatever is written in them.
 */
final class Gates
{
    /** What a fact can be about, in the words the table of facts allows. */
    public const KINDS = ['price', 'payment', 'date', 'promise', 'quantity', 'scope', 'condition', 'person', 'place', 'other'];

    private const SOURCES = ['call', 'voice_note', 'document', 'web'];

    /** What a model may claim. Anything stronger must come out of the call's own words. */
    private const CLAIMS = ['said' => 0, 'offered' => 1, 'accepted' => 2];

    /** Facts without a value are only words: a few of them are useful, a hundred are a summary. */
    private const MAX_WORDS_ONLY = 20;

    private const MAX_FACTS = 200;

    /** Within so many of its own lines a side corrects itself: "Five thousand." – "Sorry, six thousand." */
    private const CORRECTS = 2;

    /** The other side may say "hmm" in between. */
    private const CORRECTS_WITHIN = 4;

    /**
     * @param  list<Line>  $lines  the whole source, in order
     * @param  list<Claim>  $claims
     * @param  Carbon|null  $on  the day the source is from
     */
    public static function run(string $source, array $lines, array $claims, ?Carbon $on = null): Passed
    {
        $byRef = [];
        foreach ($lines as $line) {
            $byRef[$line->ref] ??= $line;
        }
        $ordered = Orders::among($lines);
        if (array_filter($claims, static fn (Claim $claim): bool => $claim->kind === 'scope') !== []) {
            Seller::mark($lines);
            foreach ($lines as $n => $line) {
                $before = $lines[$n - 1] ?? null;
                $line->answers = $source === 'call' && $before?->side !== null && $line->side !== null && $before->side !== $line->side ? $before : null;
            }
        }
        $facts = $dropped = [];
        $wordsOnly = 0;
        $drop = static function (Refusal $why) use (&$dropped): void {
            $dropped[$why->value] = ($dropped[$why->value] ?? 0) + 1;
        };
        foreach ($claims as $claim) {
            $yes = null;
            $found = self::one($source, $lines, $byRef[$claim->ref] ?? null, $claim, $ordered, $on, $yes);
            if ($yes instanceof Refusal) {
                $drop($yes);
            }
            if ($found instanceof Refusal) {
                $drop($found);

                continue;
            }
            // The same value for the same topic in the same line, claimed twice: the stronger one stays.
            $key = json_encode([$found->kind, $found->topic, $found->quote->line->ref, $found->value?->toArray(), $found->value === null || $found->topic === null ? $found->quote->text() : null], JSON_THROW_ON_ERROR);
            if (isset($facts[$key])) {
                $drop(Refusal::Same);
                $facts[$key] = self::CLAIMS[$found->status] > self::CLAIMS[$facts[$key]->status] ? $found : $facts[$key];

                continue;
            }
            if (count($facts) >= self::MAX_FACTS || ($found->value === null && ++$wordsOnly > self::MAX_WORDS_ONLY)) {
                $drop(Refusal::Limit);

                continue;
            }
            $facts[$key] = $found;
        }

        $last = array_filter($facts, static fn (Found $fact): bool => ! self::isCorrected($fact, $facts, $lines));
        for ($i = count($last); $i < count($facts); $i++) {
            $drop(Refusal::Use);
        }

        return new Passed(array_values($last), $dropped);
    }

    /**
     * The same side said another value for the same thing right after it, or took it back. A value the other side said yes
     * to was answered in between and stays.
     *
     * @param  array<string, Found>  $facts
     * @param  list<Line>  $lines
     */
    private static function isCorrected(Found $fact, array $facts, array $lines): bool
    {
        $line = $fact->quote->line;
        if ($fact->yes !== null || $line->written) {
            return false;
        }
        $at = (int) array_search($line, $lines, true);
        $next = $lines[$at + 1] ?? null;
        $isWords = $fact->value?->fact === null;
        if ($isWords && in_array($fact->kind, ['scope', 'promise'], true) && self::isTakenBack($fact, $next)) {
            return true;
        }
        $isSame = static fn (Line $other): bool => $other->side === $line->side && $other->speaker === $line->speaker;
        $canFall = ! $isWords || $fact->kind === 'promise' || $fact->value?->value === 'included';
        if ($canFall && $next !== null && $isSame($next) && Nearby::isRefusal($next->text, $next->lang())) {
            return true;
        }
        if ($fact->value === null) {
            return false;
        }
        foreach (array_slice(array_filter(array_slice($lines, $at + 1, self::CORRECTS_WITHIN), $isSame), 0, self::CORRECTS) as $other) {
            if (! $isWords && self::isOtherValue($other, $fact->value)) {
                return true;
            }
            foreach ($facts as $later) {
                if ($later->quote->line === $other && $later->topic !== null && [$later->kind, $later->topic, $later->value?->kind, $later->value?->per] === [$fact->kind, $fact->topic, $fact->value->kind, $fact->value->per]) {
                    return true;
                }
            }
        }

        return false;
    }

    /** "It is included. No wait, it is not.", "I will send it." – "Actually, forget that.": said next by the same side. */
    private static function isTakenBack(Found $fact, ?Line $next): bool
    {
        $line = $fact->quote->line;
        $last = max($fact->quote->from, $fact->quote->to - 1);
        $rest = mb_substr($line->text, (new Span($line, $last, $last))->sentence(PHP_INT_MAX)->to, null, 'UTF-8');
        if (trim($rest) !== '') {
            $next = new Line(ref: '', text: $rest, side: $line->side, speaker: $line->speaker, language: $line->language);
            $next->sells = $line->sells;
        }
        if ($next === null || $next->side !== $line->side || $next->speaker !== $line->speaker) {
            return false;
        }

        return $fact->value === null ? Nearby::startsAt('take_back', $next, Nearby::start($next)) : ScopeGate::isTakenBack($next, $fact->value, $fact->quote);
    }

    /**
     * "Sorry, six thousand.", "But for you, 4,500 riyals.": the line gives another value in place of the last one. "No
     * problem, you pay 1,000 first" and "no, the advance is 1,000" do not.
     */
    private static function isOtherValue(Line $line, Value $value): bool
    {
        $new = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, [$value->kind, 'amount'], true)));
        if ($new === [] || Nearby::stands('part', new Span($line, $new[0]->start, $new[0]->end), 'clause')) {
            return false;
        }

        return Nearby::startsAt('take_back', $line, Nearby::start($line)) || OtherValues::givesWay(mb_substr($line->text, 0, $new[0]->start, 'UTF-8'), $line->lang());
    }

    /**
     * @param  list<Line>  $lines
     * @param  array<string, true>  $ordered
     * @param  Span|Refusal|null  $yes  what became of the yes that was claimed with it
     */
    private static function one(string $source, array $lines, ?Line $line, Claim $claim, array $ordered, ?Carbon $on, Span|Refusal|null &$yes): Found|Refusal
    {
        if (! in_array($source, self::SOURCES, true) || ! in_array($claim->kind, self::KINDS, true) || ! in_array($claim->status, ['said', 'offered'], true)) {
            return Refusal::Source;
        }
        if ($claim->use !== 'now') {
            return Refusal::Use;
        }
        if ($line === null) {
            return Refusal::NoLine;
        }
        if (isset($ordered[$line->ref])) {
            return Refusal::Order;
        }
        if ($source === 'call' && $claim->status === 'offered' && $line->side === null) {
            return Refusal::Side;
        }
        $quote = QuoteGate::find($line, $claim->quote);
        if ($quote instanceof Refusal) {
            return $quote;
        }
        $hasYes = $claim->yesRef !== null && $claim->yesQuote !== null;
        $value = ValueGate::find($quote, $claim->kind, $claim->topicWords, on: $on);
        // "Shall we say five thousand?" is only a question, unless the other side says yes to it.
        $isQuestion = $value === Refusal::Question && $hasYes && $source === 'call';
        $value = $isQuestion ? ValueGate::find($quote, $claim->kind, $claim->topicWords, answered: true, on: $on) : $value;
        $value = $value instanceof Value && $source === 'call' ? Belongs::withNextLines($value, $line, $lines) : $value;
        if ($value instanceof Refusal) {
            return $value;
        }
        if ($hasYes) {
            $yes = match (true) {
                $source !== 'call' => Refusal::Source,
                isset($ordered[$claim->yesRef]) => Refusal::Order,
                default => AgreedGate::find($lines, new Offer($quote, $value, $claim->topicWords), $claim->yesRef, $claim->yesQuote),
            };
        }
        if ($isQuestion && ! $yes instanceof Span) {
            return Refusal::Question;
        }

        // "Frames are in the price" is true of the frames: it stays, but not as something about the topic it was claimed for.
        $isOfTopic = $claim->kind !== 'scope' || ScopeGate::isOfTopic($quote, $claim->topicWords);

        return new Found(
            source: $source,
            kind: $claim->kind,
            status: $yes instanceof Span ? 'accepted' : $claim->status,
            topic: $isOfTopic ? $claim->topic : null,
            quote: self::shown($quote),
            value: $value,
            yes: $yes instanceof Span ? $yes : null,
            reader: 'kf-'.Book::data()['version'],
        );
    }

    /** The person reads the whole sentence as the proof, unless it is too long or holds a word nobody is sure of. */
    private static function shown(Span $quote): Span
    {
        $sentence = $quote->sentence();

        return QuoteGate::isSure($sentence) ? $sentence : $quote;
    }
}
