<?php

declare(strict_types=1);

namespace App\Services\Usage;

/**
 * Answers whether the monthly transcription limit is reached (docs/API.md "Usage and monthly limit"), and since launch
 * (2.3) whether the AI features stop. The answers are remembered by this instance only, which the container builds per
 * request or job.
 */
final class BudgetGuard
{
    private ?bool $reached = null;

    private ?bool $aiStopped = null;

    public function __construct(private readonly UsageSummary $usage) {}

    public function limitReached(): bool
    {
        return $this->reached ??= $this->usage->toArray()['limit_reached'];
    }

    /**
     * Whether the server's AI features stop now (since launch, 2.3): views, screen descriptions, project AI and Live
     * Assist. They stop at a share of the monthly US$ limit (90 % by default), so the rest of the month is kept for
     * transcription, and with transcription at the limit itself. Asked when a new paid action starts (AiPause), never
     * in the middle of an answer.
     */
    public function aiStopped(): bool
    {
        if ($this->aiStopped === null) {
            $usage = $this->usage->toArray();
            $this->reached ??= $usage['limit_reached'];
            $this->aiStopped = $this->reached || $this->usage->aiShareReached($usage);
        }

        return $this->aiStopped;
    }
}
