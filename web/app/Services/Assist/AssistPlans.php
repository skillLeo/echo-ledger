<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Exceptions\ApiError;
use App\Models\AssistSession;
use App\Models\AssistUncharged;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UpgradeRequest;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AuditLog;
use App\Services\Entitlements\Entitlements;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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

    /**
     * Since V23-15: the plan features the relay token's `features` names (services/assist-relay/PROTOCOL.md), the keys of
     * Features::CALL_ASSISTANT.
     */
    public const FEATURES = ['screen_help', 'project_folder'];

    /** The Go deeper tiers, cheapest first. */
    public const TIERS = ['light', 'standard', 'best'];

    /**
     * Since V23-15: where the super admin's "View Call Assistant as" choice is kept, in their `console_preferences`
     * (Settings › Plan): a plan key, or none for everything.
     */
    public const VIEW_AS_PREFERENCE = 'call_assistant_view_as';

    /** @var array<int, bool> whether each person asked about is the server's super admin (one query per person). */
    private array $noLimit = [];

    /** @var array<int, string|null> each super admin's "View Call Assistant as" plan key, null for everything. */
    private array $viewAs = [];

    public function __construct(private readonly PlanLimits $limits, private readonly SettingsRepository $settings) {}

    /**
     * Whether [$userId] has no Live Assist or Practice limit: the server's super admin. Their usage and its cost are
     * still recorded; staff who are not super admin, and every customer, keep their plan's limits.
     */
    public function hasNoLimit(int $userId): bool
    {
        return $this->isSuperAdmin($userId) && $this->viewAs($userId) === null;
    }

    /**
     * Since V23-15: the plan the super admin chose to see Call Assistant as, to test it (Settings › Plan › View Call
     * Assistant as): its tiers, counts, minutes and budgets instead of everything with no limit. Their usage is recorded
     * as always. Null for everyone else, and for a plan that is gone or archived.
     */
    public function viewAs(int $userId): ?string
    {
        if (array_key_exists($userId, $this->viewAs)) {
            return $this->viewAs[$userId];
        }
        $key = null;
        if ($this->isSuperAdmin($userId)) {
            $chosen = data_get(User::query()->whereKey($userId)->value('console_preferences'), self::VIEW_AS_PREFERENCE);
            $key = is_string($chosen) && Plan::query()->where('key', $chosen)->whereNull('archived_at')->exists() ? $chosen : null;
        }

        return $this->viewAs[$userId] = $key;
    }

    /**
     * Since V23-15: sets the super admin's "View Call Assistant as" to [$planKey] (a plan on offer), or back to
     * everything with null, in the activity log. Nobody else can.
     */
    public function setViewAs(User $user, ?string $planKey): void
    {
        abort_unless($user->is_super_admin, 403);
        abort_unless($planKey === null || in_array($planKey, array_keys(self::viewAsChoices()), true), 422);
        $preferences = (array) ($user->console_preferences ?? []);
        if ($planKey === null) {
            unset($preferences[self::VIEW_AS_PREFERENCE]);
        } else {
            $preferences[self::VIEW_AS_PREFERENCE] = $planKey;
        }
        $before = $this->viewAs($user->id);
        $user->forceFill(['console_preferences' => $preferences])->save();
        unset($this->viewAs[$user->id]);
        // Since V23-15 in the activity log: while it is on, their Call Assistant runs as a customer's plan.
        if ($before !== $planKey) {
            $name = fn (?string $key): string => $key === null ? 'Super admin, no limits' : (self::viewAsChoices()[$key] ?? $key);
            app(AuditLog::class)->record('assist_view_as_changed', $user->id, $user, 'Call Assistant viewed as '.$name($planKey),
                ['from' => $before, 'to' => $planKey]);
        }
    }

    /**
     * The plans the super admin may view Call Assistant as: the ones on offer, cheapest first (key => name).
     *
     * @return array<string, string>
     */
    public static function viewAsChoices(): array
    {
        $out = [];
        foreach (app(Entitlements::class)->offered() as $plan) {
            $out[$plan->key] = $plan->name;
        }

        return $out;
    }

    /** Whether [$userId] is a super admin, whatever plan they view Call Assistant as. */
    public function isSuperAdmin(int $userId): bool
    {
        return $this->noLimit[$userId] ??= (bool) User::query()->whereKey($userId)->value('is_super_admin');
    }

    /**
     * The workspace's plan for Live Assist; for the super admin viewing it as another plan ([$userId], viewAs()), that
     * plan.
     *
     * @return array{key: string, claim: string, live_modes: list<string>, seconds: int, cents: int, practice: array{seconds: int, cents: int}, screen_looks: int, deeper_units: int, prep_builds: int, grace_seconds: int, features: list<string>, tiers: list<string>}
     */
    public function for(int $workspaceId, ?int $userId = null): array
    {
        $plan = $this->plan($workspaceId, $userId);

        return ['key' => $plan->key, ...self::config($plan->key, $plan)];
    }

    /** The plan Call Assistant counts [$userId] on: [$workspaceId]'s, or the one the super admin views it as. */
    public function plan(int $workspaceId, ?int $userId = null): Plan
    {
        $as = $userId !== null ? $this->viewAs($userId) : null;

        return ($as !== null ? Plan::query()->where('key', $as)->first() : null) ?? $this->limits->plan($workspaceId);
    }

    /**
     * The modes a session may run: the plan's live modes, or Practice's on every plan.
     *
     * @return list<string>
     */
    public function modes(int $workspaceId, bool $practice, ?int $userId = null): array
    {
        return $practice ? array_values((array) config('assist.practice_modes', ['fast'])) : $this->for($workspaceId, $userId)['live_modes'];
    }

    /**
     * The mode a live session asking for [$asked] runs: that mode when the plan has it. Balanced, the mode a session
     * gets when it names none and every new prep starts with, steps down to the plan's best mode below it, so a plan
     * whose live modes stop at Fast (Free, since 2026-12-16) starts from the same apps and preps as the others; Deep and
     * Max are chosen on purpose and stay as asked, for assertMode() to refuse with the plan that has them.
     */
    public function liveMode(int $workspaceId, string $asked, ?int $userId = null): string
    {
        $live = $this->for($workspaceId, $userId)['live_modes'];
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
    public function allowance(int $workspaceId, bool $practice, ?int $userId = null): array
    {
        $plan = $this->for($workspaceId, $userId);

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
        $allowance = $this->allowance($workspaceId, $practice, $userId);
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
     * heard with (PracticeSpeech, since 2.0.0-ax), from the usage ledger.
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
        $allowance = $this->allowance($workspaceId, false, $userId)['seconds'];
        $left = $this->left($workspaceId, $userId, false)['seconds_left'];

        return ['limit' => $allowance, 'used' => max(0, $allowance - $left), 'resets_at' => $this->resetsAt()->toAtomString()];
    }

    /**
     * Screen help's looks [$userId] took this month (plan CA-A10): the relay's usage records with `trigger` `screen_look`
     * (a new picture went to the model) that gave an answer (`outcome` done or partial), in every workspace and every
     * session, deleted ones and Practice too. A question without a picture (`screen_text`), the same picture again
     * (`screen_repeat`), and a look that failed, was cancelled or was superseded before any words are no look.
     */
    public function screenLooksUsed(int $userId, ?int $workspaceId = null): int
    {
        return AssistUsage::query()->where('user_id', $userId)->where('occurred_at', '>=', $this->countedFrom($workspaceId, $userId))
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

        return max(0, $this->counts($workspaceId, $userId)['screen_looks'] - $this->screenLooksUsed($userId, $workspaceId));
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
        $used = $this->screenLooksUsed($userId, $workspaceId);
        $limit = $this->hasNoLimit($userId) ? null : $this->counts($workspaceId, $userId)['screen_looks'];

        return ['limit' => $limit, 'used' => $limit === null ? $used : min($limit, $used), 'resets_at' => $this->resetsAt()->toAtomString()];
    }

    /**
     * The month's counts of [$workspaceId]'s plan per person, or (since V23-15) the 7-day trial's own while it runs:
     * Admin › Plans › Trial (settings `assist.trial.*`), else config/assist.php's `trial`. The super admin viewing
     * Call Assistant as a plan ([$userId], viewAs()) gets that plan's.
     *
     * @return array{screen_looks: int, deeper_units: int, prep_builds: int, trial: bool}
     */
    public function counts(int $workspaceId, ?int $userId = null): array
    {
        $plan = $this->for($workspaceId, $userId);
        if (($userId !== null && $this->viewAs($userId) !== null) || app(Entitlements::class)->trialEndsAt($workspaceId) === null) {
            return ['screen_looks' => $plan['screen_looks'], 'deeper_units' => $plan['deeper_units'], 'prep_builds' => $plan['prep_builds'], 'trial' => false];
        }

        return [...self::trialCounts($this->settings), 'trial' => true];
    }

    /**
     * The trial's counts: Admin › Plans › Trial's, else config/assist.php's.
     *
     * @return array{screen_looks: int, deeper_units: int, prep_builds: int}
     */
    public static function trialCounts(SettingsRepository $settings): array
    {
        $out = [];
        foreach (['screen_looks', 'deeper_units', 'prep_builds'] as $key) {
            $value = $settings->get('assist.trial.'.$key);
            $out[$key] = max(0, is_numeric($value) ? (int) $value : (int) config('assist.trial.'.$key, 0));
        }

        /** @var array{screen_looks: int, deeper_units: int, prep_builds: int} $out */
        return $out;
    }

    /**
     * Go deeper units [$userId] took this month (V23-15): the `deeper_units` of every usage record in every workspace
     * and session (1 a Standard answer, 2.5 a Best one), whatever its outcome. The relay sends units only once an
     * answer's words were shown (PROTOCOL.md, Plan enforcement), and a card has no partial outcome, so a Go deeper
     * cancelled after its first words counts too. A record without units (NULL: none sent, a Light answer, or a bad
     * value V23-31's parsing left out) counts 0.
     */
    public function deeperUsed(int $userId, ?int $workspaceId = null): float
    {
        return round((float) AssistUsage::query()->where('user_id', $userId)->where('occurred_at', '>=', $this->countedFrom($workspaceId, $userId))
            ->whereRaw('COALESCE(deeper_units, 0) > 0')->sum(DB::raw('COALESCE(deeper_units, 0)')), 1);
    }

    /** Go deeper units [$userId] has left this month, never below 0; null for the super admin (not counted). */
    public function deeperLeft(int $workspaceId, int $userId): ?float
    {
        if ($this->hasNoLimit($userId)) {
            return null;
        }

        return max(0.0, round($this->counts($workspaceId, $userId)['deeper_units'] - $this->deeperUsed($userId, $workspaceId), 1));
    }

    /**
     * Get ready builds [$userId] took this month (V23-15): each prep build that was written (`prep_build`, outcome
     * done), a Best one counting 2.5 (`assist.tier_units`).
     */
    public function prepBuildsUsed(int $userId, ?int $workspaceId = null): float
    {
        $units = (array) config('assist.tier_units', []);
        $used = 0.0;
        AssistUsage::query()->where('user_id', $userId)->where('occurred_at', '>=', $this->countedFrom($workspaceId, $userId))->where('kind', 'prep_build')
            ->where('outcome', 'done')->selectRaw('mode, COUNT(*) AS n')->groupBy('mode')->toBase()->get()
            ->each(function (object $row) use ($units, &$used): void {
                $used += (int) $row->n * (float) ($units[(string) $row->mode] ?? 1.0);
            });

        return round($used, 1);
    }

    /**
     * A month's counter for the apps' meters and the console (GET /api/me/entitlements' `limits.go_deeper` and
     * `limits.get_ready`): the limit (null for the super admin), what is used (never above the limit) and when it starts
     * again.
     *
     * @return array{limit: int|null, used: float, resets_at: string}
     */
    public function counterMeter(int $workspaceId, int $userId, string $counter): array
    {
        $used = $counter === 'deeper_units' ? $this->deeperUsed($userId, $workspaceId) : $this->prepBuildsUsed($userId, $workspaceId);
        $limit = $this->hasNoLimit($userId) ? null : $this->counts($workspaceId, $userId)[$counter];

        return ['limit' => $limit, 'used' => $limit === null ? $used : min((float) $limit, $used), 'resets_at' => $this->resetsAt()->toAtomString()];
    }

    /**
     * The grace [$userId] used this month (V23-15): once their live minutes ran out during a call, the relay answered
     * on for at most the grace, its usage records marked `grace`. The grace's seconds are the live time past the month's
     * allowance, counted only in a month that had a graced answer, and never more than the plan's grace.
     */
    public function graceUsed(int $workspaceId, int $userId): int
    {
        $graced = AssistUsage::query()->where('user_id', $userId)->where('occurred_at', '>=', $this->monthStart())->where('grace', true)
            ->whereIn('assist_session_id', $this->sessionsOf($userId, false)->select('id'))->exists();
        if (! $graced) {
            return 0;
        }
        $plan = $this->for($workspaceId, $userId);

        return min($plan['grace_seconds'], max(0, $this->secondsUsed($userId, false) - $plan['seconds']));
    }

    /**
     * The grace [$userId] has left this month after the live minutes run out (the relay token's `grace_left_secs`; 0:
     * none). Practice has none.
     */
    public function graceLeft(int $workspaceId, int $userId, bool $practice): int
    {
        if ($practice) {
            return 0;
        }

        return max(0, $this->for($workspaceId, $userId)['grace_seconds'] - $this->graceUsed($workspaceId, $userId));
    }

    /**
     * The month's Light line for [$userId]'s live calls (CA-A10), in US cents left: once what is left of the live budget
     * is at or below it (`assist.light_from` of it spent, 90%), the deep jobs run on Light (the relay token's
     * `budget.light_at_cents`; HTTP mode switches at the same point). Null when there is nothing to switch: Practice,
     * a plan with no tier above Light (Free), and the super admin.
     */
    public function lightAtCents(int $workspaceId, int $userId, bool $practice): ?int
    {
        if ($practice || $this->hasNoLimit($userId) || $this->tiers($workspaceId, $userId) === ['light']) {
            return null;
        }
        $share = self::lightFrom(self::LIGHT_LIVE);

        return (int) round($this->allowance($workspaceId, false, $userId)['cents'] * (1 - $share));
    }

    /** The Light lines' settings (Admin › Plans): live calls' (lightAtCents()) and Get ready's (PrepLimits::saving()). */
    public const LIGHT_LIVE = 'assist.light_from';

    public const LIGHT_PREP = 'assist_prep.light_from';

    /**
     * Where a month's Light line [$key] falls, as the share of the budget spent (CA-A10, 90% by default): Admin › Plans'
     * setting of the same name, else the config's; between 0 and 1.
     */
    public static function lightFrom(string $key): float
    {
        $set = app(SettingsRepository::class)->get($key);

        return min(1.0, max(0.0, is_numeric($set) ? (float) $set : (float) config($key, 0.9)));
    }

    /**
     * The Go deeper tiers [$userId] may use on [$workspaceId]'s plan (the relay token's `tiers`): every tier for the
     * super admin.
     *
     * @return list<string>
     */
    public function tiers(int $workspaceId, int $userId): array
    {
        return $this->hasNoLimit($userId) ? self::TIERS : $this->for($workspaceId, $userId)['tiers'];
    }

    /**
     * The Call Assistant features of [$workspaceId]'s plan (the relay token's `features`): all of them for the super
     * admin.
     *
     * @return list<string>
     */
    public function features(int $workspaceId, int $userId): array
    {
        return $this->hasNoLimit($userId) ? self::FEATURES : $this->for($workspaceId, $userId)['features'];
    }

    /**
     * Seconds [$userId]'s live sessions, or Practice's, ran this month, less what each lost to our own failures
     * (AssistUncharged; since V23-15, at most AssistUncharged::PER_SESSION_SECONDS a session). Each second counts in the
     * month it falls in: of a call that was on when the month began, what it ran and what it lost since then.
     */
    private function secondsUsed(int $userId, bool $practice): int
    {
        $month = $this->monthStart();
        // One call at a time, live or Practice: of those that began before the month, only the last can have been on then.
        $last = AssistSession::query()->withoutGlobalScopes()->where('user_id', $userId)->where('started_at', '<', $month)
            ->selectRaw('COALESCE(MAX(started_at), ?)', [$month]);
        $sessions = $this->sessionsOf($userId, $practice)->where('started_at', '>=', $last)
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $month))->get();
        if ($sessions->isEmpty()) {
            return 0;
        }
        $uncharged = AssistUncharged::query()->where('user_id', $userId)->whereIn('assist_session_id', $sessions->modelKeys())->get()->groupBy('assist_session_id');
        $since = fn (Carbon $at): int => max(0, (int) $month->diffInSeconds($at));
        $seconds = 0;
        foreach ($sessions as $session) {
            $before = $session->started_at->lt($month);
            // One still marked on after its app went away ends where its last token ran out, as it will be ended.
            $end = $session->ended_at ?? AssistRecords::goneAt($session) ?? now();
            $ran = $before ? $since($end) : $session->seconds_used ?? (int) $session->started_at->diffInSeconds($end, true);
            $back = 0;
            foreach ($uncharged->get($session->id, []) as $lost) {
                // Lost until `occurred_at`: when the relay didn't say it, the moment its report came.
                $back += $before ? min($lost->seconds, $since($lost->occurred_at)) : $lost->seconds;
            }
            $seconds += max(0, $ran - min(AssistUncharged::PER_SESSION_SECONDS, $back));
        }

        return $seconds;
    }

    /**
     * The session [$userId] has on now, a call or Practice: one at a time, so the last one that began. None once its app
     * went away (AssistRecords::goneAt()).
     */
    public function onNow(int $userId): ?AssistSession
    {
        $last = AssistSession::query()->withoutGlobalScopes()->where('user_id', $userId)->latest('started_at')->first();

        return $last !== null && ! $last->ended() && AssistRecords::goneAt($last) === null ? $last : null;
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
    public function assertMode(int $workspaceId, string $mode, bool $practice, ?int $userId = null): void
    {
        if ($practice) {
            return;
        }
        $live = $this->for($workspaceId, $userId)['live_modes'];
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
     * The Live Assist values of one plan key; a plan the file does not name gets Free's, but for its model tiers
     * (PrepLimits::newPlanTiers).
     *
     * @return array{claim: string, live_modes: list<string>, seconds: int, cents: int, practice: array{seconds: int, cents: int}, screen_looks: int, deeper_units: int, prep_builds: int, grace_seconds: int, features: list<string>, tiers: list<string>}
     */
    public static function config(string $planKey, ?Plan $row = null): array
    {
        $plans = (array) config('assist.plans', []);
        $plan = (array) ($plans[$planKey] ?? $plans[Plan::FREE] ?? []);
        // Since v2.0 the plan's own allowances (Admin › Plans) win; an empty one is the config's.
        $minutes = fn (?int $value, int $fallback): int => $value !== null ? max(0, $value) * 60 : $fallback;
        $cents = fn (mixed $usd, int $fallback): int => $usd !== null ? max(0, (int) round((float) $usd * 100)) : $fallback;
        $count = fn (?int $value, mixed $fallback): int => max(0, $value ?? (int) $fallback);
        $live = array_values(array_filter((array) ($plan['live_modes'] ?? []), fn (mixed $m): bool => in_array($m, (array) config('assist.modes_order'), true)));
        // The models Go deeper and Get ready may use (Admin › Plans, Light always), each the live modes' until the plan
        // switches it; a plan the file doesn't name has Get ready's default for it (Light and Standard), so Go deeper,
        // Get ready and the form agree. The live modes stay the plan's: the relay allows them by the token's `plan`.
        $tiers = self::planTiers(isset($plans[$planKey]) ? self::tiersOf($live) : PrepLimits::newPlanTiers(), $row);
        // Since V23-15 the Call Assistant's features are the plan's (Admin › Plans), each the config's until it sets it.
        $features = array_values(array_filter(self::FEATURES, function (string $feature) use ($plan, $row): bool {
            $default = in_array($feature, (array) ($plan['features'] ?? []), true);

            return $row !== null ? $row->assistFeature($feature, $default) : $default;
        }));

        return [
            'claim' => in_array($plan['claim'] ?? null, ['free', 'pro', 'ultra'], true) ? (string) $plan['claim'] : 'free',
            // In the plan's own order (the cheapest first, as the contract's example); only modes there are.
            'live_modes' => $live,
            'seconds' => $minutes($row?->assist_minutes, (int) ($plan['seconds'] ?? 0)),
            'cents' => $cents($row?->assist_usd, (int) ($plan['cents'] ?? 0)),
            'practice' => [
                'seconds' => $minutes($row?->practice_minutes, (int) ($plan['practice']['seconds'] ?? 0)),
                'cents' => $cents($row?->practice_usd, (int) ($plan['practice']['cents'] ?? 0)),
            ],
            // Since CA-A10: screen help's looks a month per person; the plan's own (Admin › Plans) wins. None on a plan
            // without screen help (since V23-15 a feature of its own).
            'screen_looks' => in_array('screen_help', $features, true) ? $count($row?->screen_looks, $plan['screen_looks'] ?? 0) : 0,
            // Since V23-15: Go deeper units and Get ready builds a month per person, the plan's own winning; the grace
            // after the live minutes; the features and the Go deeper tiers.
            'deeper_units' => $count($row?->deeper_units, $plan['deeper_units'] ?? 0),
            'prep_builds' => $count($row?->prep_builds, $plan['prep_builds'] ?? 0),
            'grace_seconds' => max(0, (int) ($plan['grace_seconds'] ?? 0)),
            'features' => $features,
            'tiers' => $tiers,
        ];
    }

    /** The plan's switches for the model tiers above Light (Admin › Plans), stored with its features. */
    public const TIER_SWITCHES = ['standard' => 'tier_standard', 'best' => 'tier_best'];

    /**
     * The model tiers of a plan: Light, and Standard and Best as its row switched them (TIER_SWITCHES), each [$default]'s
     * until it does.
     *
     * @param  list<string>  $default
     * @return list<string>
     */
    public static function planTiers(array $default, ?Plan $row): array
    {
        $tiers = ['light'];
        foreach (self::TIER_SWITCHES as $tier => $switch) {
            $on = in_array($tier, $default, true);
            if ($row?->assistFeature($switch, $on) ?? $on) {
                $tiers[] = $tier;
            }
        }

        return $tiers;
    }

    /**
     * Since V23-15: the Go deeper units of an answer [$model] wrote off the relay, by the relay's rule (session.rs,
     * internal.rs): Best (Opus) its tier's (config assist.tier_units), Standard (Sonnet) likewise, and 0 on Light (the
     * fast model), which a Go deeper never counts. tier_units.light stays 1 for Get ready builds only.
     */
    public static function deeperUnits(string $model): float
    {
        $tier = match (true) {
            str_contains($model, 'opus') => 'best',
            str_contains($model, 'sonnet') => 'standard',
            default => null,
        };

        return $tier === null ? 0.0 : (float) config("assist.tier_units.{$tier}", 1.0);
    }

    /**
     * The Go deeper tiers [$modes] give (the relay's own rule when the token names none): Light always, Standard with
     * balanced, Best with deep.
     *
     * @param  list<string>  $modes
     * @return list<string>
     */
    public static function tiersOf(array $modes): array
    {
        return array_values(array_filter([
            'light',
            in_array('balanced', $modes, true) ? 'standard' : null,
            in_array('deep', $modes, true) ? 'best' : null,
        ]));
    }

    /**
     * Where [$userId]'s counters (Go deeper, Get ready, screen looks) start on [$workspaceId] (since V23-15): the trial's
     * start while the trial's own counts apply (counts()), so its counts are the trial's whatever the month; else the
     * later of the 1st of this month and the trial's end (trialEnd()), so a trial that turns into a plan starts that
     * plan's counts fresh. Without a workspace, the month.
     */
    private function countedFrom(?int $workspaceId, int $userId): Carbon
    {
        $month = $this->monthStart();
        if ($workspaceId === null) {
            return $month;
        }
        if ($this->counts($workspaceId, $userId)['trial']) {
            $started = Workspace::query()->whereKey($workspaceId)->value('trial_started_at');

            return $started !== null ? Carbon::parse((string) $started, 'UTC') : $month;
        }
        $end = $this->trialEnd($workspaceId);

        return $end !== null && $end->greaterThan($month) ? $end : $month;
    }

    /**
     * When [$workspaceId]'s trial stopped counting as the trial: its end once past (`trial_ended_at`, the hourly run's
     * close, or `trial_ends_at` when that came first or the run hasn't closed it yet); for a plan bought while the trial
     * still runs by its dates, when that plan was switched on (its approved request's `started_at`). Null without a
     * trial, or when neither is known.
     */
    private function trialEnd(int $workspaceId): ?Carbon
    {
        $workspace = Workspace::query()->whereKey($workspaceId)->first(['id', 'trial_started_at', 'trial_ends_at', 'trial_ended_at']);
        if (! $workspace instanceof Workspace || $workspace->trial_started_at === null || $workspace->trial_ends_at === null) {
            return null;
        }
        $ends = $workspace->trial_ends_at;
        $end = $workspace->trial_ended_at !== null && $workspace->trial_ended_at->lessThan($ends) ? $workspace->trial_ended_at : $ends;
        if (! $end->isFuture()) {
            return $end->copy()->utc();
        }
        $switchedOn = UpgradeRequest::query()->where('workspace_id', $workspaceId)->where('kind', 'plan')->where('status', UpgradeRequest::APPROVED)
            ->where('started_at', '>=', $workspace->trial_started_at)->max('started_at');

        return $switchedOn !== null ? Carbon::parse((string) $switchedOn, 'UTC') : null;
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
