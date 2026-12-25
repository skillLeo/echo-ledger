<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\ProjectFacts;
use Closure;

/**
 * What a fact still says after somebody corrected words of its call, without asking a model. It only points, as a model does:
 * at the same sentence of the same line, and at the thing that is named there now. The gates decide the rest.
 *
 * A sentence that stands as it did proves what it proved. In a corrected one another number is taken for the same thing only
 * when nothing else in the sentence changed, or when it names this one thing and holds this one number. A price is never
 * given to a thing on a guess: it stands without one, as when a call is read, or is gone until its words come back.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 */
final readonly class Corrected
{
    /** Two of them in one sentence, and a quote of all of it says nothing certain. */
    private const NUMBERS = ['amount', 'percent', 'number', 'duration', 'date', 'day', 'weekday', 'month'];

    /** "Sara said the website is ready" is not about Sara. */
    private const ASIDE = ['person', 'place'];

    /** @param  array<string, NamedTopic>  $topics  those of the project, by id */
    public function __construct(private array $topics) {}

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
        $old = QuoteGate::find($line, $fact['quote']);
        $sentence = $old instanceof Span ? $old : self::at($line, (int) $fact['source']['quote_start']);
        $pieces = self::pieces($sentence);
        if ($old instanceof Span) {
            return $this->first($pieces, static fn (Span $quote): ?array => $gates($claim($quote, $fact['topic_id'])), count($pieces) === 1 ? null : $fact['value']);
        }
        $was = new Line(ref: '', text: $fact['quote'], language: $line->language ?? $line->lang());
        $topic = $this->topic($fact['topic_id'], $was, $sentence);
        $isKept = $topic === $fact['topic_id'];
        $read = static fn (Span $quote): ?array => $gates($claim($quote, $topic));
        if ($isKept && self::around($was, new Span($was, 0, mb_strlen($was->text, 'UTF-8'))) === self::around($line, $sentence)) {
            // Only numbers were put right: the one that stands where the old one stood.
            $at = array_search($fact['value']['value'] ?? null, array_map(static fn (Fact $number): mixed => $number->value, self::numbers(new Span($was, 0, mb_strlen($was->text, 'UTF-8')))), false);
            $there = self::numbers($sentence);

            return $this->first(count($there) < 2 || $at === false ? [$sentence] : array_values(array_filter($pieces, static fn (Span $quote): bool => $quote->holds($there[$at]->start, $there[$at]->end))), $read);
        }
        $isOne = count(self::numbers($sentence)) < 2 && count($this->named($sentence)) < 2;

        return $this->first($pieces, $read, $isOne && ($topic !== null || $isKept) ? null : ($fact['value'] ?? []));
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
     * What the corrected sentence is about: the same thing while it names it, or while it names nothing and never did; else
     * the one other thing it names, which must be a known topic of the same kind.
     */
    private function topic(?string $topicId, Line $was, Span $sentence): ?string
    {
        $topic = $this->topics[$topicId ?? ''] ?? null;
        if ($topic === null) {
            return null;
        }
        $named = $this->named($sentence);
        if (array_any($named, static fn (NamedTopic $one): bool => $one === $topic || $topic->hasAny($one->all()))) {
            return $topicId;
        }
        if ($named === []) {
            return Words::places($topic->all(), $was->text, $was->lang()) === [] ? $topicId : null;
        }
        $other = count($named) === 1 ? array_find($this->topics, static fn (NamedTopic $one): bool => $one->kind === $topic->kind && ($one === $named[0] || $one->hasAny($named[0]->all()))) : null;

        return $other?->id;
    }

    /**
     * The things a sentence names, each once: a price and a day of the website are one thing. Of names that share a word the
     * longer one is meant.
     *
     * @return list<NamedTopic>
     */
    private function named(Span $sentence): array
    {
        $places = [];
        foreach ($this->topics as $topic) {
            foreach (in_array($topic->kind, self::ASIDE, true) ? [] : Words::places($topic->all(), $sentence->line->text, $sentence->line->lang()) as [$from, $to]) {
                if ($sentence->holds($from, $to)) {
                    $places[] = [$from, $to, $topic];
                }
            }
        }
        $named = [];
        foreach ($places as [$from, $to, $topic]) {
            $isPart = array_any($places, static fn (array $longer): bool => $longer[0] <= $from && $longer[1] >= $to && $longer[1] - $longer[0] > $to - $from);
            if (! $isPart && ! array_any($named, static fn (NamedTopic $one): bool => $one->hasAny($topic->all()))) {
                $named[] = $topic;
            }
        }

        return $named;
    }

    /**
     * The sentence, and each number in it once with the words before it and once with those behind it: "the website is 5,000
     * and the app 3,000", "5,000 for the website and 3,000 for the app".
     *
     * @return list<Span>
     */
    private static function pieces(Span $sentence): array
    {
        $numbers = self::numbers($sentence);
        $pieces = [$sentence];
        foreach (count($numbers) < 2 ? [] : $numbers as $i => $number) {
            $pieces[] = new Span($sentence->line, $i === 0 ? $sentence->from : $numbers[$i - 1]->end, $number->end);
            $pieces[] = new Span($sentence->line, $number->start, $numbers[$i + 1]->start ?? $sentence->to);
        }

        return $pieces;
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
