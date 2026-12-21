<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What Live Assist allows a person (docs/API_ASSIST.md "Plans", config/assist.php): the live modes of their plan, the
 * Practice mode every plan has, and the month's assist time and model budget, less what they used this month. Live
 * sessions and Practice have separate allowances (since 1.9.0-h): each counts only its own sessions and their usage.
 */
final class AssistPlans
{
    /** The relay accepts a token this long past its expiry (services/assist-relay/src/auth.rs leeway). */
    public const RELAY_LEEWAY_SECONDS = 60;

    /** Spending this soon after a claim may predate it (clocks and posts lag): it does not count against the claim. */
    public const CLAIM_SKEW_SECONDS = 5;

    /**
     * The assist time a super admin has left, whatever the month used: ten years. Finite, so the relay token and the
     * relay's clock carry it as any other budget.
     */
    public const NO_LIMIT_SECONDS = 10 * 365 * 24 * 3600;

    /** The usage `trigger` of a screen help answer a new picture went into: one look (services/assist-relay/PROTOCOL.md). */
    public const SCREEN_LOOK = 'screen_look';

    /** The outcomes of a look that counts: it answered, fully or in part. */
    public const SCREEN_LOOK_OUTCOMES = ['done', 'partial'];

    /** @var array<int, bool> whether each person asked about is the server's super admin (one query per person). */
    private array $noLimit = [];

    public function __construct(private readonly PlanLimits $limits, private readonly SettingsRepository $settings) {}

    /**
     * Whether [$userId] has no Live Assist or Practice limit: the server's super admin. Their usage and its cost are
     * still recorded; staff who are not super admin, and every customer, keep their plan's limits.
     */
    public function hasNoLimit(int $userId): bool
    {
        return $this->noLimit[$userId] ??= (bool) User::query()->whereKey($userId)->value('is_super_admin');
    }

    /**
     * The workspace's plan for Live Assist.
     *
     * @return array{key: string, claim: string, live_modes: list<string>, seconds: int, cents: int, practice: array{seconds: int, cents: int}, screen_looks: int}
     */
    public function for(int $workspaceId): array
    {
        $plan = $this->limits->plan($workspaceId);

        return ['key' => $plan->key, ...self::config($plan->key, $plan)];
    }

    /**
     * The modes a session may run: the plan's live modes, or Practice's on every plan.
     *
     * @return list<string>
     */
    public function modes(int $workspaceId, bool $practice): array
    {
        return $practice ? array_values((array) config('assist.practice_modes', ['fast'])) : $this->for($workspaceId)['live_modes'];
    }

    /**
     * The mode a live session asking for [$asked] runs: that mode when the plan has it. Balanced, the mode a session
     * gets when it names none and every new prep starts with, steps down to the plan's best mode below it, so a plan
     * whose live modes stop at Fast (Free, since 2026-12-16) starts from the same apps and preps as the others; Deep and
     * Max are chosen on purpose and stay as asked, for assertMode() to refuse with the plan that has them.
     */
    public function liveMode(int $workspaceId, string $asked): string
    {
        $live = $this->for($workspaceId)['live_modes'];
        if ($asked !== 'balanced' || in_array($asked, $live, true)) {
            return $asked;
        }
        // Below Balanced on the ladder (the most capable first): the first one the plan has.
        $order = array_values((array) config('assist.modes_order'));
        $below = array_slice($order, ((int) array_search($asked, $order, true)) + 1);
        foreach ($below as $mode) {
            if (in_array($mode, $live, true)) {
                return (string) $mode;
            }
        }

        return $asked;
    }

    /**
     * The month's live allowance, or Practice's: assist seconds and model budget in US cents.
     *
     * @return array{seconds: int, cents: int}
     */
    public function allowance(int $workspaceId, bool $practice): array
    {
        $plan = $this->for($workspaceId);

        return $practice ? $plan['practice'] : ['seconds' => $plan['seconds'], 'cents' => $plan['cents']];
    }

    /**
     * What is left this month of the live allowance, or of Practice's: assist seconds and model budget in US cents
     * (never below 0); a super admin's never runs out (hasNoLimit()). Each counts only its own kind of session, and the usage of those sessions (pending reservations
     * too, unless [$withPending] is false), less what the relay tokens of the sessions still on granted and they have not
     * spent yet (held()).
     *
     * @return array{seconds_left: int, cents_left: int}
     */
    public function left(int $workspaceId, int $userId, bool $practice, ?string $exceptClaimOf = null, bool $withPending = true): array
    {
        if ($this->hasNoLimit($userId)) {
            return ['seconds_left' => self::NO_LIMIT_SECONDS, 'cents_left' => max(1, (int) config('assist.super_admin_cents', 100_000_000))];
        }
        $allowance = $this->allowance($workspaceId, $practice);
        $seconds = $this->secondsUsed($userId, $practice);
        $spent = $this->spent($userId, $practice, $withPending);

        return [
            'seconds_left' => max(0, $allowance['seconds'] - $seconds),
            // Rounded first: $4.98 in decimals is 497.99999… cents in floats, which floor() would make one cent less.
            'cents_left' => max(0, (int) floor(round($allowance['cents'] - $spent * 100, 6)) - $this->held($userId, $practice, $exceptClaimOf)),
        ];
    }

    /**
     * US dollars this month's usage of [$userId]'s live sessions, or Practice's, cost. [$withPending] false leaves out
     * the reservations of calls still in flight (HTTP mode's mode choice follows what is spent, so it never moves for a
     * call in flight; the gate that takes a reservation counts them). Practice's include the speech its answers were
     * heard with (PracticeSpeech, since 2.0.0-aw), from the usage ledger.
     */
    public function spent(int $userId, bool $practice, bool $withPending = true): float
    {
        $models = (float) AssistUsage::query()->where('user_id', $userId)->where('occurred_at', '>=', $this->monthStart())
            ->when(! $withPending, fn ($q) => $q->where(fn ($w) => $w->whereNull('outcome')->orWhere('outcome', '!=', AssistBudget::PENDING)))
            ->whereIn('assist_session_id', $this->sessionsOf($userId, $practice)->select('id'))->sum('cost_usd');
        $speech = $practice ? (float) UsageLedgerEntry::query()->withoutGlobalScope(WorkspaceScope::class)->where('user_id', $userId)
            ->where('use_case', PracticeSpeech::USE_CASE)->where('billable', true)->where('occurred_at', '>=', $this->monthStart())->sum('cost_usd') : 0.0;

        return $models + $speech;
    }

    /**
     * The month's live allowance in seconds, what [$userId] used of it (never below 0 or above the allowance) and when it
     * starts again: GET /api/me/entitlements' `limits.assist_seconds` and the console's meter (PR-H02).
     *
     * @return array{limit: int|null, used: int, resets_at: string}
     */
    public function liveMeter(int $workspaceId, int $userId): array
    {
        // The super admin has no limit: none is sent (the apps say "No time limit"), with the time really used.
        if ($this->hasNoLimit($userId)) {
            return ['limit' => null, 'used' => $this->secondsUsed($userId, false), 'resets_at' => $this->resetsAt()->toAtomString()];
        }
        $allowance = $this->allowance($workspaceId, false)['seconds'];
        $left = $this->left($workspaceId, $userId, false)['seconds_left'];

        return ['limit' => $allowance, 'used' => max(0, $allowance - $left), 'resets_at' => $this->resetsAt()->toAtomString()];
    }

    /**
     * Screen help's looks [$userId] took this month (plan CA-A10): the relay's usage records with `trigger` `screen_look`
     * (a new picture went to the model) that gave an answer (`outcome` done or partial), in every workspace and every
     * session, deleted ones and Practice too. A question without a picture (`screen_text`), the same picture again
     * (`screen_repeat`), and a look that failed, was cancelled or was superseded before any words are no look.
     */
    public function screenLooksUsed(int $userId): int
    {
        return AssistUsage::query()->where('user_id', $userId)->where('occurred_at', '>=', $this->monthStart())
            ->where('trigger', self::SCREEN_LOOK)->whereIn('outcome', self::SCREEN_LOOK_OUTCOMES)->count();
    }

    /**
     * Screen help's looks [$userId] has left this month on [$workspaceId]'s plan, never below 0: the relay token's
     * `screen_looks_left`. The super admin has no limit (hasNoLimit()): their token carries
     * `assist.super_admin_screen_looks`, as their budget is a finite sum, while the meters say no limit (screenMeter()).
     */
    public function screenLooksLeft(int $workspaceId, int $userId): int
    {
        if ($this->hasNoLimit($userId)) {
            return max(1, (int) config('assist.super_admin_screen_looks', 100_000));
        }

        return max(0, $this->for($workspaceId)['screen_looks'] - $this->screenLooksUsed($userId));
    }

    /**
     * The month's screen help looks, what [$userId] used of them (never above the limit) and when they start again: GET
     * /api/me/entitlements' `limits.screen_looks` and the console's meter. The super admin's limit is null (no limit),
     * with the looks really taken.
     *
     * @return array{limit: int|null, used: int, resets_at: string}
     */
    public function screenMeter(int $workspaceId, int $userId): array
    {
        $used = $this->screenLooksUsed($userId);
        $limit = $this->hasNoLimit($userId) ? null : $this->for($workspaceId)['screen_looks'];

        return ['limit' => $limit, 'used' => $limit === null ? $used : min($limit, $used), 'resets_at' => $this->resetsAt()->toAtomString()];
    }

    /** Seconds [$userId]'s live sessions, or Practice's, ran this month. */
    private function secondsUsed(int $userId, bool $practice): int
    {
        $seconds = 0;
        $this->sessionsOf($userId, $practice)->where('started_at', '>=', $this->monthStart())->each(function (AssistSession $session) use (&$seconds): void {
            $seconds += $session->seconds();
        });

        return $seconds;
    }

    /** When the allowances start again: the 1st of next month, in the console's time zone (as monthStart()). */
    public function resetsAt(): Carbon
    {
        return Carbon::now($this->settings->displayTimezone())->startOfMonth()->addMonthNoOverflow();
    }

    /** The month the allowances count, in the console's time zone: "2026-12". */
    public function month(): string
    {
        return Carbon::now($this->settings->displayTimezone())->format('Y-m');
    }

    /**
     * What the relay may still spend of what its tokens granted, in cents: for each session still on (of this kind),
     * the budget its last token claimed less what the session spent since, never below 0. Both ends lean to holding
     * more, never less: a claim holds for the token's lifetime plus the relay's 60 s of leeway on its expiry, and only
     * spending from 5 s after the claim counts against it (the relay's clock and its posts may lag the server's, so a
     * call stamped just after the claim may have been made under the token before). [$except] is the session whose own
     * claim is being made again (a token refresh).
     */
    private function held(int $userId, bool $practice, ?string $except): int
    {
        $held = 0;
        AssistSession::query()->withoutGlobalScopes()->where('user_id', $userId)->where('practice', $practice)->where('status', 'active')
            ->whereNotNull('claimed_cents')->where('claimed_at', '>', now()->subSeconds((int) config('assist.token_ttl_seconds', 900) + self::RELAY_LEEWAY_SECONDS))
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))
            ->each(function (AssistSession $session) use (&$held): void {
                $since = (float) AssistUsage::query()->where('assist_session_id', $session->id)
                    ->where('occurred_at', '>', $session->claimed_at->copy()->addSeconds(self::CLAIM_SKEW_SECONDS))->sum('cost_usd');
                $held += max(0, (int) $session->claimed_cents - (int) ceil($since * 100));
            });

        return $held;
    }

    /**
     * `402 budget_exhausted` when the month's assist time or model budget (live, or Practice's) is used up, or fewer
     * than [$cents] US cents of the budget are left (a practice's speech token asks for a few minutes of speech); what
     * [$exceptClaimOf]'s own relay token holds is left out (that session asking for more of its own).
     */
    public function assertLeft(int $workspaceId, int $userId, bool $practice, ?string $exceptClaimOf = null, int $cents = 1): void
    {
        $left = $this->left($workspaceId, $userId, $practice, $exceptClaimOf);
        if ($left['seconds_left'] <= 0 || $left['cents_left'] < max(1, $cents)) {
            throw new ApiError(402, 'budget_exhausted', $practice
                ? 'This month\'s Practice time is used up. It starts again next month.'
                : 'This month\'s Live Assist time is used up. Captions keep working.', ['fallback' => $practice ? 'none' : 'captions_only']);
        }
    }

    /** `403 feature_not_in_plan` for a live session on a plan without live modes, or a mode the plan leaves out. */
    public function assertMode(int $workspaceId, string $mode, bool $practice): void
    {
        if ($practice) {
            return;
        }
        $live = $this->for($workspaceId)['live_modes'];
        if ($live === []) {
            throw new ApiError(403, 'feature_not_in_plan', 'Live Assist during calls is not in your plan. Practice is.', [
                'feature' => 'live_assist', 'lowest_plan' => $this->lowestPlan(null),
            ]);
        }
        if (! in_array($mode, $live, true)) {
            throw new ApiError(403, 'feature_not_in_plan', 'This Live Assist mode is not in your plan.', [
                'feature' => 'assist_mode', 'mode' => $mode, 'lowest_plan' => $this->lowestPlan($mode),
            ]);
        }
    }

    /** The cheapest plan on offer with [$mode] live (any live mode when null). */
    public function lowestPlan(?string $mode): ?string
    {
        foreach (app(Entitlements::class)->offered() as $plan) {
            $live = self::config($plan->key)['live_modes'];
            if ($mode === null ? $live !== [] : in_array($mode, $live, true)) {
                return $plan->key;
            }
        }

        return null;
    }

    /**
     * The Live Assist values of one plan key; a plan the file does not name gets Free's.
     *
     * @return array{claim: string, live_modes: list<string>, seconds: int, cents: int, practice: array{seconds: int, cents: int}, screen_looks: int}
     */
    public static function config(string $planKey, ?Plan $row = null): array
    {
        $plans = (array) config('assist.plans', []);
        $plan = (array) ($plans[$planKey] ?? $plans[Plan::FREE] ?? []);
        // Since v2.0 the plan's own allowances (Admin › Plans) win; an empty one is the config's.
        $minutes = fn (?int $value, int $fallback): int => $value !== null ? max(0, $value) * 60 : $fallback;
        $cents = fn (mixed $usd, int $fallback): int => $usd !== null ? max(0, (int) round((float) $usd * 100)) : $fallback;

        return [
            'claim' => in_array($plan['claim'] ?? null, ['free', 'pro', 'ultra'], true) ? (string) $plan['claim'] : 'free',
            // In the plan's own order (the cheapest first, as the contract's example); only modes there are.
            'live_modes' => array_values(array_filter((array) ($plan['live_modes'] ?? []), fn (mixed $m): bool => in_array($m, (array) config('assist.modes_order'), true))),
            'seconds' => $minutes($row?->assist_minutes, (int) ($plan['seconds'] ?? 0)),
            'cents' => $cents($row?->assist_usd, (int) ($plan['cents'] ?? 0)),
            'practice' => [
                'seconds' => $minutes($row?->practice_minutes, (int) ($plan['practice']['seconds'] ?? 0)),
                'cents' => $cents($row?->practice_usd, (int) ($plan['practice']['cents'] ?? 0)),
            ],
            // Since CA-A10: screen help's looks a month per person; the plan's own (Admin › Plans) wins.
            'screen_looks' => $row?->screen_looks !== null ? max(0, $row->screen_looks) : max(0, (int) ($plan['screen_looks'] ?? 0)),
        ];
    }

    private function monthStart(): Carbon
    {
        return Carbon::now($this->settings->displayTimezone())->startOfMonth()->utc();
    }

    /**
     * [$userId]'s live sessions, or Practice's, in every workspace, deleted ones too (deleting one never gives back
     * what it used).
     *
     * @return Builder<AssistSession>
     */
    private function sessionsOf(int $userId, bool $practice): Builder
    {
        return AssistSession::query()->withoutGlobalScopes()->withTrashed()->where('user_id', $userId)->where('practice', $practice);
    }
}
