<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;

/** What a model says it saw in a source, and which topics it means. */
final readonly class Claims
{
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
     * @param  list<Line>  $lines
     */
    public function where(array $lines): self
    {
        $talk = new Talk($lines, new Names($this->topics), $this->claims, $this->topics);
        $claims = $this->placed($talk, $lines, $this->topics);
        $kept = array_column($claims, 'topic');
        $work = array_filter($this->topics, static fn (NamedTopic $topic, string $key): bool => $topic->id === null && ! in_array($key, $kept, true) && $talk->isOnlyWork($topic), ARRAY_FILTER_USE_BOTH);
        if ($work !== []) {
            $topics = [...$this->topics, ...array_map(static fn (NamedTopic $topic): NamedTopic => $topic->asWork(), $work)];
            $claims = $this->placed(new Talk($lines, new Names($topics), $this->claims, $topics), $lines, $topics);
        }

        return new self($claims, $this->topics);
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
