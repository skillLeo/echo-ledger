<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Filament\Admin\Pages\ServerUsage;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Mail\SpendAlertMail;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\SettingsRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Since launch (2.3): the hourly spend check (`usage:spend-alerts`), so a bug, a loop or abuse is seen within the hour.
 * The super admins get an email and a notice, at most once in 24 hours each, when one customer's last 24 hours cost
 * more than `multiple` times their daily average over the `history_days` before and at least `min_usd`, or when the
 * server's last 24 hours pass the daily budget (`daily_usd`, else the monthly budget alert or US$ limit over the
 * month's days). Spend counts when the server wrote it (`created_at`): a device may date its report up to
 * UsageLedger::MAX_REPORT_AGE_DAYS back. Also the monthly budget alert (CostAlerts), hourly instead of after every
 * ledger row. A number and sums only, never a name, an email or anything said. An alert only: nothing stops.
 */
final class SpendAlerts
{
    public function __construct(private readonly SettingsRepository $settings, private readonly CostAlerts $monthly) {}

    /** Runs the checks and tells the super admins of what is new. False when an alert could not be sent. */
    public function check(): bool
    {
        $this->monthly->check();
        $since = now()->subDay();
        $ok = true;
        try {
            $days = max(1, min(31, (int) config('usage_alerts.history_days', 7)));
            foreach ($this->unusualCustomers($since, $days) as $userId => [$spent, $average]) {
                $url = ViewCustomer::getUrl(['record' => $userId], panel: 'admin');
                $ok = $this->tellOnce("spend-alert:customer:{$userId}", new SpendAlertMail($spent, $average, $url, $userId, $days)) && $ok;
            }
            $budget = $this->dailyBudget();
            $spent = $budget === null ? 0.0 : round((float) $this->spentBetween($since, null)->sum(), 2);
            if ($budget !== null && $spent >= $budget) {
                $ok = $this->tellOnce('spend-alert:server', new SpendAlertMail($spent, $budget, ServerUsage::getUrl(panel: 'admin'))) && $ok;
            }
        } catch (Throwable $e) {
            report($e);
            $ok = false;
        }

        return $ok;
    }

    /**
     * Customers past both `min_usd` and `multiple` times their daily average over the [$days] before the last 24 hours.
     *
     * @return array<int, array{0: float, 1: float}> user id => [spent in the last 24 hours, daily average before]
     */
    private function unusualCustomers(Carbon $since, int $days): array
    {
        $minimum = max(0.01, (float) config('usage_alerts.min_usd', 5));
        $multiple = max(1.0, (float) config('usage_alerts.multiple', 5));
        $recent = $this->spentBetween($since, null)->except([0])->filter(fn (float $spent): bool => $spent >= $minimum);
        if ($recent->isEmpty()) {
            return [];
        }
        $before = $this->spentBetween($since->copy()->subDays($days), $since, $recent->keys()->all());
        $unusual = [];
        foreach ($recent as $userId => $spent) {
            $average = ($before[$userId] ?? 0.0) / $days;
            if ($spent > $average * $multiple) {
                $unusual[(int) $userId] = [round($spent, 2), round($average, 2)];
            }
        }

        return $unusual;
    }

    /**
     * US$ of the billable rows the server wrote from [$from] until [$until] (now when null), per person; rows with no
     * person (0) count for the server's day, as the monthly budget alert counts them.
     *
     * @param  list<int|string>|null  $userIds
     * @return Collection<int, float> user id (0: none) => US$
     */
    private function spentBetween(Carbon $from, ?Carbon $until, ?array $userIds = null): Collection
    {
        return UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)->where('billable', true)
            // The index: a row written since [$from] is dated at most MAX_REPORT_AGE_DAYS before it (UsageLedger).
            ->where('occurred_at', '>=', $from->copy()->subDays(UsageLedger::MAX_REPORT_AGE_DAYS))
            ->where('created_at', '>=', $from)
            ->when($until !== null, fn (Builder $q) => $q->where('created_at', '<', $until))
            ->when($userIds !== null, fn (Builder $q) => $q->whereIn('user_id', $userIds))
            ->groupByRaw('coalesce(user_id, 0)')->toBase()->selectRaw('coalesce(user_id, 0) as payer, sum(cost_usd) as spent')->pluck('spent', 'payer')
            ->map(fn (mixed $spent): float => (float) $spent);
    }

    /** US$ a day: `daily_usd`, else the month's budget alert or US$ limit spread over its days; none set: no check. */
    private function dailyBudget(): ?float
    {
        $daily = config('usage_alerts.daily_usd');
        if (is_numeric($daily) && (float) $daily > 0) {
            return (float) $daily;
        }
        $month = $this->monthly->budget() ?? $this->settings->monthlyUsdLimit();

        return $month !== null && $month > 0 ? round($month / Carbon::now($this->settings->displayTimezone())->daysInMonth, 2) : null;
    }

    /**
     * Sends [$mail] to every super admin unless [$key] says it went in the last 24 hours. False when one could not be
     * told: the key goes again, so the next run tries again (a second email beats a lost one).
     */
    private function tellOnce(string $key, SpendAlertMail $mail): bool
    {
        if (! Cache::add($key, true, now()->addDay())) {
            return true;
        }
        $failed = false;
        foreach (User::query()->where('is_super_admin', true)->get() as $admin) {
            try {
                Mail::to($admin->email)->queue(clone $mail);
                app(ActivityFeed::class)->post($admin, 'cost_alert', $mail->title(), $mail->line(), null, 'heroicon-o-bell-alert', url: $mail->url);
            } catch (Throwable $e) {
                report($e);
                $failed = true;
            }
        }
        if ($failed) {
            Cache::forget($key);
        }

        return ! $failed;
    }
}
