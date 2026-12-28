<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Models\Scopes\WorkspaceScope;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Assist\Http\SuggestionEngine;
use App\Services\SettingsRepository;
use App\Services\Workspaces\TestWorkspaces;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Live Assist's numbers for the admin panel (v1.9 L8), from the usage records and the sessions alone, never a word
 * of content: cost and calls per model and per plan, cost per assist-hour per mode, the share of input read from the
 * prompt cache, how the calls ended, and p50 / p95 of each latency stage the relay measures. Since V23-31 also per
 * route (the relay's `route`, or one read from an older row's kind): p50 / p90 of the first word (the relay's end of
 * turn to first token, and the apps' e2e_ms), daily too; cost per route per plan and per budget (live, practice, prep);
 * the counters (Go deeper with Best at 2.5, screen looks, Get ready), trial accounts apart; Get ready's failures and
 * its queue wait; refusals by category, errors by code, and the share of automatic upgrades thrown away. The prepared
 * answer and the opening make no model call and leave no usage row: their rows come from assist_suggestions (model
 * `prepared`), with the apps' e2e_ms.
 */
final class AssistStats
{
    /** The relay's latency stages (services/assist-relay/src/protocol.rs Latency), in the order they happen. */
    public const STAGES = [
        'end_of_turn_to_request_ms' => 'End of turn → request',
        'request_to_first_token_ms' => 'Request → first token',
        'end_of_turn_to_first_token_ms' => 'End of turn → first token',
        'relay_overhead_ms' => 'Relay overhead',
        'total_ms' => 'Whole suggestion',
    ];

    /** Kinds the person waits for on screen; the background calls (facts, summary) and the report are not timed. */
    public const TIMED_KINDS = ['suggestion', 'answer', 'help_now', 'regenerate', 'shorter', 'formal', 'detailed', 'humanize', 'deeper', 'simpler', 'translate', 'upgrade', 'practice_question', 'screen_help'];

    /** The relay's routes (PROTOCOL.md "Speed and cost per route") and the server's own, in the page's order. */
    public const ROUTES = [
        'answer' => 'Answer', 'shorter' => 'Shorter', 'go_deeper' => 'Go deeper', 'rewrite' => 'Other rewrites', 'upgrade' => 'Automatic upgrade',
        'screen' => 'Screen help', 'screen_go_deeper' => 'Screen help, Go deeper', 'opening' => 'Opening', 'prepared' => 'Prepared answer',
        'practice' => 'Practice', 'facts' => 'Facts', 'summary' => 'Summary', 'report' => 'Report', 'ask' => 'Ask', 'prep' => 'Get ready',
    ];

    /** The route of a row from before the relay sent one, from its kind. */
    public const KIND_ROUTES = [
        'suggestion' => 'answer', 'answer' => 'answer', 'help_now' => 'answer', 'regenerate' => 'answer', 'shorter' => 'shorter', 'deeper' => 'go_deeper',
        'formal' => 'rewrite', 'detailed' => 'rewrite', 'humanize' => 'rewrite', 'simpler' => 'rewrite', 'translate' => 'rewrite', 'upgrade' => 'upgrade',
        'screen_help' => 'screen', 'practice_question' => 'practice', 'practice_feedback' => 'practice', 'practice_english' => 'practice',
        'facts' => 'facts', 'summary' => 'summary', 'report' => 'report', 'ask' => 'ask', 'prep_read' => 'prep', 'prep_build' => 'prep', 'prep_update' => 'prep',
    ];

    /** The routes a person waits for on screen: their first word is timed. */
    public const TIMED_ROUTES = ['answer', 'shorter', 'go_deeper', 'rewrite', 'upgrade', 'screen', 'screen_go_deeper', 'opening', 'prepared', 'practice'];

    /** Routes shown with no model call (assist_suggestions, model `prepared`): kind => route. */
    public const SHOWN_ROUTES = ['opening' => 'opening', 'prepared' => 'prepared'];

    /**
     * Since V23-15: the super admins' own use (theirs has no limit, and with View as it is a test of a plan) is kept out
     * of every figure (the totals, per model, per mode and per route, the counters, Get ready and the latency), and
     * shows only in a row of its own per plan and a column of its own per route and plan.
     */
    public const SUPER_ADMIN = 'super_admin';

    /** The month's budgets a call is paid from. */
    public const BUDGETS = ['live' => 'Live calls', 'practice' => 'Practice', 'prep' => 'Get ready'];

    /** At most this many days of first-word times are shown day by day (the newest). */
    public const MAX_DAYS = 62;

    /** At most this many rows are read for the percentiles (the newest). */
    public const MAX_TIMED_ROWS = 50000;

    /** @param  int  $timedRows  the rows read for the percentiles, MAX_TIMED_ROWS but in tests */
    public function __construct(private readonly int $timedRows = self::MAX_TIMED_ROWS) {}

    /**
     * The numbers of [$from, $to).
     *
     * @return array<string, mixed>
     */
    public function between(Carbon $from, Carbon $to): array
    {
        // Everyone's use ($all), for the super admins' own row and column; every other figure leaves theirs out ($usage). Our own
        // test accounts are in neither (TestWorkspaces).
        $admins = User::query()->where('is_super_admin', true)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $all = fn () => TestWorkspaces::leaveOut(AssistUsage::query(), 'assist_usage.workspace_id')->where('occurred_at', '>=', $from->copy()->utc())->where('occurred_at', '<', $to->copy()->utc());
        $usage = fn () => $all()->when($admins !== [], fn (Builder $q) => $q->whereNotIn('assist_usage.user_id', $admins));
        $tokens = 'SUM(input_tokens) AS input, SUM(cached_tokens) AS cached, SUM(written_tokens) AS written, SUM(output_tokens) AS output, SUM(cost_usd) AS cost, COUNT(*) AS calls';

        $models = $usage()->selectRaw("model, provider, {$tokens}")->groupBy('model', 'provider')->toBase()->get()
            ->map(fn ($row): array => ['model' => (string) $row->model, 'provider' => (string) $row->provider, ...self::sums($row)])
            ->sortByDesc('cost_usd')->values()->all();

        // Assist time per plan and per mode: the sessions that started in the period, Practice apart from calls. The
        // super admins' in their own row (SUPER_ADMIN), and in no mode.
        $planSql = self::planSql($admins);
        $hours = [];
        TestWorkspaces::leaveOut(AssistSession::query()->withoutGlobalScopes()->withTrashed(), 'workspace_id')->where('started_at', '>=', $from->copy()->utc())->where('started_at', '<', $to->copy()->utc())
            ->select(['id', 'user_id', 'plan', 'mode', 'practice', 'started_at', 'ended_at', 'seconds_used'])
            ->each(function (AssistSession $s) use (&$hours, $admins): void {
                $admin = in_array((int) $s->user_id, $admins, true);
                $plan = $admin ? self::SUPER_ADMIN : ($s->plan ?? 'unknown');
                foreach (['plan' => $plan, 'mode' => $admin ? null : ($s->practice ? 'practice' : $s->mode)] as $by => $key) {
                    if ($key === null) {
                        continue;
                    }
                    $hours[$by][$key]['sessions'] = ($hours[$by][$key]['sessions'] ?? 0) + 1;
                    $hours[$by][$key]['seconds'] = ($hours[$by][$key]['seconds'] ?? 0) + $s->seconds();
                }
            });

        $plans = [];
        foreach ($all()->selectRaw("{$planSql} AS plan_key, {$tokens}")->groupBy('plan_key')->toBase()->get() as $row) {
            $plans[(string) $row->plan_key] = self::sums($row);
        }
        // By the sold plan (Business and Personal apart), with the Live Assist tier it gives (free, pro, ultra).
        $names = Plan::query()->pluck('name', 'key')->all();
        $byPlan = [];
        foreach (array_unique([...array_keys($plans), ...array_keys($hours['plan'] ?? [])]) as $plan) {
            $byPlan[] = self::perHour([
                'plan' => (string) $plan,
                'name' => match ($plan) {
                    'unknown' => 'Not recorded',
                    self::SUPER_ADMIN => 'Super admin (no limits, View as)',
                    default => (string) ($names[$plan] ?? $plan),
                },
                'tier' => in_array($plan, ['unknown', self::SUPER_ADMIN], true) ? null : AssistPlans::config((string) $plan)['claim'],
            ], $plans[$plan] ?? self::sums(null), $hours['plan'][$plan] ?? []);
        }
        usort($byPlan, fn (array $a, array $b): int => $b['cost_usd'] <=> $a['cost_usd']);

        // Cost per mode follows the session's mode (Practice apart), so it sits with that mode's hours.
        $modes = [];
        foreach ($usage()->join('assist_sessions', 'assist_sessions.id', '=', 'assist_usage.assist_session_id')
            ->selectRaw("CASE WHEN assist_sessions.practice THEN 'practice' ELSE assist_sessions.mode END AS session_mode, SUM(assist_usage.cost_usd) AS cost, COUNT(*) AS calls")
            ->groupBy('session_mode')->toBase()->get() as $row) {
            $modes[(string) $row->session_mode] = ['cost_usd' => round((float) $row->cost, 4), 'calls' => (int) $row->calls];
        }
        $byMode = [];
        foreach ([...array_keys((array) config('assist.modes', [])), 'practice'] as $mode) {
            if (isset($modes[$mode]) || isset($hours['mode'][$mode])) {
                $byMode[] = self::perHour(['mode' => $mode], ($modes[$mode] ?? []) + self::sums(null), $hours['mode'][$mode] ?? []);
            }
        }

        $outcomes = $usage()->whereIn('kind', self::TIMED_KINDS)->selectRaw("COALESCE(outcome, 'unknown') AS outcome, COUNT(*) AS calls")->groupBy('outcome')->pluck('calls', 'outcome')
            ->map(fn ($n): int => (int) $n)->sortDesc()->all();
        $timed = array_sum($outcomes);

        $totals = self::sums($usage()->selectRaw($tokens)->toBase()->first());
        $sold = array_diff_key($hours['plan'] ?? [], [self::SUPER_ADMIN => true]);

        return [
            'totals' => $totals + [
                'sessions' => (int) array_sum(array_column($sold, 'sessions')),
                'hours' => round(array_sum(array_column($sold, 'seconds')) / 3600, 2),
            ],
            'models' => $models,
            'plans' => $byPlan,
            'modes' => $byMode,
            'outcomes' => $outcomes,
            'error_share' => $timed > 0 ? round(($outcomes['error'] ?? 0) * 100 / $timed, 1) : null,
            'latency' => $this->latency($usage()),
            ...$this->routes($usage, $all, $from, $to, $planSql, $admins),
        ];
    }

    /** SQL: a usage row's route, the relay's or one read from its kind. */
    public static function routeSql(): string
    {
        $cases = implode(' ', array_map(fn (string $kind, string $route): string => "WHEN '{$kind}' THEN '{$route}'", array_keys(self::KIND_ROUTES), self::KIND_ROUTES));

        return "COALESCE(assist_usage.route, CASE assist_usage.kind {$cases} ELSE assist_usage.kind END)";
    }

    /**
     * The plan a usage row is counted under: its own, `unknown` without one, SUPER_ADMIN for [$admins]' (user ids,
     * integers only, so they sit in the SQL as numbers).
     *
     * @param  list<int>  $admins
     */
    private static function planSql(array $admins): string
    {
        $plan = "COALESCE(plan, 'unknown')";

        return $admins === [] ? $plan : 'CASE WHEN user_id IN ('.implode(', ', array_map('intval', $admins)).") THEN '".self::SUPER_ADMIN."' ELSE {$plan} END";
    }

    /**
     * Speed, cost and counters per route (V23-31), [$usage] without the super admins' ([$admins]); [$all] with them,
     * for their own column per route and plan.
     *
     * @param  callable(): Builder<AssistUsage>  $usage
     * @param  callable(): Builder<AssistUsage>  $all
     * @param  list<int>  $admins
     * @return array<string, mixed>
     */
    private function routes(callable $usage, callable $all, Carbon $from, Carbon $to, string $planSql, array $admins): array
    {
        $route = self::routeSql();
        $order = array_flip(array_keys(self::ROUTES));
        $sort = fn (array $byRoute): array => collect($byRoute)->sortBy(fn (mixed $v, string $k): int => $order[$k] ?? 99)->all();

        // Calls and cost per route, and per route and plan.
        $routes = [];
        $routePlans = [];
        foreach ($all()->selectRaw("{$route} AS r, {$planSql} AS p, COUNT(*) AS calls, SUM(cost_usd) AS cost")->groupBy('r', 'p')->toBase()->get() as $row) {
            $r = (string) $row->r;
            if (isset(self::SHOWN_ROUTES[$r])) {
                continue;
            }
            $routePlans[$r][(string) $row->p] = round((float) $row->cost, 4);
            if ((string) $row->p === self::SUPER_ADMIN) {
                continue;
            }
            $routes[$r]['calls'] = ($routes[$r]['calls'] ?? 0) + (int) $row->calls;
            $routes[$r]['cost'] = ($routes[$r]['cost'] ?? 0.0) + (float) $row->cost;
        }
        foreach ($routePlans as $r => $plans) {
            ksort($plans);
            $routePlans[$r] = $plans;
        }

        // First word: the relay's end of turn to first token, and the apps' e2e_ms (assist_suggestions), the newest rows,
        // read one by one. Past $timedRows the oldest day read may be incomplete (`timed_cut`), and earlier days are out.
        $zone = app(SettingsRepository::class)->displayTimezone();
        $day = fn (mixed $at): string => Carbon::parse((string) $at, 'UTC')->setTimezone($zone)->toDateString();
        $relay = [];
        $screen = [];
        $daily = [];
        $dailyScreen = [];
        $read = 0;
        $oldest = null;
        $timed = array_values(array_diff(self::TIMED_ROUTES, array_keys(self::SHOWN_ROUTES)));
        $rows = $usage()->leftJoin('assist_suggestions', function ($join): void {
            $join->on('assist_suggestions.suggestion_id', '=', 'assist_usage.suggestion_id')->on('assist_suggestions.assist_session_id', '=', 'assist_usage.assist_session_id');
        })->whereRaw("{$route} IN ('".implode("','", $timed)."')")
            ->orderByDesc('assist_usage.occurred_at')->limit($this->timedRows)
            ->selectRaw("{$route} AS r, assist_usage.latency AS latency, assist_usage.occurred_at AS occurred_at, assist_suggestions.e2e_ms AS e2e")
            ->toBase()->cursor();
        foreach ($rows as $row) {
            $read++;
            $date = $day($row->occurred_at);
            $oldest = $date;
            $latency = is_string($row->latency) ? json_decode($row->latency, true) : null;
            $ms = is_array($latency) ? ($latency['end_of_turn_to_first_token_ms'] ?? null) : null;
            if (is_numeric($ms) && $ms >= 0) {
                $relay[$row->r][] = (float) $ms;
                $daily[$date][$row->r][] = (float) $ms;
            }
            if (is_numeric($row->e2e) && $row->e2e >= 0) {
                $screen[$row->r][] = (float) $row->e2e;
                $dailyScreen[$date][] = (float) $row->e2e;
            }
        }
        // The prepared answers and the openings shown in the period: all counted, the newest timed on screen only. On
        // shown_at itself, which every stored suggestion has, so the (model, kind, shown_at) index serves it.
        $tests = TestWorkspaces::ids();
        $shown = fn () => AssistSuggestion::query()->where('model', SuggestionEngine::PREPARED)->whereIn('kind', array_keys(self::SHOWN_ROUTES))
            ->where('shown_at', '>=', $from->copy()->utc())->where('shown_at', '<', $to->copy()->utc())
            ->when($admins !== [], fn (Builder $q) => $q->whereNotIn('assist_session_id',
                AssistSession::query()->withoutGlobalScopes()->withTrashed()->whereIn('user_id', $admins)->select('id')))
            ->when($tests !== [], fn (Builder $q) => $q->whereNotIn('assist_session_id',
                AssistSession::query()->withoutGlobalScopes()->withTrashed()->whereIn('workspace_id', $tests)->select('id')));
        foreach ($shown()->toBase()->selectRaw('kind, COUNT(*) AS calls')->groupBy('kind')->get() as $row) {
            $routes[self::SHOWN_ROUTES[(string) $row->kind]] = ['calls' => (int) $row->calls, 'cost' => 0.0];
        }
        $cuts = $read >= $this->timedRows ? [$oldest] : [];
        $read = 0;
        $rows = $shown()->whereNotNull('e2e_ms')->orderByDesc('shown_at')->limit($this->timedRows)
            ->toBase()->selectRaw('kind, e2e_ms, shown_at AS at')->cursor();
        foreach ($rows as $row) {
            $read++;
            $date = $day($row->at);
            $oldest = $date;
            if ($row->e2e_ms >= 0) {
                $screen[self::SHOWN_ROUTES[(string) $row->kind]][] = (float) $row->e2e_ms;
                $dailyScreen[$date][] = (float) $row->e2e_ms;
            }
        }
        if ($read >= $this->timedRows) {
            $cuts[] = $oldest;
        }
        $byRoute = [];
        foreach ($routes as $r => $sum) {
            $byRoute[$r] = [
                'route' => $r, 'calls' => $sum['calls'], 'cost_usd' => round($sum['cost'], 4),
                'first_word' => self::quantiles($relay[$r] ?? []), 'on_screen' => self::quantiles($screen[$r] ?? []),
            ];
        }
        // The newest of the days each read stopped at: from it back, the times may be incomplete, and the days before it
        // are left out of both day lists (one read may still have reached them, the other not).
        $cut = $cuts === [] ? null : max($cuts);
        if ($cut !== null) {
            $kept = fn (string $date): bool => $date >= $cut;
            $daily = array_filter($daily, $kept, ARRAY_FILTER_USE_KEY);
            $dailyScreen = array_filter($dailyScreen, $kept, ARRAY_FILTER_USE_KEY);
        }
        $daily += array_fill_keys(array_keys($dailyScreen), []);
        ksort($daily);
        $daily = array_slice($daily, -self::MAX_DAYS, null, true);
        $dailyScreen = array_map(fn (array $list): array => self::quantiles($list), array_intersect_key($dailyScreen, $daily));
        $daily = array_map(fn (array $days): array => $sort(array_map(fn (array $list): array => self::quantiles($list), $days)), $daily);

        return [
            'routes' => array_values($sort($byRoute)),
            'daily' => $daily,
            'daily_on_screen' => $dailyScreen,
            'timed_cut' => $cut,
            'route_plans' => $sort($routePlans),
            'budgets' => $this->budgets($usage, $from, $to),
            'counts' => $this->counts($usage, $route),
            'prep' => $this->prep($usage, $from, $to, $admins),
            'refusals' => self::tally($usage()->whereNotNull('refusal'), 'refusal'),
            'errors' => self::tally($usage()->whereNotNull('error'), 'error'),
            'upgrades' => $this->upgrades($usage, $route),
        ];
    }

    /**
     * Cost per budget: a live call's, a Practice session's (with the speech its answers were heard with, from the usage
     * ledger, PracticeSpeech), and Get ready's (no session).
     *
     * @param  callable(): Builder<AssistUsage>  $usage
     * @return array{live: float, practice: float, prep: float}
     */
    private function budgets(callable $usage, Carbon $from, Carbon $to): array
    {
        $out = ['live' => 0.0, 'practice' => 0.0, 'prep' => 0.0];
        $rows = $usage()->leftJoin('assist_sessions', 'assist_sessions.id', '=', 'assist_usage.assist_session_id')
            ->selectRaw("CASE WHEN assist_usage.assist_session_id IS NULL THEN 'prep' WHEN assist_sessions.practice THEN 'practice' ELSE 'live' END AS budget, SUM(assist_usage.cost_usd) AS cost")
            ->groupBy('budget')->toBase()->get();
        foreach ($rows as $row) {
            $out[(string) $row->budget] = round((float) $row->cost, 4);
        }
        $speech = (float) TestWorkspaces::leaveOut(UsageLedgerEntry::query()->withoutGlobalScopes(), 'workspace_id')->where('use_case', PracticeSpeech::USE_CASE)->where('billable', true)
            ->where('occurred_at', '>=', $from->copy()->utc())->where('occurred_at', '<', $to->copy()->utc())->sum('cost_usd');
        $out['practice'] = round($out['practice'] + $speech, 4);

        return $out;
    }

    /**
     * Go deeper (the units every record carries, the card's and screen help's: 1, or 2.5 on Best; an older relay's
     * shown answer, with no route, 2.5 on Go deeper's Best model as config/assist.php names it, else 1: its mode is the
     * session's, never a tier), screen looks (answered) and Get ready (a build on the Best tier 2.5, the tier PrepUsage
     * keeps as the mode), each with the part used on a free trial.
     *
     * @param  callable(): Builder<AssistUsage>  $usage
     * @return array<string, array{all: float, trial: float}>
     */
    private function counts(callable $usage, string $route): array
    {
        $best = "assist_usage.mode = 'best'";
        $bestModel = 'assist_usage.model = '.DB::escape(AssistRoutes::model('deeper', 'best'));
        $looks = "'".implode("','", AssistPlans::SCREEN_LOOK_OUTCOMES)."'";
        $units = [
            'go_deeper' => 'CASE WHEN assist_usage.deeper_units IS NOT NULL THEN assist_usage.deeper_units'
                ." WHEN assist_usage.route IS NULL AND {$route} = 'go_deeper' AND assist_usage.outcome IN ('done', 'partial') THEN (CASE WHEN {$bestModel} THEN 2.5 ELSE 1 END) ELSE 0 END",
            'screen_looks' => "CASE WHEN assist_usage.trigger = '".AssistPlans::SCREEN_LOOK."' AND assist_usage.outcome IN ({$looks}) THEN 1 ELSE 0 END",
            'get_ready' => "CASE WHEN assist_usage.kind = 'prep_build' AND COALESCE(assist_usage.outcome, 'done') <> 'error' THEN (CASE WHEN {$best} THEN 2.5 ELSE 1 END) ELSE 0 END",
        ];
        // On a free trial: the workspace's trial ran when the call was made, up to the earlier of its end and its planned end.
        $ended = 'CASE WHEN workspaces.trial_ended_at IS NOT NULL AND (workspaces.trial_ends_at IS NULL OR workspaces.trial_ended_at < workspaces.trial_ends_at)'
            .' THEN workspaces.trial_ended_at ELSE workspaces.trial_ends_at END';
        $trial = 'workspaces.trial_started_at IS NOT NULL AND assist_usage.occurred_at >= workspaces.trial_started_at'
            ." AND assist_usage.occurred_at < {$ended}";
        $select = [];
        foreach ($units as $key => $sql) {
            $select[] = "SUM({$sql}) AS {$key}_all, SUM(CASE WHEN {$trial} THEN {$sql} ELSE 0 END) AS {$key}_trial";
        }
        $row = $usage()->leftJoin('workspaces', 'workspaces.id', '=', 'assist_usage.workspace_id')->selectRaw(implode(', ', $select))->toBase()->first();
        $out = [];
        foreach (array_keys($units) as $key) {
            $out[$key] = ['all' => round((float) ($row->{$key.'_all'} ?? 0), 1), 'trial' => round((float) ($row->{$key.'_trial'} ?? 0), 1)];
        }

        return $out;
    }

    /**
     * Get ready: its builds, the model calls that failed, the preps that stand failed by reason (changed in the
     * period), and p50 / p90 of the wait on the assist-prep queue.
     *
     * @param  callable(): Builder<AssistUsage>  $usage
     * @param  list<int>  $admins  the super admins, whose preps are left out too
     * @return array{builds: int, failed_calls: int, failures: array<string, int>, queue: array{p50: float|null, p90: float|null, n: int}}
     */
    private function prep(callable $usage, Carbon $from, Carbon $to, array $admins): array
    {
        $waits = [];
        $usage()->whereIn('kind', ['prep_build', 'prep_update'])->whereNotNull('latency')->orderByDesc('occurred_at')->limit($this->timedRows)
            ->select(['latency'])->each(function (AssistUsage $row) use (&$waits): void {
                $ms = $row->latency['queue_ms'] ?? null;
                if (is_numeric($ms) && $ms >= 0) {
                    $waits[] = (float) $ms;
                }
            });

        return [
            'builds' => $usage()->where('kind', 'prep_build')->count(),
            'failed_calls' => $usage()->whereIn('kind', ['prep_build', 'prep_update'])->where('outcome', 'error')->count(),
            // Every workspace's (the scope is the person's own); a prep deleted since is not counted.
            'failures' => self::tally(TestWorkspaces::leaveOut(AssistPrep::query()->withoutGlobalScope(WorkspaceScope::class), 'workspace_id')->where('prep_status', 'failed')->whereNotNull('prep_error')
                ->where('updated_at', '>=', $from->copy()->utc())->where('updated_at', '<', $to->copy()->utc())
                ->when($admins !== [], fn (Builder $q) => $q->whereNotIn('user_id', $admins)), 'prep_error'),
            'queue' => self::quantiles($waits),
        ];
    }

    /**
     * The automatic upgrades, and the share thrown away (outcome `discarded`).
     *
     * @param  callable(): Builder<AssistUsage>  $usage
     * @return array{all: int, discarded: int, percent: float|null}
     */
    private function upgrades(callable $usage, string $route): array
    {
        $row = $usage()->whereRaw("{$route} = 'upgrade'")->selectRaw("COUNT(*) AS n, SUM(CASE WHEN outcome = 'discarded' THEN 1 ELSE 0 END) AS discarded")->toBase()->first();
        $all = (int) ($row->n ?? 0);
        $discarded = (int) ($row->discarded ?? 0);

        return ['all' => $all, 'discarded' => $discarded, 'percent' => $all > 0 ? round($discarded * 100 / $all, 1) : null];
    }

    /**
     * How many rows hold each value of [$column], the most first (then by name).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return array<string, int>
     */
    private static function tally(Builder $query, string $column): array
    {
        $counts = $query->toBase()->selectRaw("{$column} AS v, COUNT(*) AS n")->groupBy($column)->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->v => (int) $row->n])->all();
        uksort($counts, fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return $counts;
    }

    /**
     * Nearest-rank p50 and p90 of [$values].
     *
     * @param  list<float>  $values
     * @return array{p50: float|null, p90: float|null, n: int}
     */
    public static function quantiles(array $values): array
    {
        if ($values === []) {
            return ['p50' => null, 'p90' => null, 'n' => 0];
        }
        sort($values);
        $at = fn (int $p): float => round($values[max(0, (int) ceil($p / 100 * count($values)) - 1)], 1);

        return ['p50' => $at(50), 'p90' => $at(90), 'n' => count($values)];
    }

    /**
     * p50 and p95 of each stage, overall and per model, for the calls a person waits for.
     *
     * @param  Builder<AssistUsage>  $usage
     * @return array{all: array<string, array{p50: float|null, p95: float|null, n: int}>, models: array<string, array<string, array{p50: float|null, p95: float|null, n: int}>>, rows: int}
     */
    private function latency($usage): array
    {
        $values = ['all' => [], 'models' => []];
        $rows = 0;
        $usage->whereIn('kind', self::TIMED_KINDS)->whereNotNull('latency')->orderByDesc('occurred_at')->limit($this->timedRows)
            ->select(['model', 'latency'])->each(function (AssistUsage $row) use (&$values, &$rows): void {
                $rows++;
                foreach (array_keys(self::STAGES) as $stage) {
                    $ms = $row->latency[$stage] ?? null;
                    if (is_numeric($ms) && $ms >= 0) {
                        $values['all'][$stage][] = (float) $ms;
                        $values['models'][$row->model][$stage][] = (float) $ms;
                    }
                }
            });
        $summary = fn (array $byStage): array => array_map(fn (array $list): array => self::percentiles($list), array_intersect_key($byStage + array_fill_keys(array_keys(self::STAGES), []), self::STAGES));

        return [
            'all' => $summary($values['all']),
            'models' => array_map($summary, $values['models']),
            'rows' => $rows,
        ];
    }

    /**
     * Nearest-rank p50 and p95 of [$values].
     *
     * @param  list<float>  $values
     * @return array{p50: float|null, p95: float|null, n: int}
     */
    public static function percentiles(array $values): array
    {
        if ($values === []) {
            return ['p50' => null, 'p95' => null, 'n' => 0];
        }
        sort($values);
        $at = fn (int $p): float => round($values[max(0, (int) ceil($p / 100 * count($values)) - 1)], 1);

        return ['p50' => $at(50), 'p95' => $at(95), 'n' => count($values)];
    }

    /** @return array{calls: int, input_tokens: int, cached_tokens: int, written_tokens: int, output_tokens: int, cost_usd: float, cache_hit_percent: float|null} */
    private static function sums(?object $row): array
    {
        $input = (int) ($row->input ?? 0);
        $cached = (int) ($row->cached ?? 0);
        $written = (int) ($row->written ?? 0);
        $all = $input + $cached + $written;

        return [
            'calls' => (int) ($row->calls ?? 0),
            'input_tokens' => $input, 'cached_tokens' => $cached, 'written_tokens' => $written, 'output_tokens' => (int) ($row->output ?? 0),
            'cost_usd' => round((float) ($row->cost ?? 0), 4),
            // The share of the input read from the prompt cache (the relay's target: 80% after the third suggestion).
            'cache_hit_percent' => $all > 0 ? round($cached * 100 / $all, 1) : null,
        ];
    }

    /**
     * @param  array<string, string|null>  $key
     * @param  array<string, mixed>  $cost
     * @param  array{sessions?: int, seconds?: int}  $time
     * @return array<string, mixed>
     */
    private static function perHour(array $key, array $cost, array $time): array
    {
        $hours = ($time['seconds'] ?? 0) / 3600;

        return $key + [
            'sessions' => $time['sessions'] ?? 0,
            'hours' => round($hours, 2),
            'calls' => (int) ($cost['calls'] ?? 0),
            'cost_usd' => round((float) ($cost['cost_usd'] ?? 0), 4),
            'cost_per_hour_usd' => $hours > 0 ? round((float) ($cost['cost_usd'] ?? 0) / $hours, 4) : null,
            'cache_hit_percent' => $cost['cache_hit_percent'] ?? null,
        ];
    }
}
