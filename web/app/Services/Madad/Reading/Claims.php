<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Change;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;

/** What a model says it saw in a source, and which topics it means. */
final readonly class Claims
{
    /** So many numbers behind one price are asked about at most. */
    private const SECONDS = 5;

    /**
     * @param  list<Claim>  $claims
     * @param  array<string, NamedTopic>  $topics  by the key the claims name them with
     */
    public function __construct(public array $claims, public array $topics = []) {}

    /**
     * The same claims, each with a topic only when our own lines do not say otherwise. A model can call the price of the app the
     * price of the website, and nothing else would notice: both numbers stand in the call. So the words around the value decide
     * first ("the app is 3,000"); when they name nothing, the topic must be the last thing named before that has a value of this
     * kind. A claim keeps its fact without it.
     *
     * "The translation of the website" is not the website. But a new topic of which nothing has a price than the work on it is
     * that work: a translator says "the contract is 800" and "the translation of the contract is 800" for the same.
     *
     * "The printer is 1,200, sorry, 1,000", and only the 1,200 was claimed: the 1,000 is claimed here for the same thing, so that the
     * person is asked. When it is for something else ("sorry, the ink is 340"), it is left out as the model left it out.
     *
     * @param  list<Line>  $lines
     */
    public function where(array $lines): self
    {
        $own = count($this->claims);
        $claims = (new self([...$this->claims, ...$this->seconds($lines)], $this->topics))->about($lines);

        return new self(array_values(array_filter($claims, static fn (Claim $claim, int $n): bool => $n < $own || $claim->topic !== null, ARRAY_FILTER_USE_BOTH)), $this->topics);
    }

    /**
     * @param  list<Line>  $lines
     * @return list<Claim> in the order of the claims
     */
    private function about(array $lines): array
    {
        $talk = new Talk($lines, new Names($this->topics), $this->claims, $this->topics);
        $claims = $this->placed($talk, $lines, $this->topics);
        $kept = array_column($claims, 'topic');
        $work = array_filter($this->topics, static fn (NamedTopic $topic, string $key): bool => $topic->id === null && ! in_array($key, $kept, true) && $talk->isOnlyWork($topic), ARRAY_FILTER_USE_BOTH);
        if ($work !== []) {
            $topics = [...$this->topics, ...array_map(static fn (NamedTopic $topic): NamedTopic => $topic->asWork(), $work)];
            $claims = $this->placed(new Talk($lines, new Names($topics), $this->claims, $topics), $lines, $topics);
        }

        return $claims;
    }

    /**
     * The numbers that would have taken the place of a claimed price in its own line, and that nobody claimed: "1,200, no, 1,000,
     * sorry, 900" has two. Every one stands behind the one before it, so a line comes to its end.
     *
     * @param  list<Line>  $lines
     * @return list<Claim>
     */
    private function seconds(array $lines): array
    {
        $byRef = array_column($lines, null, 'ref');
        $seconds = [];
        foreach ($this->claims as $claim) {
            $line = $byRef[$claim->ref] ?? null;
            $quote = $line !== null && $claim->kind === 'price' && $claim->topic !== null && $claim->use === 'now' ? QuoteGate::find($line, $claim->quote) : null;
            for ($n = 0; $n < self::SECONDS && $quote instanceof Span && ($next = Change::second($quote, $claim->topicWords)) !== null; $n++) {
                $quote = new Span($line, $next->start, $next->end);
                if (! $this->isClaimed($line, $next)) {
                    $seconds["{$claim->ref} {$next->start}"] ??= new Claim($claim->ref, $quote->text(), 'price', 'offered', topic: $claim->topic, topicWords: $claim->topicWords);
                }
            }
        }

        return array_values($seconds);
    }

    /** The same number of this line stands in the words of a claim, wherever in the line. "1,000, yes, 1,000" is one number. */
    private function isClaimed(Line $line, Fact $number): bool
    {
        return array_any($this->claims, static fn (Claim $claim): bool => $claim->ref === $line->ref
            && array_any((new Line(ref: '', text: $claim->quote, language: $line->language))->facts(), static fn (Fact $said): bool => KeyFacts::same($said, $number)));
    }

    /**
     * @param  list<Line>  $lines
     * @param  array<string, NamedTopic>  $topics
     * @return list<Claim>
     */
    private function placed(Talk $talk, array $lines, array $topics): array
    {
        $at = [];
        foreach ($lines as $n => $line) {
            $at[$line->ref] ??= $n;
        }
        $order = array_keys($this->claims);
        usort($order, fn (int $a, int $b): int => [$at[$this->claims[$a]->ref] ?? -1, $a] <=> [$at[$this->claims[$b]->ref] ?? -1, $b]);
        $claims = [];
        foreach ($order as $n) {
            $claim = $this->claims[$n];
            $topic = $topics[$claim->topic ?? ''] ?? null;
            $isIt = $topic !== null && isset($at[$claim->ref]) && ($claim->topicWords === [] || $topic->hasAny($claim->topicWords)) && $talk->isAbout($claim, $topic, $at[$claim->ref]);
            $claims[$n] = new Claim($claim->ref, $claim->quote, $claim->kind, $claim->status, $claim->use, $isIt ? $claim->topic : null, $isIt ? $topic->all() : [], $claim->yesRef, $claim->yesQuote);
        }
        ksort($claims);

        return array_values($claims);
    }
}
