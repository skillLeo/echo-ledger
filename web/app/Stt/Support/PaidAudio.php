<?php

declare(strict_types=1);

namespace App\Stt\Support;

/**
 * What an engine answered, and so charges for, while one run of a final transcript goes on (BW-117). A driver that sends
 * more than one request writes each answered one here; when a later one fails, TranscribeFinalJob counts these in the
 * usage ledger (UsageLedger::recordUnfinished). A finished run is counted from its result instead.
 */
final class PaidAudio
{
    /** Answered requests with the whole recording in them, one side each. */
    private int $sides = 0;

    /** The audio of the answered requests that held a part of it. */
    private int $ms = 0;

    private ?string $model = null;

    /** The engine answered for one side of the whole recording. */
    public function side(string $model): void
    {
        $this->sides++;
        $this->model = $model;
    }

    /** The engine answered for a part of [$ms]. */
    public function part(int $ms, string $model): void
    {
        $this->ms += max(0, $ms);
        $this->model = $model;
    }

    public function isEmpty(): bool
    {
        return $this->sides === 0 && $this->ms === 0;
    }

    public function sides(): int
    {
        return $this->sides;
    }

    public function ms(): int
    {
        return $this->ms;
    }

    public function model(): ?string
    {
        return $this->model;
    }
}
