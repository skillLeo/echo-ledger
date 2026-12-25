<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\SttProviderKey;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\Workspaces\PlanLimits;

/**
 * Answers whether the monthly transcription limit is reached (docs/API.md "Usage and monthly limit"), and since launch
 * (2.3) whether the AI features stop. The answers are remembered by this instance only, which the container builds per
 * request or job.
 *
 * Since 2.0.0-bh the server's limit, like the plan's minutes since 2.0.0-bf, counts the final transcripts on their way
 * (PlanLimits::inFlight) at their estimate: the ledger counts one only when it completes, so recordings uploaded at once
 * near the limit, or live sessions started meanwhile, cannot together pass it. Since 2.0.0-bx its US$ limit also counts
 * each open live session with no report yet at its full cost (SttGrants::inFlightUsd), until it is reported or runs out.
 */
final class BudgetGuard
{
    private ?bool $reached = null;

    private ?bool $aiStopped = null;

    /** @var array{minutes: float, cost_usd: float, limit_minutes: int|null, limit_usd: float|null, limit_reached: bool}|null */
    private ?array $server = null;

    public function __construct(private readonly UsageSummary $usage) {}

    /** Whether new transcription stops: the month's minutes or US$, with the final transcripts on their way, reach the limit. */
    public function limitReached(): bool
    {
        if ($this->reached === null) {
            $server = $this->server();
            $this->reached = $server['limit_reached'] || (self::limited($server) && $this->over($this->ahead(app(PlanLimits::class)->inFlight(null)), 0, 0.0));
        }

        return $this->reached;
    }

    /**
     * Whether a final transcript of [$session] on [$provider] would pass the server's monthly limit (minutes or US$):
     * reached with what is used and the final transcripts on their way started before [$transcript] (never it), or
     * passed with this one's estimate too. Of two started at once the first runs, and the second counts the first.
     */
    public function finalPasses(Transcript $transcript, CaptureSession $session, SttProviderKey $provider): bool
    {
        $server = $this->server();
        if ($server['limit_reached']) {
            return true;
        }
        if (! self::limited($server)) {
            return false;
        }
        $limits = app(PlanLimits::class);
        $minutes = PlanLimits::estimatedMinutes($session, $provider);

        return $this->over($this->ahead($limits->inFlight(null, null, $transcript)), UsageLedger::minutesTaken($transcript) ? 0 : $minutes,
            $limits->estimatedCost($session, $provider, $minutes));
    }

    /**
     * [$transcripts] on their way, with the open live sessions' full cost since 2.0.0-bx (SttGrants::inFlightUsd), while
     * the server has a US$ limit.
     *
     * @param  array{minutes: int, cost_usd: float}  $transcripts
     * @return array{minutes: int, cost_usd: float}
     */
    private function ahead(array $transcripts): array
    {
        if ($this->server()['limit_usd'] !== null) {
            $transcripts['cost_usd'] += app(SttGrants::class)->inFlightUsd();
        }

        return $transcripts;
    }

    /**
     * Whether the server's AI features stop now (since launch, 2.3): views, screen descriptions, project AI and Live
     * Assist. They stop at a share of the monthly US$ limit (90 % by default), so the rest of the month is kept for
     * transcription, and with transcription at the limit itself. Asked when a new paid action starts (AiPause), never
     * in the middle of an answer. What the ledger counts only: an AI action never waits on transcripts on their way.
     */
    public function aiStopped(): bool
    {
        if ($this->aiStopped === null) {
            $server = $this->server();
            $this->aiStopped = $server['limit_reached'] || $this->usage->aiShareReached($server);
        }

        return $this->aiStopped;
    }

    /** @return array{minutes: float, cost_usd: float, limit_minutes: int|null, limit_usd: float|null, limit_reached: bool} */
    private function server(): array
    {
        return $this->server ??= $this->usage->toArray();
    }

    /** @param  array{limit_minutes: int|null, limit_usd: float|null}  $server */
    private static function limited(array $server): bool
    {
        return $server['limit_minutes'] !== null || $server['limit_usd'] !== null;
    }

    /**
     * Whether the month, with [$ahead] on its way, reaches a limit, or passes it with [$minutes] and [$cost] more.
     *
     * @param  array{minutes: int, cost_usd: float}  $ahead
     */
    private function over(array $ahead, int $minutes, float $cost): bool
    {
        $server = $this->server();
        $usedMinutes = $server['minutes'] + $ahead['minutes'];
        $usedCost = $server['cost_usd'] + $ahead['cost_usd'];

        return ($server['limit_minutes'] !== null && ($usedMinutes >= $server['limit_minutes'] || $usedMinutes + $minutes > $server['limit_minutes']))
            || ($server['limit_usd'] !== null && ($usedCost >= $server['limit_usd'] || $usedCost + $cost > $server['limit_usd']));
    }
}
