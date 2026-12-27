<?php

declare(strict_types=1);

namespace App\Services\Assist\Http\Ai;

/**
 * How long a model may stay silent: until its first word the model's own first-token timeout counts from the request
 * (bytes that carry no word do not reset it); after the first word, a stream that sends nothing for the stall timeout
 * has failed (services/assist-relay/src/session.rs `spawn_attempt`). With [$allSeconds] the whole answer must be there by then.
 */
final class Deadline
{
    private float $start;

    private float $last;

    private bool $seen = false;

    public function __construct(public readonly float $firstSeconds, public readonly float $stallSeconds, public readonly ?float $allSeconds = null)
    {
        $this->start = $this->last = microtime(true);
    }

    /** Bytes arrived. */
    public function data(): void
    {
        $this->last = microtime(true);
    }

    /** The first word arrived: from now on the stall timeout counts. */
    public function wordSeen(): void
    {
        $this->seen = true;
        $this->last = microtime(true);
    }

    /**
     * The model is working (thinking, which is never shown): as after a first word, from now on the stall timeout
     * counts, so a model that thinks past its first-token timeout is not given up on while its stream goes on.
     */
    public function working(): void
    {
        $this->wordSeen();
    }

    public function exceeded(): bool
    {
        $now = microtime(true);
        if ($this->allSeconds !== null && $now - $this->start > $this->allSeconds) {
            return true;
        }

        return $this->seen ? $now - $this->last > $this->stallSeconds : $now - $this->start > $this->firstSeconds;
    }
}
