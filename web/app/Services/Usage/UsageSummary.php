<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Services\LiveTranslate\LiveTranslateBudget;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Support\Carbon;

/**
 * The `usage` block of GET /api/config and POST /api/usage (docs/API.md): this calendar month, cut in the console's
 * display time zone. Sums the billable rows of the usage ledger.
 *
 * Without a workspace: the whole server against the A5 monthly cap (what BudgetGuard enforces). With one (B20):
 * `minutes` / `cost_usd` are that workspace's, and `warn` / `limit_reached` follow the tighter of the server cap and
 * the workspace plan's monthly minutes. Totals never depend on the workspace the request acts for.
 */
final class UsageSummary
{
    public function __construct(private readonly SettingsRepository $settings, private readonly PlanLimits $limits) {}

    /**
     * @return array{month: string, time_zone: string, period_start: string, period_end: string, minutes: float,
     *     cost_usd: float, limit_minutes: int|null, limit_usd: float|null, warn_at_percent: int, warn: bool, limit_reached: bool}
     */
    public function toArray(?int $workspaceId = null): array
    {
        $period = UsagePeriod::current($this->settings);
        [$serverMinutes, $serverCost] = $this->totals($period, null);
        [$minutes, $cost] = $workspaceId === null ? [$serverMinutes, $serverCost] : $this->totals($period, $workspaceId);
        $limitMinutes = $this->settings->monthlyMinutesLimit();
        $limitUsd = $this->settings->monthlyUsdLimit();
        $warnPercent = $this->settings->warnPercent();
        $planMinutes = $workspaceId === null ? null : $this->limits->plan($workspaceId)->monthly_minutes;

        // Fraction of the tightest limit that is used up; compared unrounded so the flags never disagree with the ledger.
        $used = max(
            $limitMinutes !== null ? $serverMinutes / $limitMinutes : 0.0,
            $limitUsd !== null ? $serverCost / $limitUsd : 0.0,
            $planMinutes !== null && $planMinutes > 0 ? $minutes / $planMinutes : 0.0,
        );

        return [
            'month' => $period['month'],
            'time_zone' => $period['zone'],
            'period_start' => $period['start']->toAtomString(),
            'period_end' => $period['end']->toAtomString(),
            'minutes' => round($minutes, 1),
            'cost_usd' => round($cost, 2),
            'limit_minutes' => $limitMinutes,
            'limit_usd' => $limitUsd,
            'warn_at_percent' => $warnPercent,
            'warn' => $used >= $warnPercent / 100,
            'limit_reached' => $used >= 1.0,
        ];
    }

    /**
     * Since launch (2.3): whether this month's cost for the whole server reached the share of the US$ limit the AI
     * features stop at (Settings › Monthly limit, 90 % by default), so what is left is kept for transcription. Never
     * without a US$ limit. [$server]: this summary for the whole server, when it was just read.
     *
     * @param  array{cost_usd: float, limit_usd: float|null}|null  $server
     */
    public function aiShareReached(?array $server = null): bool
    {
        $server ??= $this->toArray();

        return $server['limit_usd'] !== null && $server['cost_usd'] >= $server['limit_usd'] * $this->settings->aiStopPercent() / 100;
    }

    /**
     * Billed minutes and cost of the billable rows in the period, for one workspace or the whole server.
     *
     * @param  array{start: Carbon, end: Carbon}  $period
     * @return array{0: float, 1: float}
     */
    private function totals(array $period, ?int $workspaceId): array
    {
        $translate = LiveTranslateBudget::useCases();
        $totals = UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)
            ->when($workspaceId !== null, fn ($q) => $q->where('workspace_id', $workspaceId)
                // A workspace's own totals leave Live Translate out: it has its own budget there (LiveTranslateBudget).
                ->whereNotIn('use_case', $translate))
            ->where('billable', true)
            ->where('occurred_at', '>=', $period['start'])
            ->where('occurred_at', '<', $period['end'])
            ->toBase()
            // Since 2.0.0-cb the whole server's cost counts Live Translate too, as it does the AI features, so the US$ limit
            // and AI stops at see it (it pauses there, AiPause); its minutes are not transcription minutes and count in no
            // minutes limit. A practice's speech (since 2.0.0-ax) counts in the spend with no billed minutes: Practice's
            // budget is its own, the server's spending stop still sees what it cost.
            ->selectRaw('coalesce(sum(case when use_case in (?, ?) then 0 else billed_ms end), 0) as billed_ms, coalesce(sum(cost_usd), 0) as cost_usd', $translate)
            ->first();

        return [(float) ($totals->billed_ms ?? 0) / 60000, (float) ($totals->cost_usd ?? 0)];
    }
}
