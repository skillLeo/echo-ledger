<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use Illuminate\Support\Carbon;

/**
 * Three gates for every fact, by code. A model may only point: at a line, at words in it, at what they are about. The
 * quote must stand in the line (QuoteGate), the number reader must find the value in it (ValueGate), and a yes must be the
 * other side's own answer to it (AgreedGate). What fails is thrown away and counted, never repaired.
 *
 * What only a second engine speaks against is thrown away like the others, and it is also given out beside the facts, with both
 * readings (TwoWays): the person can say which one is right.
 *
 * No source says "agreed" here. A call gives said, offered or accepted; a document, a voice note and a web page give said
 * or offered, whatever is written in them.
 */
final class Gates
{
    /** What a fact can be about, in the words the table of facts allows. */
    public const KINDS = ['price', 'payment', 'date', 'promise', 'quantity', 'scope', 'condition', 'person', 'place', 'other'];

    private const SOURCES = ['call', 'voice_note', 'document', 'web'];

    private const MONEY = ['price', 'payment'];

    /** What a model may claim. Anything stronger must come out of the call's own words. */
    private const CLAIMS = ['said' => 0, 'offered' => 1, 'accepted' => 2];

    /** Facts without a value are only words: a few of them are useful, a hundred are a summary. */
    private const MAX_WORDS_ONLY = 20;

    private const MAX_FACTS = 200;

    /** Of one call. Where two engines disagree more often, the sound was bad, and a page full of questions helps nobody. */
    private const MAX_DOUBTS = 20;

    /** Within so many of its own lines a side corrects itself: "Five thousand." – "Sorry, six thousand." */
    private const CORRECTS = 2;

    /** The other side may say "hmm" in between. */
    private const CORRECTS_WITHIN = 4;

    /** A line with so few words can be the middle of a sentence. */
    private const BROKEN_OFF = 2;

    /**
     * @param  list<Line>  $lines  the whole source, in order
     * @param  list<Claim>  $claims
     * @param  Carbon|null  $on  the day the source is from
     */
    public static function run(string $source, array $lines, array $claims, ?Carbon $on = null): Passed
    {
        $ordered = Orders::among($lines);
        $examples = Examples::among($lines);
        $lines = array_map(static fn (Line $line): Line => $line->orUnread(), $lines);
        $byRef = [];
        foreach ($lines as $line) {
            $line->isNote = $source === 'voice_note' && $line->side !== 'them';
            $byRef[$line->ref] ??= $line;
        }
        // "Those are free" can be claimed as a price.
        if (array_any($claims, static fn (Claim $claim): bool => $claim->kind === 'scope' || (in_array($claim->kind, self::MONEY, true) && Words::hasInAnyReading('for_free', $claim->quote)))) {
            Seller::mark($lines);
            foreach ($lines as $n => $line) {
                $before = $lines[$n - 1] ?? null;
                $line->answers = $source === 'call' && $before?->side !== null && $line->side !== null && $before->side !== $line->side ? $before : null;
            }
        }
        $facts = $dropped = $prices = $doubts = [];
        foreach ($claims as $claim) {
            if ($claim->kind === 'price' && $claim->topic !== null) {
                $prices[$claim->ref][] = $claim->topic;
            }
        }
        $wordsOnly = 0;
        $drop = static function (Refusal $why) use (&$dropped): void {
            $dropped[$why->value] = ($dropped[$why->value] ?? 0) + 1;
        };
        foreach ($claims as $claim) {
            $yes = null;
            $found = isset($examples[$claim->ref]) ? Refusal::Use : self::one($source, $lines, $byRef[$claim->ref] ?? null, $claim, $ordered, $prices, $on, $yes);
            if ($yes instanceof Refusal) {
                $drop($yes);
            }
            if ($found instanceof Refusal) {
                $drop($found);
                $doubt = $found === Refusal::Unclear ? self::heardTwoWays($source, $lines, $byRef[$claim->ref] ?? null, $claim, $ordered, $prices, $on) : null;
                $doubt === null ? null : $doubts[self::key($doubt->first)] ??= $doubt;

                continue;
            }
            // The same value for the same topic in the same line, claimed twice: the stronger one stays.
            $key = self::key($found);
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

        $names = array_column($claims, 'topicWords', 'topic');
        $last = array_filter($facts, static fn (Found $fact): bool => ! self::isCorrected($fact, $facts, $lines, $names[$fact->topic ?? ''] ?? []));
        for ($i = count($last); $i < count($facts); $i++) {
            $drop(Refusal::Use);
        }
        $all = [...$facts, ...array_map(static fn (TwoWays $doubt): Found => $doubt->first, $doubts)];
        $asked = array_filter(array_diff_key($doubts, $facts), static fn (TwoWays $doubt): bool => ! self::isCorrected($doubt->first, $all, $lines, $names[$doubt->first->topic ?? ''] ?? []));

        return new Passed(array_values($last), $dropped, array_slice(array_values($asked), 0, self::MAX_DOUBTS));
    }

    /** What makes two facts of one source the same one. */
    private static function key(Found $found): string
    {
        return json_encode([$found->kind, $found->topic, $found->quote->line->ref, $found->value?->toArray(), $found->value === null || $found->topic === null ? $found->quote->text() : null], JSON_THROW_ON_ERROR);
    }

    /**
     * A claim that was refused in a line of which a second engine heard other words. With the words of the first one alone it goes through
     * the same gates again: when they let it through now, only the second engine was against it. Then its own words go through them too.
     *
     * @param  list<Line>  $lines
     * @param  array<string, bool>  $ordered
     * @param  array<string, list<string>>  $prices
     */
    private static function heardTwoWays(string $source, array $lines, ?Line $line, Claim $claim, array $ordered, array $prices, ?Carbon $on): ?TwoWays
    {
        if ($line?->second === null || $line->written) {
            return null;
        }
        $at = (int) array_search($line, $lines, true);
        $read = static function (Line $as, Claim $claim) use ($source, $lines, $at, $ordered, $prices, $on): ?Found {
            $yes = null;
            $found = self::one($source, array_replace($lines, [$at => $as]), $as, $claim, $ordered, $prices, $on, $yes);

            return $found instanceof Found ? $found : null;
        };
        $first = $read($line->heardAs(), $claim);
        if ($first === null) {
            return null;
        }
        $other = $line->heardAs($line->second);
        $quote = QuoteGate::find($line, $claim->quote);
        $words = TwoWays::beside($quote instanceof Span ? $quote : $first->quote, $other);
        $second = $read($other, new Claim($claim->ref, $words->text(), $claim->kind, $claim->status, $claim->use, $claim->topic, $claim->topicWords, $claim->yesRef, $claim->yesQuote));

        $two = new TwoWays($first->in($line), TwoWays::beside($first->quote, $other)->text(), $second?->kind === $first->kind ? $second->about($first->topic) : null);

        return $two->isAQuestion() ? $two : null;
    }

    /**
     * The same side said another value for the same thing right after it, or took it back. A value the other side said yes
     * to was answered in between and stays. So does a price, unless the line names it as gone (Change): the second one can be the
     * price of something else that a model gave to the same thing.
     *
     * @param  array<string, Found>  $facts
     * @param  list<Line>  $lines
     * @param  list<string>  $names  what the thing is called
     */
    private static function isCorrected(Found $fact, array $facts, array $lines, array $names): bool
    {
        $line = $fact->quote->line;
        if ($line->written) {
            return false;
        }
        $at = (int) array_search($line, $lines, true);
        if ($fact->value?->value === 'included' && (self::isUnsaid($fact, array_slice($lines, $at + 1, self::CORRECTS_WITHIN), $names)
            || self::isBegunOtherwise($fact, array_slice($lines, max(0, $at - self::CORRECTS_WITHIN), min($at, self::CORRECTS_WITHIN)), $names)
            || GiftBack::isIn($fact->quote, $lines, $at, $names, self::deniedBy($fact, $facts)))) {
            return true;
        }
        if ($fact->yes !== null) {
            return false;
        }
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
        $between = [];
        $own = 0;
        $isPrice = $fact->kind === 'price' && ! $isWords;
        $isGone = static fn (?array $old): bool => in_array($fact->value->fact->value, $old ?? [], false);
        foreach (array_slice($lines, $at + 1, self::CORRECTS_WITHIN) as $n => $other) {
            if (! $isSame($other)) {
                $between[] = $other;

                continue;
            }
            $later = array_filter($facts, static fn (Found $later): bool => $later->quote->line === $other && $later->topic !== null
                && [$later->kind, $later->topic, $later->value?->kind, $later->value?->per] === [$fact->kind, $fact->topic, $fact->value->kind, $fact->value->per]
                && (! $isPrice || KeyFacts::same($later->value->fact, $fact->value->fact) || $isGone($later->changes)));
            // "The design is 15,000." – "Put it into the price." – "No, but make it 10,000.": a new offer, no slip of the tongue. The
            // old one was made, and the new one is there to follow it.
            if ($later !== [] && self::isHaggled($fact, $between, $other)) {
                return false;
            }
            if ($later !== [] || ($isPrice ? Change::isOf($lines, $at + 1 + $n, $fact->value->fact, $names) : ! $isWords && self::isOtherValue($other, $fact, isAnswer: $between !== []))) {
                return true;
            }
            if (++$own === self::CORRECTS) {
                break;
            }
        }

        return false;
    }

    /**
     * The lines with a fact of their own that says the contrary of the same thing: "The hosting is included." – "It is not." Both are shown.
     *
     * @param  array<string, Found>  $facts
     * @return list<Line>
     */
    private static function deniedBy(Found $fact, array $facts): array
    {
        return array_values(array_map(static fn (Found $other): Line => $other->quote->line, array_filter($facts, static fn (Found $other): bool => $other->topic !== null && $other->topic === $fact->topic && in_array($other->value?->value, ['not_included', 'own_price'], true))));
    }

    /**
     * The other side answered the offer in between, with more than "hmm", and the next offer does not begin with a "sorry".
     *
     * @param  list<Line>  $between
     */
    private static function isHaggled(Found $fact, array $between, Line $next): bool
    {
        $says = array_filter($between, static fn (Line $line): bool => ! Nearby::isOnly(['filler', 'with_yes', 'yes_weak', 'yes_strong', 'links', 'thanks', 'friends'], $line->text, $line->lang()));

        return $fact->kind === 'price' && $says !== [] && ! self::isSlip($next, $fact->value);
    }

    /**
     * "ڈلیوری مفت" – "نہیں ہے" – "ٹھیک ہے": the same speaker ends the sentence in the next line, and the yes behind it is for that. The other
     * side can only have said "hmm" or "okay" in between: a "no" to a question of theirs is an answer. Behind the yes that counts only a whole
     * "it is not" does it, or who takes it back: "Included." – "Okay." – "Sorry, only the domain.".
     *
     * @param  list<Line>  $next
     * @param  list<string>  $names
     */
    private static function isUnsaid(Found $fact, array $next, array $names): bool
    {
        $isAgreed = $isAnswered = false;
        foreach ($next as $n => $other) {
            if (self::isOfSame($fact->quote->line, $other)) {
                // "جی", "um": it goes on in the next line.
                if (Nearby::isOnly(['filler', 'with_yes'], $other->text, $other->lang())) {
                    continue;
                }

                return array_any(TwoLines::leftOut($other, $names), static fn (array $one): bool => ! $one['isInSentence'])
                    || (TwoLines::isRest($other) && (! $isAgreed || Words::has('is_words', $other->text, $other->lang())))
                    || self::isTakenBack($fact, $other)
                    || (! $isAnswered && (ScopeGate::isUnsaid($other) || Nearby::isRefusal($other->text, $other->lang())));
            }
            if (! Nearby::isOnly(['filler', 'with_yes', 'yes_weak', 'yes_strong', 'thanks', 'friends'], $other->text, $other->lang())) {
                // "Wow, that's kind of you." – "Sorry, it's not." A "no" to a question is an answer.
                $behind = $next[$n + 1] ?? null;

                return $behind !== null && self::isOfSame($fact->quote->line, $behind) && ! Nearby::asksAnything($other->text, $other->lang())
                    && Words::has('slip', $behind->text, $behind->lang()) && TwoLines::isRest($behind);
            }
            $isAgreed = $isAgreed || $other === $fact->yes?->line;
            $isAnswered = $isAnswered || ! Nearby::isOnly(['filler'], $other->text, $other->lang());
        }

        return false;
    }

    /**
     * "Everything but the" – "delivery is free": the same speaker began the sentence in the line before.
     *
     * @param  list<Line>  $before
     * @param  list<string>  $names
     */
    private static function isBegunOtherwise(Found $fact, array $before, array $names): bool
    {
        if (self::isLeftHanging($fact->quote, $before)) {
            return true;
        }
        $begun = null;
        foreach (array_reverse($before) as $other) {
            if (Nearby::isOnly(['filler', 'with_yes', 'yes_weak', 'yes_strong'], $other->text, $other->lang())) {
                continue;
            }
            if (! self::isOfSame($fact->quote->line, $other)) {
                break;
            }
            // "The delivery is" – "not" – "free, sorry".
            $isWhole = $begun === null;
            $begun = $isWhole ? $other : (TwoLines::isOpen($other) ? new Line(ref: '', text: rtrim($other->text).' '.$begun->text, side: $other->side, speaker: $other->speaker, language: $other->language) : $begun);
            if (! $isWhole || ! TwoLines::isRest($other)) {
                break;
            }
        }

        return $begun !== null && TwoLines::isBegunOtherwise($begun, $fact->quote, $names);
    }

    /**
     * "We don't offer" – "free delivery": what the same speaker said right before the gift, in its own line or in the lines before, breaks off
     * behind a "not".
     *
     * @param  list<Line>  $before
     */
    private static function isLeftHanging(Span $quote, array $before): bool
    {
        $line = $quote->line;
        $front = trim(mb_substr($line->text, 0, $quote->sentence(PHP_INT_MAX)->from, 'UTF-8'));
        $read = static fn (string $text): Line => new Line(ref: '', text: $text, side: $line->side, speaker: $line->speaker, language: $line->language);
        if ($front !== '') {
            return TwoLines::isLeftHanging($read($front), $quote);
        }
        $text = '';
        foreach (array_reverse($before) as $other) {
            if (Nearby::isOnly(['filler', 'with_yes', 'yes_weak', 'yes_strong'], $other->text, $other->lang()) && ($text === '' || ! self::isOfSame($line, $other))) {
                continue;
            }
            if (! self::isOfSame($line, $other) || ($text !== '' && TwoLines::isEnded($other))) {
                break;
            }
            // The line itself is read already.
            $begun = $text === '' ? $other : $read(rtrim($other->text).' '.$text);
            $text = rtrim($begun->text);
            // "We don't" – "offer" – "free delivery": two words alone can go on from the line before.
            if (TwoLines::isLeftHanging($begun, $quote)) {
                return true;
            }
            if (TwoLines::isEnded($begun) || Nearby::words($begun, 0, mb_strlen($text, 'UTF-8')) > self::BROKEN_OFF) {
                break;
            }
        }

        return false;
    }

    private static function isOfSame(Line $line, Line $other): bool
    {
        return $other->side === $line->side && $other->speaker === $line->speaker;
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
     * problem, you pay 1,000 first" and "no, the advance is 1,000" do not, nor does a mere "no" with a number that is no such
     * price: "no no, I want all eight", or "no, only once" to "every year?" and then what something else costs.
     *
     * @param  bool  $isAnswer  the other side said something in between
     */
    private static function isOtherValue(Line $line, Found $fact, bool $isAnswer): bool
    {
        $value = $fact->value;
        // A price is no other number of films: "then 5,800, and the eight stay".
        $isOther = static fn (Fact $new): bool => $fact->kind !== 'quantity' || self::isNear($new, $value);
        $new = array_values(array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, [$value->kind, 'amount'], true) && $isOther($fact)));
        if ($new === [] || Nearby::stands('part', new Span($line, $new[0]->start, $new[0]->end), 'clause')) {
            return false;
        }
        $isBack = Nearby::startsAt('take_back', $line, Nearby::start($line));
        if ($isBack && $isAnswer && in_array($value->kind, ['amount', 'number'], true) && ! self::isSlip($line, $value)) {
            return self::isNear($new[0], $value) || ShortPrice::find(new Span($line, $new[0]->start, $new[0]->end), [$fact->quote->line, $line]) !== null;
        }

        return $isBack || OtherValues::givesWay(mb_substr($line->text, 0, $new[0]->start, 'UTF-8'), $line->lang());
    }

    /** "No, sorry, 500.", "قصدي خمسة آلاف": in front of the new value they say that the last one was wrong. */
    private static function isSlip(Line $line, ?Value $value): bool
    {
        $new = array_find($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, [$value?->kind, 'amount', 'number'], true));

        return Words::has('slip', mb_substr($line->text, 0, $new === null ? null : $new->start, 'UTF-8'), $line->lang());
    }

    /** A price and the next one for the same thing lie within four times each other. */
    private static function isNear(Fact $fact, Value $value): bool
    {
        return is_numeric($fact->value) && is_numeric($value->value) && $fact->value >= $value->value / Offer::HAGGLED && $fact->value <= $value->value * Offer::HAGGLED;
    }

    /**
     * @param  list<Line>  $lines
     * @param  array<string, bool>  $ordered
     * @param  array<string, list<string>>  $prices  the topics of the prices that were claimed, by their line
     * @param  Span|Refusal|null  $yes  what became of the yes that was claimed with it
     */
    private static function one(string $source, array $lines, ?Line $line, Claim $claim, array $ordered, array $prices, ?Carbon $on, Span|Refusal|null &$yes): Found|Refusal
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
        if ($ordered[$line->ref] ?? false) {
            return Refusal::Order;
        }
        if ($source === 'call' && $claim->status === 'offered' && $line->side === null) {
            return Refusal::Side;
        }
        $quote = QuoteGate::find($line, $claim->quote);
        if ($quote !== Refusal::Twice) {
            return $quote instanceof Refusal ? $quote : self::ofQuote($source, $lines, $quote, $claim, $ordered, $prices, $on, $yes);
        }

        // "Sixty. We hired some people. Let's say sixty.": it counts where they say it last, when every place says the same.
        $found = [];
        foreach (QuoteGate::places($line, $claim->quote) as $place) {
            $said = QuoteGate::isSure($place) ? self::ofQuote($source, $lines, $place, $claim, $ordered, $prices, $on, $yes) : Refusal::Unclear;
            if ($said instanceof Refusal || ($found !== [] && [$said->kind, $said->value?->toArray(), $said->topic] !== [$found[0]->kind, $found[0]->value?->toArray(), $found[0]->topic])) {
                $yes = null;

                return Refusal::Twice;
            }
            $found[] = $said;
        }

        return end($found) === false ? Refusal::Twice : end($found);
    }

    /**
     * @param  list<Line>  $lines
     * @param  array<string, bool>  $ordered
     * @param  array<string, list<string>>  $prices
     * @param  Span|Refusal|null  $yes  what became of the yes that was claimed with it
     */
    private static function ofQuote(string $source, array $lines, Span $quote, Claim $claim, array $ordered, array $prices, ?Carbon $on, Span|Refusal|null &$yes): Found|Refusal
    {
        $line = $quote->line;
        $hasYes = $claim->yesRef !== null && $claim->yesQuote !== null;
        $before = $line->written ? [] : array_slice($lines, 0, (int) array_search($line, $lines, true));
        $short = $source === 'call' && $claim->kind === 'price' ? ShortPrice::find($quote, $lines, $claim->topic, $prices) : null;
        $value = ValueGate::find($quote, $claim->kind, $claim->topicWords, on: $on, short: $short, before: $before);
        // "Shall we say five thousand?" is only a question, unless the other side says yes to it.
        $isQuestion = $value === Refusal::Question && $hasYes && $source === 'call';
        $value = $isQuestion ? ValueGate::find($quote, $claim->kind, $claim->topicWords, answered: true, on: $on, short: $short, before: $before) : $value;
        // "From the sixteenth, that is better." – "Agreed, the sixteenth.": what the day is for need not be said then.
        $needsYes = $hasYes && $source === 'call' && $claim->kind === 'date' && in_array($value, [Refusal::Use, Refusal::Range, Refusal::Condition], true) ? $value : null;
        $value = $needsYes === null ? $value : ValueGate::find($quote, $claim->kind, $claim->topicWords, answered: $isQuestion, on: $on, before: $before, agreed: true);
        $value = $value instanceof Value && $source === 'call' ? Belongs::withNextLines($value, $line, $lines) : $value;
        $kind = $claim->kind;
        if ($value === Refusal::NoValue && in_array($kind, self::MONEY, true)) {
            $free = ScopeGate::find($quote, $claim->topicWords);
            [$kind, $value] = $free instanceof Value ? ['scope', $free] : [$kind, $value];
        }
        if ($value instanceof Refusal && ! $isQuestion && OnlyWords::mayStand($quote, $kind, $value, $before)) {
            [$kind, $value, $needsYes] = ['condition', null, null];
        }
        // "We only do the shop by the sea." – "Fine.": what holds no value is kept as its words once the other side has agreed.
        $why = $value instanceof Refusal && $hasYes && $source === 'call' && OnlyWords::mayBeAgreed($quote, $kind, $value) ? $value : null;
        if ($value instanceof Refusal && $why === null) {
            return $value;
        }
        [$kind, $value] = $why === null ? [$kind, $value] : ['condition', null];
        // Scope asks the second engine by itself (ScopeGate). A person and a place stay as heard: another spelling is mostly no other name.
        if (! in_array($kind, ['scope', 'person', 'place'], true) && ! ValueGate::isSaidTwice($quote, $kind === 'promise' ? null : $value)) {
            return Refusal::Unclear;
        }
        if ($hasYes) {
            $offer = new Offer(ValueGate::withMore($quote, $kind, $before, $on), $value, $claim->topicWords, $kind, $on);
            $yes = match (true) {
                $source !== 'call' => Refusal::Source,
                isset($ordered[$claim->yesRef]) => Refusal::Order,
                default => AgreedGate::find($lines, $offer, $claim->yesRef, $claim->yesQuote),
            };
            if ($needsYes !== null && ! ($yes instanceof Span && AgreedGate::isForDay($yes, $offer, mayBeWeak: $needsYes === Refusal::Condition && ! $isQuestion))) {
                return $needsYes;
            }
        }
        if (($isQuestion || $why !== null) && ! $yes instanceof Span) {
            return $why ?? Refusal::Question;
        }

        $shown = self::shown($quote);
        if ($value === null && ! in_array($kind, ['person', 'place'], true) && self::isLost($quote, $shown)) {
            return Refusal::Cut;
        }

        // "Frames are in the price" is true of the frames: it stays, but not as something about the topic it was claimed for.
        $isOfTopic = $kind !== 'scope' || ScopeGate::isOfTopic($quote, $claim->topicWords);

        return new Found(
            source: $source,
            kind: $kind,
            status: $yes instanceof Span ? 'accepted' : $claim->status,
            topic: $isOfTopic ? $claim->topic : null,
            quote: $shown,
            value: $value,
            yes: $yes instanceof Span ? $yes : null,
            reader: 'kf-'.Book::data()['version'],
            changes: $kind !== 'price' || $value?->fact === null || $value->soft || $line->written ? null : Change::of($lines, (int) array_search($line, $lines, true), $value->fact, $claim->topicWords),
        );
    }

    /** The person reads the whole sentence as the proof, unless it is too long or holds a word nobody is sure of. */
    private static function shown(Span $quote): Span
    {
        $sentence = $quote->sentence();

        return QuoteGate::isSure($sentence) ? $sentence : $quote;
    }

    /**
     * "The hosting is included … if you sign for a year": such a fact is nothing but its words, so an "if" or an "only" of the
     * sentence that cannot be shown with them would be lost, and a rule with an "if" would stand there as one without.
     */
    private static function isLost(Span $quote, Span $shown): bool
    {
        $sentence = $quote->sentence(PHP_INT_MAX);
        $said = array_merge(Nearby::free('condition', $quote->line), Nearby::free('only_there', $quote->line), Nearby::nots($quote->clause()));

        return array_any($said, static fn (array $span): bool => $sentence->holds($span[0], $span[1]) && ! $shown->touches($span[0], $span[1]));
    }
}
