<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\LiveAssistStats;
use App\Jobs\BuildAssistPrepJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Models\StaffRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\AssistStats;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Live Assist's numbers for the super admin (v1.9 L8): cost per model and per sold plan, cost per hour by mode, the
 * cache's share, how suggestions ended and p50 / p95 latency, from the usage records alone.
 */

beforeEach(function () {
    assistRelaySetUp();
    Carbon::setTestNow('2026-11-20 12:00:00');
});

/** A session on [$plan] of [$seconds], with one usage row per [$rows] entry. */
function statsSession(string $plan, string $mode, bool $practice, int $seconds, array $rows): AssistSession
{
    $device = assistPerson($plan);
    $session = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'mode' => $mode,
        'plan' => $plan, 'practice' => $practice, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subHours(2), 'ended_at' => now()->subHour(), 'seconds_used' => $seconds]);
    foreach ($rows as $i => $row) {
        AssistUsage::query()->create([
            'assist_session_id' => $session->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'plan' => $plan,
            'suggestion_id' => $session->id.'-'.$i, 'provider' => 'anthropic', 'mode' => $mode, 'occurred_at' => now()->subHour(),
            'model' => 'claude-haiku-5-5', 'kind' => 'answer', 'outcome' => 'done', 'input_tokens' => 0, 'cached_tokens' => 0, 'written_tokens' => 0, 'output_tokens' => 0,
            ...$row,
        ]);
    }

    return $session;
}

it('counts cost per model and per sold plan, Business apart from Personal, each with its tier', function () {
    statsSession('business', 'deep', false, 3600, [['model' => 'claude-sonnet-5-5', 'cost_usd' => 0.30, 'input_tokens' => 200, 'cached_tokens' => 800]]);
    statsSession('personal', 'max', false, 1800, [['model' => 'claude-opus-5-5', 'cost_usd' => 0.50, 'input_tokens' => 1000]]);
    statsSession('pro', 'fast', false, 7200, [['cost_usd' => 0.02, 'input_tokens' => 100, 'cached_tokens' => 300], ['cost_usd' => 0.02, 'input_tokens' => 100, 'cached_tokens' => 300, 'outcome' => 'error']]);
    statsSession('free', 'fast', true, 900, [['cost_usd' => 0.01, 'input_tokens' => 400, 'kind' => 'practice_question']]);
    // Outside the period: left out.
    AssistUsage::query()->update(['occurred_at' => now()->subHour()]);
    statsSession('pro', 'fast', false, 600, [['cost_usd' => 9.99]])->forceFill(['started_at' => now()->subMonths(2)])->save();
    AssistUsage::query()->where('cost_usd', 9.99)->update(['occurred_at' => now()->subMonths(2)]);

    $stats = app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay());

    $plans = collect($stats['plans'])->keyBy('plan');
    expect($plans->keys()->sort()->values()->all())->toBe(['business', 'free', 'personal', 'pro'])
        ->and($plans['business'])->toMatchArray(['tier' => 'ultra', 'sessions' => 1, 'hours' => 1.0, 'cost_usd' => 0.3, 'cost_per_hour_usd' => 0.3, 'cache_hit_percent' => 80.0])
        ->and($plans['personal'])->toMatchArray(['tier' => 'ultra', 'hours' => 0.5, 'cost_usd' => 0.5, 'cost_per_hour_usd' => 1.0])
        ->and($plans['pro'])->toMatchArray(['tier' => 'pro', 'calls' => 2, 'cost_usd' => 0.04, 'cost_per_hour_usd' => 0.02, 'cache_hit_percent' => 75.0])
        ->and($plans['free']['tier'])->toBe('free');
    $models = collect($stats['models'])->keyBy('model');
    expect($models['claude-haiku-5-5'])->toMatchArray(['calls' => 3, 'cost_usd' => 0.05, 'input_tokens' => 600, 'cached_tokens' => 600, 'cache_hit_percent' => 50.0])
        ->and($stats['totals'])->toMatchArray(['calls' => 5, 'cost_usd' => 0.85, 'sessions' => 4, 'hours' => 3.75]);
    // Cost per hour by mode, Practice apart.
    $modes = collect($stats['modes'])->keyBy('mode');
    expect($modes->keys()->all())->toBe(['fast', 'deep', 'max', 'practice'])
        ->and($modes['fast'])->toMatchArray(['hours' => 2.0, 'cost_usd' => 0.04, 'cost_per_hour_usd' => 0.02])
        ->and($modes['practice'])->toMatchArray(['hours' => 0.25, 'cost_usd' => 0.01, 'cost_per_hour_usd' => 0.04]);
    expect($stats['outcomes'])->toBe(['done' => 4, 'error' => 1])->and($stats['error_share'])->toBe(20.0);
});

it('keeps the super admins\' own use, View as too, out of every figure but a row and a column of its own (V23-15)', function () {
    $lat = ['end_of_turn_to_first_token_ms' => 400, 'total_ms' => 900];
    statsSession('pro', 'fast', false, 3600, [['route' => 'answer', 'cost_usd' => 0.10, 'latency' => $lat],
        ['route' => 'go_deeper', 'kind' => 'deeper', 'model' => 'claude-sonnet-5-5', 'deeper_units' => 1, 'cost_usd' => 0.02]]);
    // A super admin viewing it as Pro: their session and calls say pro, as they ran.
    $admin = statsSession('pro', 'deep', false, 1800, [
        ['route' => 'answer', 'cost_usd' => 0.70, 'model' => 'claude-opus-5-5', 'latency' => ['end_of_turn_to_first_token_ms' => 9000, 'total_ms' => 20000]],
        ['route' => 'go_deeper', 'kind' => 'deeper', 'model' => 'claude-opus-5-5', 'deeper_units' => 2.5, 'cost_usd' => 0.05, 'outcome' => 'error', 'error' => 'provider_error'],
        ['route' => 'screen', 'kind' => 'screen_help', 'trigger' => 'screen_look', 'cost_usd' => 0.01],
    ]);
    User::query()->whereKey($admin->user_id)->update(['is_super_admin' => true]);
    AssistSuggestion::query()->create(['assist_session_id' => $admin->id, 'suggestion_id' => 'admin-opening', 'kind' => 'opening', 'model' => 'prepared',
        'shown_at' => now()->subHour(), 'e2e_ms' => 5000]);

    $stats = app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay());

    // Their own row per plan, and their own column per route and plan.
    $plans = collect($stats['plans'])->keyBy('plan');
    expect($plans->keys()->sort()->values()->all())->toBe(['pro', AssistStats::SUPER_ADMIN])
        ->and($plans['pro'])->toMatchArray(['calls' => 2, 'cost_usd' => 0.12, 'sessions' => 1, 'hours' => 1.0])
        ->and($plans[AssistStats::SUPER_ADMIN])->toMatchArray(['name' => 'Super admin (no limits, View as)', 'tier' => null, 'calls' => 3, 'cost_usd' => 0.76, 'sessions' => 1, 'hours' => 0.5])
        ->and($stats['route_plans']['answer'])->toBe(['pro' => 0.1, AssistStats::SUPER_ADMIN => 0.7]);
    // Nowhere else: the totals, per model, per mode, per route, the outcomes and errors, the counters and the latency.
    $routes = collect($stats['routes'])->keyBy('route');
    expect($stats['totals'])->toMatchArray(['calls' => 2, 'cost_usd' => 0.12, 'sessions' => 1, 'hours' => 1.0])
        ->and(collect($stats['models'])->pluck('model')->sort()->values()->all())->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5'])
        ->and(collect($stats['modes'])->pluck('mode')->all())->toBe(['fast'])
        ->and($routes->keys()->sort()->values()->all())->toBe(['answer', 'go_deeper'])
        ->and($routes['answer'])->toMatchArray(['calls' => 1, 'cost_usd' => 0.1])
        ->and($routes['answer']['first_word'])->toBe(['p50' => 400.0, 'p90' => 400.0, 'n' => 1])
        ->and($stats['outcomes'])->toBe(['done' => 2])->and($stats['errors'])->toBe([])
        ->and($stats['counts']['go_deeper']['all'])->toBe(1.0)->and($stats['counts']['screen_looks']['all'])->toBe(0.0)
        ->and($stats['budgets']['live'])->toBe(0.12)
        ->and($stats['latency']['all']['total_ms'])->toBe(['p50' => 900.0, 'p95' => 900.0, 'n' => 1])
        ->and($stats['latency']['models'])->not->toHaveKey('claude-opus-5-5');
});

it('gives p50 and p95 of each latency stage, overall and per model, for the suggestions a person waits for', function () {
    $rows = [];
    foreach (range(1, 20) as $n) {
        $rows[] = ['latency' => ['end_of_turn_to_request_ms' => $n, 'request_to_first_token_ms' => 100 * $n, 'end_of_turn_to_first_token_ms' => 100 * $n + $n,
            'relay_overhead_ms' => $n / 2, 'total_ms' => 1000 * $n], 'cost_usd' => 0.001];
    }
    // The background calls and the report are not timed; a stage the relay could not measure is left out.
    $rows[] = ['kind' => 'facts', 'latency' => ['total_ms' => 999999], 'cost_usd' => 0.001];
    $rows[] = ['kind' => 'report', 'latency' => ['total_ms' => 999999], 'cost_usd' => 0.001];
    $rows[] = ['latency' => ['end_of_turn_to_request_ms' => 5, 'request_to_first_token_ms' => null, 'total_ms' => 'x'], 'cost_usd' => 0.001];
    statsSession('pro', 'fast', false, 600, $rows);

    $latency = app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay())['latency'];

    expect($latency['rows'])->toBe(21)
        ->and($latency['all']['total_ms'])->toBe(['p50' => 10000.0, 'p95' => 19000.0, 'n' => 20])
        ->and($latency['all']['request_to_first_token_ms'])->toBe(['p50' => 1000.0, 'p95' => 1900.0, 'n' => 20])
        ->and($latency['all']['end_of_turn_to_request_ms']['n'])->toBe(21)
        ->and($latency['all']['relay_overhead_ms'])->toBe(['p50' => 5.0, 'p95' => 9.5, 'n' => 20])
        ->and($latency['models']['claude-haiku-5-5']['end_of_turn_to_first_token_ms']['p95'])->toBe(1919.0);
    expect(AssistStats::percentiles([]))->toBe(['p50' => null, 'p95' => null, 'n' => 0])
        ->and(AssistStats::percentiles([3.0]))->toBe(['p50' => 3.0, 'p95' => 3.0, 'n' => 1]);
});

it('keeps the sold plan on a session and on every model call of it, even after the plan changes', function () {
    $device = assistPerson('business');
    $id = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'max'])->assertCreated()->json('session.id');
    expect(AssistSession::query()->withoutGlobalScopes()->find($id)->plan)->toBe('business');
    Workspace::query()->whereKey($device->workspace_id)->update(['plan_id' => Plan::query()->where('key', 'pro')->value('id')]);

    $body = (string) json_encode(['suggestion_id' => 'sg-1', 'session_id' => $id, 'model' => 'claude-opus-5-5', 'provider' => 'anthropic', 'mode' => 'max',
        'kind' => 'answer', 'tokens' => ['input' => 1, 'cached' => 0, 'written' => 0, 'output' => 1], 'cost_usd' => 0.01]);
    $this->call('POST', '/api/internal/assist/usage', [], [], [], $this->transformHeadersToServerVars(relayHeaders('POST', '/api/internal/assist/usage', $body)), $body)->assertOk();

    expect(AssistUsage::query()->sole()->plan)->toBe('business');
});

it('is the super admin\'s only, and shows numbers, never a word anyone said', function () {
    $session = statsSession('pro', 'fast', false, 3600, [['cost_usd' => 0.12, 'latency' => ['total_ms' => 1200, 'end_of_turn_to_first_token_ms' => 800]]]);
    AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'o-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 1, 'text' => 'SECRET-WORDS-SAID']);
    Filament::setCurrentPanel('admin');

    $this->actingAs(Fx::user(), 'web');
    $this->get(LiveAssistStats::getUrl(panel: 'admin'))->assertForbidden();
    // Staff, even the Admin role, see the other usage pages but not this one.
    $staff = Fx::user();
    $staff->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'admin')->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
    $this->actingAs($staff->fresh(), 'web');
    Livewire::test(LiveAssistStats::class)->assertForbidden();

    $this->actingAs(Fx::superAdmin(), 'web');
    Livewire::test(LiveAssistStats::class)->assertOk()->assertSee('$0.1200')->assertSee('Cache hits')->assertSee('1,200 ms')->assertSee('Pro')
        ->assertDontSee('SECRET-WORDS-SAID')
        ->set('filters.preset', 'last_month')->assertSee('No Call Assistant in this period.');
});

describe('speed and cost per route (V23-31)', function () {
    /** Posts one usage record as the relay signs it. */
    function statsUsage(object $test, array $body): TestResponse
    {
        $raw = (string) json_encode($body);

        return (fn () => $this->call('POST', '/api/internal/assist/usage', [], [], [], $this->transformHeadersToServerVars(relayHeaders('POST', '/api/internal/assist/usage', $raw)), $raw))->call($test);
    }

    it('stores the apps\' e2e_ms and render_ms from the shown action, and never changes what the person did with it', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop'])->assertCreated()->json('session.id');

        $api->postJson("/api/assist/sessions/{$id}/suggestions/sg-1/action", ['action' => 'shown', 'render_ms' => 412, 'e2e_ms' => 1480])->assertNoContent();
        $row = AssistSuggestion::query()->where('suggestion_id', 'sg-1')->sole();
        expect($row->only(['render_ms', 'e2e_ms', 'action']))->toBe(['render_ms' => 412, 'e2e_ms' => 1480, 'action' => null]);

        // Used, then shown again (a window opened later): the action stays, the first timings stay.
        $api->postJson("/api/assist/sessions/{$id}/suggestions/sg-1/action", ['action' => 'used'])->assertNoContent();
        $api->postJson("/api/assist/sessions/{$id}/suggestions/sg-1/action", ['action' => 'shown', 'render_ms' => 9000, 'e2e_ms' => 9000])->assertNoContent();
        expect($row->fresh()->only(['render_ms', 'e2e_ms', 'action']))->toBe(['render_ms' => 412, 'e2e_ms' => 1480, 'action' => 'used']);

        // An app from before e2e_ms; numbers out of range are refused; someone else's session is a 404.
        $api->postJson("/api/assist/sessions/{$id}/suggestions/sg-2/action", ['action' => 'shown', 'render_ms' => 300])->assertNoContent();
        expect(AssistSuggestion::query()->where('suggestion_id', 'sg-2')->sole()->e2e_ms)->toBeNull();
        $api->postJson("/api/assist/sessions/{$id}/suggestions/sg-3/action", ['action' => 'shown', 'e2e_ms' => -1])->assertStatus(422);
        $api->postJson("/api/assist/sessions/{$id}/suggestions/sg-3/action", ['action' => 'shown', 'e2e_ms' => 700000])->assertStatus(422);
        $this->api(Fx::token(assistPerson('pro')))->postJson("/api/assist/sessions/{$id}/suggestions/sg-1/action", ['action' => 'shown', 'e2e_ms' => 1])->assertNotFound();
    });

    it('stores the relay\'s route, error, refusal and Go deeper units on a usage record', function () {
        $device = assistPerson('pro');
        $id = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop'])->assertCreated()->json('session.id');
        $base = ['session_id' => $id, 'model' => 'claude-opus-5-5', 'provider' => 'anthropic', 'mode' => 'fast', 'kind' => 'deeper',
            'tokens' => ['input' => 1, 'cached' => 0, 'written' => 0, 'output' => 1], 'cost_usd' => 0.01];

        statsUsage($this, [...$base, 'suggestion_id' => 'u-1', 'route' => 'go_deeper', 'deeper_units' => 2.5, 'refusal' => 'Cyber', 'error' => 'model_unavailable'])->assertOk();
        expect(AssistUsage::query()->sole()->only(['route', 'deeper_units', 'refusal', 'error']))
            ->toBe(['route' => 'go_deeper', 'deeper_units' => 2.5, 'refusal' => 'cyber', 'error' => 'model_unavailable']);
        // Codes only: anything else is left out, and the record (its cost) still counts; a relay that sends none records too.
        statsUsage($this, [...$base, 'suggestion_id' => 'u-2', 'route' => 'Go Deeper!', 'refusal' => str_repeat('a', 33), 'deeper_units' => 'many'])->assertOk()->assertJsonPath('stored', true);
        expect(AssistUsage::query()->where('suggestion_id', 'u-2')->sole()->only(['route', 'refusal', 'deeper_units']))->toBe(['route' => null, 'refusal' => null, 'deeper_units' => null])
            ->and((float) AssistUsage::query()->where('suggestion_id', 'u-2')->sole()->cost_usd)->toBe(0.01);
        statsUsage($this, [...$base, 'suggestion_id' => 'u-4'])->assertOk();
        expect(AssistUsage::query()->where('suggestion_id', 'u-4')->sole()->route)->toBeNull();
    });

    it('gives daily p50 and p90 first-word times per route, from the relay\'s timings and the apps\' e2e_ms', function () {
        $rows = [];
        foreach (range(1, 10) as $n) {
            $rows[] = ['route' => 'answer', 'latency' => ['end_of_turn_to_first_token_ms' => 100 * $n], 'cost_usd' => 0.001];
            $rows[] = ['route' => 'go_deeper', 'kind' => 'deeper', 'latency' => ['end_of_turn_to_first_token_ms' => 1000 * $n], 'cost_usd' => 0.01];
        }
        // An older relay with no route: its kind tells (shorter).
        $rows[] = ['kind' => 'shorter', 'latency' => ['end_of_turn_to_first_token_ms' => 700], 'cost_usd' => 0.001];
        $session = statsSession('pro', 'fast', false, 600, $rows);
        // Yesterday's answers, another day.
        AssistUsage::query()->where('suggestion_id', $session->id.'-0')->update(['occurred_at' => now()->subDay()]);
        // What the apps measured, for two answers.
        foreach ([[$session->id.'-2', 1500], [$session->id.'-4', 2500]] as [$sid, $e2e]) {
            AssistSuggestion::query()->create(['assist_session_id' => $session->id, 'suggestion_id' => $sid, 'e2e_ms' => $e2e]);
        }
        // A prepared answer and an opening have no model call and no usage record: only the suggestion the relay or
        // the server kept (model `prepared`), timed by the app when it sent e2e_ms. One shown last month is not counted.
        foreach ([['p-1', 'prepared', 40, now()->subHour()], ['p-2', 'opening', null, now()->subHour()], ['p-3', 'prepared', 90, now()->subMonth()]] as [$sid, $kind, $e2e, $at]) {
            AssistSuggestion::query()->create(['assist_session_id' => $session->id, 'suggestion_id' => $sid, 'kind' => $kind, 'model' => 'prepared',
                'text' => 'Prepared words.', 'shown_at' => $at, 'e2e_ms' => $e2e]);
        }

        $stats = app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay());

        $routes = collect($stats['routes'])->keyBy('route');
        $none = ['p50' => null, 'p90' => null, 'n' => 0];
        expect($routes->keys()->all())->toBe(['answer', 'shorter', 'go_deeper', 'opening', 'prepared'])
            ->and($routes['answer'])->toMatchArray(['calls' => 10, 'first_word' => ['p50' => 500.0, 'p90' => 900.0, 'n' => 10], 'on_screen' => ['p50' => 1500.0, 'p90' => 2500.0, 'n' => 2]])
            ->and($routes['go_deeper']['first_word'])->toBe(['p50' => 5000.0, 'p90' => 9000.0, 'n' => 10])
            ->and($routes['shorter']['first_word']['p50'])->toBe(700.0)
            ->and($routes['prepared'])->toBe(['route' => 'prepared', 'calls' => 1, 'cost_usd' => 0.0, 'first_word' => $none, 'on_screen' => ['p50' => 40.0, 'p90' => 40.0, 'n' => 1]])
            ->and($routes['opening'])->toBe(['route' => 'opening', 'calls' => 1, 'cost_usd' => 0.0, 'first_word' => $none, 'on_screen' => $none])
            ->and($stats['route_plans'])->not->toHaveKeys(['opening', 'prepared'])
            ->and($stats['timed_cut'])->toBeNull();
        $zone = app(SettingsRepository::class)->displayTimezone();
        $today = now($zone)->subHour()->toDateString();
        $yesterday = now($zone)->subDay()->subHour()->toDateString();
        expect(array_keys($stats['daily']))->toBe([$yesterday, $today])
            ->and($stats['daily'][$yesterday]['answer'])->toBe(['p50' => 100.0, 'p90' => 100.0, 'n' => 1])
            ->and($stats['daily'][$today]['answer'])->toBe(['p50' => 600.0, 'p90' => 1000.0, 'n' => 9])
            // On screen, every route of the day together: the two answers and the prepared one.
            ->and($stats['daily_on_screen'])->toBe([$today => ['p50' => 1500.0, 'p90' => 2500.0, 'n' => 3]]);
    });

    it('reads the newest timed calls only, and says from which day the times may be incomplete', function () {
        $rows = [];
        foreach ([0, 0, 1, 1, 2, 2] as $daysAgo) {
            $rows[] = ['route' => 'answer', 'latency' => ['end_of_turn_to_first_token_ms' => 100 * ($daysAgo + 1)], 'cost_usd' => 0.001];
        }
        $session = statsSession('pro', 'fast', false, 600, $rows);
        foreach ([0, 0, 1, 1, 2, 2] as $i => $daysAgo) {
            AssistUsage::query()->where('suggestion_id', $session->id.'-'.$i)->update(['occurred_at' => now()->subDays($daysAgo)->subHour()]);
        }
        $zone = app(SettingsRepository::class)->displayTimezone();
        $day = fn (int $ago): string => now($zone)->subDays($ago)->subHour()->toDateString();

        $all = app(AssistStats::class)->between(now()->startOfMonth()->subMonth(), now()->addDay());
        $cut = (new AssistStats(timedRows: 3))->between(now()->startOfMonth()->subMonth(), now()->addDay());

        expect($all['timed_cut'])->toBeNull()->and(array_keys($all['daily']))->toBe([$day(2), $day(1), $day(0)])
            ->and($cut['timed_cut'])->toBe($day(1))->and(array_keys($cut['daily']))->toBe([$day(1), $day(0)])
            ->and($cut['daily'][$day(1)]['answer']['n'])->toBe(1)
            // The calls and the cost still count every row.
            ->and(collect($cut['routes'])->firstWhere('route', 'answer')['calls'])->toBe(6);

        // The prepared answers are read on their own: cut at today, so today is the day that may be incomplete.
        foreach (range(1, 4) as $i) {
            AssistSuggestion::query()->create(['assist_session_id' => $session->id, 'suggestion_id' => "p-{$i}", 'kind' => 'prepared', 'model' => 'prepared',
                'text' => 'Prepared words.', 'shown_at' => now()->subMinutes($i), 'e2e_ms' => 50 * $i]);
        }
        $cut = (new AssistStats(timedRows: 3))->between(now()->startOfMonth()->subMonth(), now()->addDay());
        expect($cut['timed_cut'])->toBe(now($zone)->toDateString())
            ->and(collect($cut['routes'])->firstWhere('route', 'prepared'))->toMatchArray(['calls' => 4, 'on_screen' => ['p50' => 100.0, 'p90' => 150.0, 'n' => 3]])
            // The days before the cut leave both day lists, the relay's yesterday too.
            ->and(array_keys($cut['daily']))->toBe([now($zone)->toDateString()])
            ->and(array_keys($cut['daily_on_screen']))->toBe([now($zone)->toDateString()]);
    });

    it('reads the shown prepared answers by shown_at alone, on their (model, kind, shown_at) index', function () {
        $session = statsSession('pro', 'fast', false, 600, []);
        // Shown in the period though made before it, and made in it though shown before: shown_at decides.
        AssistSuggestion::query()->create(['assist_session_id' => $session->id, 'suggestion_id' => 'p-in', 'kind' => 'prepared', 'model' => 'prepared',
            'text' => 'Prepared words.', 'shown_at' => now()->subHour(), 'e2e_ms' => 80]);
        AssistSuggestion::query()->create(['assist_session_id' => $session->id, 'suggestion_id' => 'p-out', 'kind' => 'opening', 'model' => 'prepared',
            'text' => 'Opening words.', 'shown_at' => now()->subMonths(2), 'e2e_ms' => 90]);
        AssistSuggestion::query()->whereKey(AssistSuggestion::query()->where('suggestion_id', 'p-in')->value('id'))->update(['created_at' => now()->subMonths(2)]);
        $plans = [];
        DB::listen(function (QueryExecuted $query) use (&$plans) {
            if (str_contains($query->sql, 'from "assist_suggestions"') && str_contains($query->sql, '"shown_at" >=') && ! str_starts_with($query->sql, 'EXPLAIN')) {
                $plans[] = collect(DB::select('EXPLAIN QUERY PLAN '.$query->sql, $query->bindings))->pluck('detail')->implode(' | ');
            }
        });

        $stats = app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay());

        expect(collect($stats['routes'])->firstWhere('route', 'prepared'))->toMatchArray(['calls' => 1, 'on_screen' => ['p50' => 80.0, 'p90' => 80.0, 'n' => 1]])
            ->and(collect($stats['routes'])->firstWhere('route', 'opening'))->toBeNull()
            ->and($plans)->toHaveCount(2);
        foreach ($plans as $plan) {
            expect($plan)->toContain('assist_suggestions_model_kind_shown_at_index');
        }
    })->skip(fn (): bool => ! onSqlite(), 'reads SQLite\'s own query plan');

    it('gives cost per route per plan, and per budget: live, practice and prep', function () {
        statsSession('pro', 'fast', false, 600, [['route' => 'answer', 'cost_usd' => 0.10], ['route' => 'go_deeper', 'kind' => 'deeper', 'cost_usd' => 0.40]]);
        statsSession('business', 'fast', false, 600, [['route' => 'go_deeper', 'kind' => 'deeper', 'cost_usd' => 1.00], ['kind' => 'screen_help', 'cost_usd' => 0.05]]);
        statsSession('pro', 'fast', true, 600, [['route' => 'practice', 'kind' => 'practice_question', 'cost_usd' => 0.02]]);
        $device = assistPerson('pro');
        AssistUsage::query()->create(['assist_session_id' => null, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'plan' => 'pro',
            'suggestion_id' => 'prep-1', 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'standard', 'kind' => 'prep_build', 'outcome' => 'done',
            'input_tokens' => 0, 'cached_tokens' => 0, 'written_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0.045, 'occurred_at' => now()->subHour()]);

        $stats = app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay());

        expect($stats['route_plans']['go_deeper'])->toBe(['business' => 1.0, 'pro' => 0.4])
            ->and($stats['route_plans']['screen'])->toBe(['business' => 0.05])
            ->and($stats['route_plans']['prep'])->toBe(['pro' => 0.045])
            ->and($stats['budgets'])->toBe(['live' => 1.55, 'practice' => 0.02, 'prep' => 0.045]);
    });

    it('counts Go deeper (Best at 2.5), screen looks and Get ready, trial accounts apart', function () {
        statsSession('pro', 'fast', false, 600, [
            ['route' => 'go_deeper', 'kind' => 'deeper', 'deeper_units' => 1, 'cost_usd' => 0.01],
            ['route' => 'go_deeper', 'kind' => 'deeper', 'deeper_units' => 2.5, 'model' => 'claude-opus-5-5', 'cost_usd' => 0.05],
            // Screen help's Go deeper carries its units too (the relay's screen path).
            ['route' => 'screen_go_deeper', 'kind' => 'screen_help', 'deeper_units' => 1, 'cost_usd' => 0.01],
            ['route' => 'screen_go_deeper', 'kind' => 'screen_help', 'deeper_units' => 2.5, 'model' => 'claude-opus-5-5', 'cost_usd' => 0.05],
            // Never shown: no units, not counted.
            ['route' => 'go_deeper', 'kind' => 'deeper', 'outcome' => 'cancelled', 'cost_usd' => 0.01],
            ['route' => 'screen_go_deeper', 'kind' => 'screen_help', 'outcome' => 'cancelled', 'cost_usd' => 0.01],
            // An older relay, no route and the session's mode: a Go deeper shown on Go deeper's Best model as the config
            // names it counts 2.5, on any other 1, whatever the mode (a model that only starts like it is another).
            ['kind' => 'deeper', 'mode' => 'deep', 'model' => 'claude-opus-5-5', 'cost_usd' => 0.05],
            ['kind' => 'deeper', 'mode' => 'max', 'model' => 'claude-sonnet-5-5', 'cost_usd' => 0.05],
            ['kind' => 'deeper', 'mode' => 'balanced', 'model' => 'claude-sonnet-5-5', 'cost_usd' => 0.05],
            ['kind' => 'deeper', 'mode' => 'fast', 'model' => 'claude-opus-5-5-20261201', 'cost_usd' => 0.05],
            ['kind' => 'screen_help', 'trigger' => 'screen_look', 'outcome' => 'done', 'cost_usd' => 0.01],
            ['kind' => 'screen_help', 'trigger' => 'screen_look', 'outcome' => 'error', 'cost_usd' => 0.01],
        ]);
        $trial = statsSession('pro', 'fast', false, 600, [['route' => 'go_deeper', 'kind' => 'deeper', 'deeper_units' => 1, 'cost_usd' => 0.01],
            ['route' => 'screen_go_deeper', 'kind' => 'screen_help', 'deeper_units' => 1, 'cost_usd' => 0.01],
            ['kind' => 'screen_help', 'trigger' => 'screen_look', 'outcome' => 'partial', 'cost_usd' => 0.01]]);
        Workspace::query()->whereKey($trial->workspace_id)->update(['trial_started_at' => now()->subDays(3), 'trial_ends_at' => now()->addDays(4)]);
        // Trials over before the call: ended early (a plan was bought), and run out (the end noted later than it fell).
        foreach ([[now()->subDays(3), now()->subHours(2), now()->addDays(4)], [now()->subDays(10), now(), now()->subDays(3)]] as [$started, $ended, $ends]) {
            $over = statsSession('pro', 'fast', false, 600, [['route' => 'go_deeper', 'kind' => 'deeper', 'deeper_units' => 1, 'cost_usd' => 0.01]]);
            Workspace::query()->whereKey($over->workspace_id)->update(['trial_started_at' => $started, 'trial_ended_at' => $ended, 'trial_ends_at' => $ends]);
        }
        // Get ready on the Best tier counts 2.5 (the tier is the record's mode), whatever the model; a failed build is none.
        foreach ([['claude-sonnet-5-5', 'standard', 'done'], ['claude-sonnet-5-5', 'best', 'done'], ['claude-opus-5-5', 'light', 'error']] as $i => [$model, $tier, $outcome]) {
            AssistUsage::query()->create(['assist_session_id' => null, 'workspace_id' => $trial->workspace_id, 'user_id' => $trial->user_id, 'plan' => 'pro',
                'suggestion_id' => "prep-{$i}", 'provider' => 'anthropic', 'model' => $model, 'mode' => $tier, 'kind' => 'prep_build', 'outcome' => $outcome,
                'input_tokens' => 0, 'cached_tokens' => 0, 'written_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0.01, 'occurred_at' => now()->subHour()]);
        }

        $counts = app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay())['counts'];

        expect($counts)->toBe([
            'go_deeper' => ['all' => 16.5, 'trial' => 2.0],
            'screen_looks' => ['all' => 2.0, 'trial' => 1.0],
            'get_ready' => ['all' => 3.5, 'trial' => 3.5],
        ]);
    });

    it('counts Get ready failures by reason and its queue wait, refusals by category, errors by code and upgrades thrown away', function () {
        statsSession('pro', 'fast', false, 600, [
            ['route' => 'answer', 'refusal' => 'cyber', 'cost_usd' => 0.001],
            ['route' => 'answer', 'refusal' => 'cyber', 'error' => 'refused', 'outcome' => 'error', 'cost_usd' => 0.001],
            ['route' => 'screen', 'kind' => 'screen_help', 'refusal' => 'unspecified', 'cost_usd' => 0.001],
            ['route' => 'answer', 'error' => 'model_unavailable', 'outcome' => 'error', 'cost_usd' => 0.001],
            ['route' => 'upgrade', 'kind' => 'upgrade', 'outcome' => 'discarded', 'cost_usd' => 0.001],
            ['route' => 'upgrade', 'kind' => 'upgrade', 'outcome' => 'done', 'cost_usd' => 0.001],
            ['route' => 'upgrade', 'kind' => 'upgrade', 'outcome' => 'done', 'cost_usd' => 0.001],
            ['kind' => 'upgrade', 'outcome' => 'discarded', 'cost_usd' => 0.001],
        ]);
        $device = assistPerson('pro');
        foreach ([[2000, 'done'], [4000, 'done'], [60000, 'error']] as $i => [$wait, $outcome]) {
            AssistUsage::query()->create(['assist_session_id' => null, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'plan' => 'pro',
                'suggestion_id' => "prep-{$i}", 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'standard', 'kind' => 'prep_build', 'outcome' => $outcome,
                'latency' => ['queue_ms' => $wait], 'input_tokens' => 0, 'cached_tokens' => 0, 'written_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0.01, 'occurred_at' => now()->subHour()]);
        }
        foreach (['prep_unavailable', 'prep_unavailable', 'budget_exhausted'] as $code) {
            AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
                'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft'])->forceFill(['prep_status' => 'failed', 'prep_error' => $code])->save();
        }
        // A failed prep deleted since is not counted.
        $gone = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
            'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        $gone->forceFill(['prep_status' => 'failed', 'prep_error' => 'prep_unavailable'])->save();
        $gone->delete();

        $stats = app(AssistStats::class)->between(now()->startOfMonth(), now()->addDay());

        expect($stats['prep'])->toBe(['builds' => 3, 'failed_calls' => 1, 'failures' => ['prep_unavailable' => 2, 'budget_exhausted' => 1],
            'queue' => ['p50' => 4000.0, 'p90' => 60000.0, 'n' => 3]])
            ->and($stats['refusals'])->toBe(['cyber' => 2, 'unspecified' => 1])
            ->and($stats['errors'])->toBe(['model_unavailable' => 1, 'refused' => 1])
            ->and($stats['upgrades'])->toBe(['all' => 4, 'discarded' => 2, 'percent' => 50.0]);
    });

    it('measures how long a Get ready waited on the prep queue', function () {
        fakePrepAi();
        Queue::fake();
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->assertCreated()->json('id');
        $api->postJson("/api/assist/preps/{$prep}/items", ['section' => 'cv', 'text' => 'Two years of sales.'])->assertCreated();
        $api->postJson("/api/assist/preps/{$prep}/prepare", ['tier' => 'light'])->assertStatus(202);
        $job = Queue::pushed(BuildAssistPrepJob::class)->sole();

        $this->travel(12)->seconds();
        $job->handle(app(AssistPrepWork::class));

        expect(AssistUsage::query()->where('kind', 'prep_build')->sole()->latency)->toBe(['queue_ms' => 12000])
            ->and(AssistUsage::query()->where('kind', 'prep_build')->sole()->plan)->toBe('pro');
    });

    it('shows the routes, the counts, Get ready and the refusals on the admin page, numbers only', function () {
        $session = statsSession('pro', 'fast', false, 600, [
            ['route' => 'answer', 'latency' => ['end_of_turn_to_first_token_ms' => 900], 'cost_usd' => 0.02],
            ['route' => 'go_deeper', 'kind' => 'deeper', 'deeper_units' => 2.5, 'latency' => ['end_of_turn_to_first_token_ms' => 3100], 'cost_usd' => 0.3],
            ['route' => 'answer', 'refusal' => 'cyber', 'cost_usd' => 0.001],
        ]);
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'o-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 1, 'text' => 'SECRET-WORDS-SAID']);
        AssistSuggestion::query()->create(['assist_session_id' => $session->id, 'suggestion_id' => $session->id.'-0', 'e2e_ms' => 1350, 'text' => 'SECRET-SUGGESTION']);
        Filament::setCurrentPanel('admin');
        $this->actingAs(Fx::superAdmin(), 'web');

        Livewire::test(LiveAssistStats::class)->assertOk()
            ->assertSee('Speed and cost by route')->assertSee('Go deeper')->assertSee('900 ms')->assertSee('3,100 ms')->assertSee('1,350 ms')
            ->assertSee('Measured, relay / apps')->assertSeeInOrder(['Answer', '1,350 ms', '1 / 1'])->assertDontSee('Timed from the newest')
            ->assertSee('First word by day')->assertSee('Cost by route and plan')->assertSee('Counted this period')->assertSee('2.5')
            ->assertSee('Refusals')->assertSee('cyber')
            ->assertDontSee('SECRET-WORDS-SAID')->assertDontSee('SECRET-SUGGESTION');
    });

    it('has an Urdu line for every new word of the page', function () {
        $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true, 512, JSON_THROW_ON_ERROR);
        preg_match_all('/__\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents(resource_path('views/filament/pages/live-assist-stats.blade.php')), $found);
        $keys = array_unique([...array_map('stripslashes', $found[1]), ...array_values(AssistStats::ROUTES), ...array_values(AssistStats::BUDGETS)]);

        expect(count($keys))->toBeGreaterThan(25);
        foreach ($keys as $key) {
            expect($urdu[$key] ?? '')->not->toBe('', "No Urdu for: {$key}");
        }
    });
});
