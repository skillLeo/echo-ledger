<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\ValueGate;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use App\Services\Madad\ProjectFacts;
use Closure;

/**
 * What a fact still says after somebody corrected words of its call, without asking a model. It only points, as a model does:
 * at the same sentence of the same line, and at the thing its value is said for there now. The gates decide the rest.
 *
 * Which thing that is, is told as when a call is read (Talk, WhatFor), so two names that were put right change places here too.
 * Another number is taken for the same thing only when nothing else in the sentence changed, or when the sentence says this one
 * number of it: that it names the thing somewhere is not enough. A price is never given to a thing on a guess: it stands without
 * one, as when a call is read, or is gone until its words come back.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 */
final readonly class Corrected
{
    /** Two of them in one sentence, and a quote of all of it says nothing certain. */
    private const NUMBERS = ['amount', 'percent', 'number', 'duration', 'date', 'day', 'weekday', 'month'];

    /** "Sara said the website is ready" is not about Sara. */
    private const ASIDE = ['person', 'place'];

    private Names $names;

    /** @param  array<string, NamedTopic>  $topics  those of the project, by id */
    public function __construct(private array $topics)
    {
        $this->names = new Names($topics);
    }

    /**
     * @param  FactRow  $fact
     * @param  Closure(Claim): (array<string, mixed>|null)  $gates  the columns of the fact it proves, or null
     * @return array<string, mixed>|null those columns; null when the line says it no more
     */
    public function read(array $fact, ?Line $line, Closure $gates): ?array
    {
        if ($line === null) {
            return null;
        }
        $claim = fn (Span $quote, ?string $topic): Claim => new Claim($line->ref, $quote->text(), $fact['kind'], $fact['status'] === 'said' ? 'said' : 'offered', topic: $topic, topicWords: ($this->topics[$topic ?? ''] ?? null)?->all() ?? []);
        $isAbout = fn (Span $quote, NamedTopic $topic, bool $isNew = false): bool => $this->isAbout($quote, $fact['kind'], $topic, $isNew);
        $topic = $this->topics[$fact['topic_id'] ?? ''] ?? null;
        $old = QuoteGate::find($line, $fact['quote']);
        $sentence = $old instanceof Span ? $old->sentence(PHP_INT_MAX) : self::at($line, (int) $fact['source']['quote_start']);
        $named = $this->named($sentence);
        if ($old instanceof Span && ($topic === null || $named === [] || Words::places($topic->all(), $old->text(), $line->lang()) !== [] || $isAbout($old, $topic))) {
            $pieces = $this->own($old, self::pieces($old), $fact, $topic);

            return $this->first($pieces, static fn (Span $quote): ?array => $gates($claim($quote, $fact['topic_id'])), count(self::pieces($old)) === 1 ? null : $fact['value']);
        }
        $was = new Line(ref: '', text: $fact['quote'], language: $line->language ?? $line->lang());
        $pieces = self::pieces($sentence);
        if (self::around($was, new Span($was, 0, mb_strlen($was->text, 'UTF-8'))) === self::around($line, $sentence)) {
            // Only numbers were put right: the one that stands where the old one stood.
            $at = $this->place(new Span($was, 0, mb_strlen($was->text, 'UTF-8')), $fact['kind'], $fact['value']['value'] ?? null, $topic);
            $there = self::numbers($sentence);

            return $this->first(count($there) < 2 || $at === null ? [$sentence] : array_values(array_filter($pieces, static fn (Span $quote): bool => $quote->holds($there[$at]->start, $there[$at]->end))),
                static fn (Span $quote): ?array => $gates($claim($quote, $fact['topic_id'])));
        }
        // It names no thing and never did, so it is about what it was about, unless its words are about something nobody knows.
        $isUnnamed = $named === [] && ($topic === null || Words::places($topic->all(), $was->text, $was->lang()) === []);
        $isOne = count(self::numbers($sentence)) < 2 && ! array_any($named, static fn (Named $one): bool => ! $one->is($named[0]->topics[0]));
        $own = $topic === null
            ? static fn (Span $quote, bool $isNew = false): ?array => $gates($claim($quote, null))
            : fn (Span $quote, bool $isNew = false): ?array => ($isUnnamed ? ! in_array(false, $this->says($quote, $fact['kind'], $topic), true) : $isAbout($quote, $topic, $isNew)) ? $gates($claim($quote, $topic->id)) : null;
        $value = $fact['value'] ?? [];
        $its = $this->own($sentence, $pieces, $fact, $topic);

        return $this->first($its, $own, $value)
            ?? ($topic === null ? null : $this->first($its, function (Span $quote) use ($named, $topic, $isAbout, $gates, $claim): ?array {
                $other = $this->other($named, $topic, static fn (NamedTopic $one): bool => $isAbout($quote, $one));

                return $other === null ? null : $gates($claim($quote, $other->id));
            }, $value))
            ?? ($isOne || ($topic !== null && $named !== []) ? $this->only($pieces, static fn (Span $quote): ?array => $own($quote, true)) : null)
            ?? $this->first($its, static fn (Span $quote): ?array => $gates($claim($quote, null)), $value);
    }

    /**
     * @param  list<Span>  $quotes
     * @param  Closure(Span): (array<string, mixed>|null)  $read
     * @param  array<string, mixed>|null  $value  the one it must have; null: any
     * @return array<string, mixed>|null
     */
    private function first(array $quotes, Closure $read, ?array $value = null): ?array
    {
        foreach ($quotes as $quote) {
            $found = $read($quote);
            if ($found !== null && ($value === null || $found['value'] == $value)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * What these quotes prove when all of them that prove something prove the same value.
     *
     * @param  list<Span>  $quotes
     * @param  Closure(Span): (array<string, mixed>|null)  $read
     * @return array<string, mixed>|null
     */
    private function only(array $quotes, Closure $read): ?array
    {
        $found = array_values(array_filter(array_map($read, $quotes)));

        return array_any($found, static fn (array $one): bool => $one['value'] != $found[0]['value']) ? null : ($found[0] ?? null);
    }

    /**
     * The words around the value say that it is for [$topic], or the sentence has no other value and names nothing else; of a
     * value that is [$isNew] they must say it. What has no value (a promise, what is included) is about each thing its words
     * name.
     */
    private function isAbout(Span $quote, string $kind, NamedTopic $topic, bool $isNew): bool
    {
        $sentence = $quote->sentence(PHP_INT_MAX);
        $named = $this->named($sentence);
        $says = $this->says($quote, $kind, $topic);
        if ($says === [] || in_array(false, $says, true) || in_array(true, $says, true)) {
            return $says === [] ? array_any($named, static fn (Named $one): bool => $one->is($topic)) : ! in_array(false, $says, true);
        }

        return ! $isNew && $named !== [] && array_all($named, static fn (Named $one): bool => $one->is($topic))
            && ! array_any(ValueGate::places($quote, $kind)[1], static fn (array $other): bool => $sentence->holds(...$other));
    }

    /**
     * What the words around each value of a quote say: true, it is for [$topic]; false, it is for something else; null, nothing.
     *
     * @return list<bool|null>
     */
    private function says(Span $quote, string $kind, NamedTopic $topic): array
    {
        [$values, $others] = ValueGate::places($quote, $kind);
        $named = $this->named($quote->sentence(PHP_INT_MAX));

        return array_map(static fn (array $value): ?bool => WhatFor::tells(new Span($quote->line, ...$value), $kind, $named, $others, $topic), $values);
    }

    /**
     * Which number of the old words was that of the fact. Of two equal ones it is the one that is said for its thing: "the
     * website is 5,000 and the app is 5,000". Null when the words do not say which.
     */
    private function place(Span $was, string $kind, mixed $value, ?NamedTopic $topic): ?int
    {
        $these = array_filter(self::numbers($was), static fn (Fact $number): bool => $number->value == $value);
        if (count($these) > 1) {
            $these = $topic === null ? [] : array_filter($these, fn (Fact $number): bool => $this->says(new Span($was->line, $number->start, $number->end), $kind, $topic) === [true]);
        }

        return count($these) === 1 ? array_key_first($these) : null;
    }

    /**
     * The pieces that may prove the value of the fact again. "The website is 50,000 and the app is 50,000", and a second engine heard
     * 15,000 for the website: the 50,000 of the app never proves the website. So where one of two equal values is in doubt, only the piece
     * with the one that is said for the thing of the fact counts, and none when the words do not say which that is.
     *
     * @param  list<Span>  $pieces
     * @param  FactRow  $fact
     * @return list<Span>
     */
    private function own(Span $sentence, array $pieces, array $fact, ?NamedTopic $topic): array
    {
        $value = $fact['value']['value'] ?? null;
        $equal = array_filter(self::numbers($sentence), static fn (Fact $number): bool => $value !== null && $number->value == $value);
        if (count($equal) < 2 || ! array_any($equal, static fn (Fact $number): bool => ValueGate::isInDoubt($sentence->line, $number))) {
            return $pieces;
        }
        $at = $this->place($sentence, $fact['kind'], $value, $topic);

        return $at === null ? [] : array_values(array_filter($pieces, static fn (Span $piece): bool => $piece->holds($equal[$at]->start, $equal[$at]->end)
            && ! array_any($equal, static fn (Fact $number, int $i): bool => $i !== $at && $piece->touches($number->start, $number->end))));
    }

    /**
     * The one other thing named here that something is about: a known topic of the same kind.
     *
     * @param  list<Named>  $named
     * @param  Closure(NamedTopic): bool  $isAbout
     */
    private function other(array $named, NamedTopic $topic, Closure $isAbout): ?NamedTopic
    {
        $others = [];
        foreach ($named as $name) {
            foreach ($name->topics as $one) {
                if ($one !== $topic && $one->kind === $topic->kind && ! in_array($one, $others, true) && $isAbout($one)) {
                    $others[] = $one;
                }
            }
        }

        return array_any($others, static fn (NamedTopic $one): bool => ! $one->hasAny($others[0]->all())) ? null : ($others[0] ?? null);
    }

    /**
     * What a sentence names, without the people and places that are only mentioned.
     *
     * @return list<Named>
     */
    private function named(Span $sentence): array
    {
        return array_values(array_filter($this->names->in($sentence->line), static fn (Named $one): bool => ! $one->isOf(...self::ASIDE) && $sentence->holds($one->from, $one->to)));
    }

    /**
     * The sentence, and each number in it once with the words before it and once with those behind it: "the website is 5,000
     * and the app 3,000", "5,000 for the website and 3,000 for the app". Never with the words of the number beside it.
     *
     * @return list<Span>
     */
    private static function pieces(Span $sentence): array
    {
        $line = $sentence->line;
        $numbers = self::numbers($sentence);
        $part = static fn (Fact $number): Span => (new Span($line, $number->start, $number->end))->clause();
        $pieces = [$sentence];
        foreach (count($numbers) < 2 ? [] : $numbers as $i => $number) {
            $before = $numbers[$i - 1] ?? null;
            $next = $numbers[$i + 1] ?? null;
            $pieces[] = new Span($line, $before === null ? $sentence->from : self::begins($line, $before->end, $number->start, $part($before)->to) ?? $before->end, $number->end);
            $pieces[] = new Span($line, $number->start, $next === null ? $sentence->to : self::begins($line, $number->end, $next->start, $part($next)->from) ?? $next->start);
        }

        return $pieces;
    }

    /**
     * Where something new begins between two places: at "and", "but" and the like, at an Arabic "and" that is written on to a
     * word, or at the comma [$comma].
     */
    private static function begins(Line $line, int $from, int $to, int $comma): ?int
    {
        $lang = $line->lang();
        $and = $lang !== 'ar' ? [] : array_filter(Text::tokens($line->text, $lang), static fn (Token $token): bool => Words::startsWithAnd($token->text, $lang));
        $at = array_filter([$comma, ...array_column(Words::spans('starts_new', $line->text, $lang), 0), ...array_map(static fn (Token $token): int => $token->start, $and)], static fn (int $one): bool => $one > $from && $one < $to);

        return $at === [] ? null : min($at);
    }

    /** @return list<Fact> */
    private static function numbers(Span $sentence): array
    {
        return array_values(array_filter($sentence->line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, self::NUMBERS, true) && $sentence->holds($fact->start, $fact->end)));
    }

    /** @return list<list<string>> the words before, between and behind its numbers, folded */
    private static function around(Line $line, Span $sentence): array
    {
        $around = [];
        $from = $sentence->from;
        foreach ([...self::numbers($sentence), null] as $number) {
            $words = mb_substr($line->text, $from, ($number === null ? $sentence->to : $number->start) - $from, 'UTF-8');
            $around[] = array_column(Text::tokens($words, $line->lang()), 'word');
            $from = $number === null ? $from : $number->end;
        }

        return $around;
    }

    /** The sentence that stands now where the old one began, counted as the proof counts (UTF-16). */
    private static function at(Line $line, int $start): Span
    {
        $before = substr(mb_convert_encoding($line->text, 'UTF-16LE', 'UTF-8'), 0, 2 * $start);
        $at = max(0, min(mb_strlen(mb_convert_encoding($before, 'UTF-8', 'UTF-16LE'), 'UTF-8'), mb_strlen($line->text, 'UTF-8') - 1));

        return (new Span($line, $at, $at))->sentence(PHP_INT_MAX);
    }
}
