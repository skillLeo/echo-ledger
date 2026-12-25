<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Words;
use Closure;

/** What a model says it saw in a source, and which topics it means. */
final readonly class Claims
{
    /** Nobody means a topic any more that was last named so many lines before. */
    private const REMEMBERED = 40;

    /** "Sara said the website is ready" is not about Sara: these only count for a claim of their own kind. */
    private const ASIDE = ['person', 'place'];

    /**
     * @param  list<Claim>  $claims
     * @param  array<string, NamedTopic>  $topics  by the key the claims name them with
     */
    public function __construct(public array $claims, public array $topics = []) {}

    /**
     * The same claims, each with a topic only when our own lines say so. A model can call the price of the app the price of the
     * website, and nothing else would notice: both numbers stand in the call. So the topic must be the one that is named in
     * the quote, or nearest to it in its line, or last before it when the line names none. A claim keeps its fact without it.
     *
     * @param  list<Line>  $lines
     */
    public function where(array $lines): self
    {
        $at = [];
        foreach ($lines as $n => $line) {
            $at[$line->ref] ??= $n;
        }
        $places = [];
        $named = function (int $n) use ($lines, &$places): array {
            return $places[$n] ??= $this->places($lines[$n]);
        };

        return new self(array_map(function (Claim $claim) use ($lines, $at, $named): Claim {
            $topic = $this->topics[$claim->topic ?? ''] ?? null;
            $isIt = $topic !== null && isset($at[$claim->ref]) && $this->isNamed($claim, $topic, $lines[$at[$claim->ref]], $at[$claim->ref], $named);

            return new Claim($claim->ref, $claim->quote, $claim->kind, $claim->status, $claim->use, $isIt ? $claim->topic : null, $isIt ? $topic->all() : [], $claim->yesRef, $claim->yesQuote);
        }, $this->claims), $this->topics);
    }

    /** @param  Closure(int): list<array{0: int, 1: int, 2: NamedTopic}>  $named  what a line names */
    private function isNamed(Claim $claim, NamedTopic $topic, Line $line, int $at, Closure $named): bool
    {
        // What the model says the topic is called here must be one of the topic's names.
        if ($claim->topicWords !== [] && ! $topic->hasAny($claim->topicWords)) {
            return false;
        }
        $quote = QuoteGate::find($line, $claim->quote);
        if (! $quote instanceof Span) {
            return false;
        }
        // One thing can have a price and a date: what counts is its name. And "Sara said the website is ready" is not about Sara.
        $isAside = in_array($topic->kind, self::ASIDE, true);
        $in = static fn (int $n): array => array_values(array_filter($named($n), static fn (array $place): bool => $isAside || ! in_array($place[2]->kind, self::ASIDE, true)));
        $isIt = static fn (array $place): bool => $place[2] === $topic || $topic->hasAny($place[2]->all());

        $here = $in($at);
        $inQuote = array_filter($here, static fn (array $place): bool => $quote->holds($place[0], $place[1]));
        if ($inQuote !== []) {
            return array_filter($inQuote, $isIt) !== [];
        }
        if ($here !== []) {
            $before = array_filter($here, static fn (array $place): bool => $place[0] < $quote->from);

            return $isIt($before === [] ? $here[0] : end($before));
        }
        for ($n = $at - 1; $n >= max(0, $at - self::REMEMBERED); $n--) {
            $before = $in($n);
            if ($before !== []) {
                return $isIt(end($before));
            }
        }

        return false;
    }

    /**
     * Where [$line] names which topic, in the order they stand. Of names that share a word the longer one is meant: "the app
     * store" is not the app.
     *
     * @return list<array{0: int, 1: int, 2: NamedTopic}>
     */
    private function places(Line $line): array
    {
        $places = [];
        foreach ($this->topics as $topic) {
            foreach (Words::places($topic->all(), $line->text, $line->lang()) as [$from, $to]) {
                $places[] = [$from, $to, $topic];
            }
        }
        usort($places, static fn (array $a, array $b): int => [$b[1] - $b[0], $a[0]] <=> [$a[1] - $a[0], $b[0]]);
        $meant = [];
        foreach ($places as $place) {
            $isPart = array_filter($meant, static fn (array $longer): bool => $longer[0] < $place[1] && $longer[1] > $place[0] && $longer[1] - $longer[0] > $place[1] - $place[0]) !== [];
            if (! $isPart) {
                $meant[] = $place;
            }
        }
        usort($meant, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $meant;
    }
}
