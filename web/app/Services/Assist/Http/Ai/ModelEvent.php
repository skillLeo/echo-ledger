<?php

declare(strict_types=1);

namespace App\Services\Assist\Http\Ai;

/**
 * One thing a model stream gives: the next piece of the answer; the input side the provider counted when the stream
 * opened (`opened`: what a cancelled answer is charged); a refusal the provider's server-side fallback answered on
 * (`refusal`: its category); the handoff to the fallback's model (`handoff`: the next attempt's model, '' when the
 * provider names none, billed at its own price even when the answer is cut short); that the model is still working
 * where nothing shows (`working`: thinking); or (once, usually at the end) the token counts as the provider reports
 * them, with each attempt's model and counts when its server-side fallback answered (`attempts`). `input` is the
 * uncached rest only.
 */
final readonly class ModelEvent
{
    /**
     * @param  array{input: int, cached: int, written: int, output: int, written_hour?: int}|null  $usage
     * @param  array{input: int, cached: int, written: int, output: int, written_hour?: int}|null  $opened
     * @param  list<array{model: string|null, tokens: array{input: int, cached: int, written: int, output: int, written_hour?: int}}>|null  $attempts
     */
    private function __construct(
        public ?string $text,
        public ?array $usage,
        public ?array $opened = null,
        public ?array $attempts = null,
        public ?string $refusal = null,
        public ?string $handoff = null,
        public bool $working = false,
    ) {}

    public static function text(string $text): self
    {
        return new self($text, null);
    }

    /**
     * @param  array{input: int, cached: int, written: int, output: int, written_hour?: int}  $usage
     * @param  list<array{model: string|null, tokens: array{input: int, cached: int, written: int, output: int, written_hour?: int}}>|null  $attempts
     */
    public static function usage(array $usage, ?array $attempts = null): self
    {
        return new self(null, $usage, attempts: $attempts);
    }

    /** @param  array{input: int, cached: int, written: int, output: int, written_hour?: int}  $opened */
    public static function opened(array $opened): self
    {
        return new self(null, null, opened: $opened);
    }

    /** The model declined and the provider's server-side fallback took over; [$category] as the provider names it. */
    public static function refused(string $category): self
    {
        return new self(null, null, refusal: $category);
    }

    /** The provider's server-side fallback handed the answer over to [$model] ('' when it names none). */
    public static function handoff(string $model): self
    {
        return new self(null, null, handoff: $model);
    }

    /** The model is working where nothing shows (its thinking). */
    public static function working(): self
    {
        return new self(null, null, working: true);
    }

    /** A piece of the answer (not counts or a note about the stream). */
    public function isText(): bool
    {
        return $this->text !== null;
    }
}
