<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Models\AssistUsage;
use App\Services\Assist\Http\Prompt\Prompt;

/**
 * One suggestion while its request is writing it (services/assist-relay/src/session.rs `Active`): the model now asked,
 * the words so far, the provider's counts, what an attempt given up for the fallback cost, and the times its latency
 * is made of. Lives in one request; what other requests must know is on the Card.
 */
final class Run
{
    public string $text = '';

    /** @var array{input: int, cached: int, written: int, output: int}|null */
    public ?array $usage = null;

    /** @var array{input: int, cached: int, written: int, output: int}|null the input side the provider counted at the stream's start */
    public ?array $opened = null;

    /** @var list<array{model: string|null, tokens: array{input: int, cached: int, written: int, output: int}}>|null each attempt the provider's server-side fallback made */
    public ?array $attempts = null;

    /** The category of a refusal on the way (the provider's server-side fallback answered, or ours did). */
    public ?string $refusal = null;

    /**
     * The route this answer runs on (AssistRoutes::lane): its options, first-token timeout, whether it streams a held
     * model, and the beta header it needs. Null: the model's own catalog entry (the automatic upgrade).
     *
     * @var array{options: array<string, mixed>, first_token_ms: int|null, stream: bool, thinking_tokens: int, beta: string|null, max_output_tokens: int}|null
     */
    public ?array $lane = null;

    /** Go deeper's tier (`light`, `standard`, `best`): its units once its first words reach the card. */
    public ?string $tier = null;

    /**
     * A fallback's answer written unseen while Me speaks (the broken one ended `superseded`): it comes as `better_ready`
     * for [$replaces] at its end, never in its place.
     */
    public bool $better = false;

    public SkipGate $gate;

    /** The natural style: the model's words made one plain paragraph before anything else sees them. */
    public ?PlainText $plain;

    /** This answer is held until complete (`hold_until_complete`): a refusal after words is never shown. */
    public bool $hold = false;

    public bool $fallbackUsed = false;

    /** The card's thinking level when this answer was asked for: its attempts, fallback and timing keep it. */
    public string $thinking = 'less';

    public float $requestedAt;

    public ?float $firstTokenAt = null;

    public ?float $lastTokenAt = null;

    public ?float $firstSentAt = null;

    public float $progressAt = 0.0;

    /** When the card was last looked at to see whether this suggestion is still the one being written. */
    public float $checkedAt = 0.0;

    /** @var array{tokens: array{input: int, cached: int, written: int, output: int}, micros: int}|null attempts given up for the fallback model */
    public ?array $abandoned = null;

    /**
     * The answer fitted to a question that showed Me's prepared answer (pack 2.1): the prepared answer's id, and when it
     * reached the card. Unseen until its first words; then it replaces the prepared one (`resolved`), or is finished
     * unseen and comes as `better_ready` (`hidden`), or is dropped (`dropped`: the prepared one left the card).
     */
    public ?string $tailor = null;

    public float $draftShownAt = 0.0;

    public bool $resolved = false;

    public bool $hidden = false;

    public bool $dropped = false;

    /**
     * @param  array{id: string, model: string, cents: int, reservation: AssistUsage|null, max: int, prompt: Prompt}|null  $upgrade  Balanced's upgrade for a hard question
     */
    public function __construct(
        public string $id,
        public readonly Origin $origin,
        public readonly string $mode,
        public string $model,
        public ?string $fallback,
        public readonly Prompt $prompt,
        public readonly int $max,
        public ?AssistUsage $reservation,
        public readonly float $t0,
        public ?string $replaces = null,
        public ?array $upgrade = null,
    ) {
        $this->gate = new SkipGate;
        $this->plain = $prompt->plain ? new PlainText($prompt->language) : null;
        $this->requestedAt = microtime(true);
    }

    /** Starts over on another model: the words and counts so far belong to the attempt given up. */
    public function switchTo(string $model): void
    {
        $this->model = $model;
        $this->fallback = null;
        $this->fallbackUsed = true;
        $this->text = '';
        $this->usage = null;
        $this->gate = new SkipGate;
        $this->plain = $this->prompt->plain ? new PlainText($this->prompt->language) : null;
        $this->hold = false;
        $this->opened = null;
        $this->attempts = null;
        $this->firstTokenAt = $this->lastTokenAt = null;
        // Go deeper's Light tier falls back within the answer route: the plain request of that model.
        $this->lane = $this->lane !== null ? [...$this->lane, 'options' => (array) config("assist.models.{$model}.options", []), 'first_token_ms' => null, 'beta' => null] : null;
    }

    /**
     * The counts of the attempt in hand: the provider's, or when it sent none (cut short) the estimate: the input side
     * the provider counted at the start of its stream (a cache read on a warm cache), else the prompt as input, and the
     * words so far as output.
     *
     * @return array{0: array{input: int, cached: int, written: int, output: int}, 1: bool} the counts and whether they are an estimate
     */
    public function tokens(): array
    {
        if ($this->usage !== null) {
            return [$this->usage, false];
        }
        $output = Pricing::estimateTokens($this->text);
        if ($this->opened !== null) {
            return [[...$this->opened, 'output' => max($this->opened['output'], $output)], true];
        }

        return [['input' => $this->prompt->tokens(), 'cached' => 0, 'written' => 0, 'output' => $output], true];
    }

    /**
     * What the attempt in hand cost, in micro-dollars: with server-side fallback each attempt at its own model's price
     * (the first one, which names none, at this run's; one the catalog doesn't know, at the dearest price it knows, so
     * it is never under-charged).
     *
     * @param  array{input: int, cached: int, written: int, output: int}  $tokens
     */
    public function cost(array $tokens): int
    {
        if ($this->usage === null || $this->attempts === null) {
            return Pricing::cost($this->model, $tokens);
        }
        $micros = 0;
        foreach ($this->attempts as $attempt) {
            $model = $attempt['model'] ?? $this->model;
            $micros += config("assist.models.{$model}") !== null ? Pricing::cost($model, $attempt['tokens']) : Pricing::dearest($attempt['tokens']);
        }

        return $micros;
    }
}
