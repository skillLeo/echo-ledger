<?php

declare(strict_types=1);

use App\Console\Commands\SweepAssist;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Services\Assist\AssistBudget;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\EventStream;
use App\Services\Assist\Http\ModeChoice;
use App\Services\Assist\Http\Pricing;
use App\Services\Assist\Http\SmallTalk;
use App\Services\SettingsRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * HTTP mode as the relay since V23-06 (contract 1.10.0): routes, not modes. Go deeper (`go_deeper`, the `deeper`
 * rewrite) on the plan's heavier model, streamed, with its tier, its hints and its limits; `me_speaking` and what it
 * changes (`new_question`, `replaces: null`, `better_ready`); the tech checks answered at once; and what each call
 * costs (the input side of a cancelled one, every attempt of a server-side fallback).
 */

beforeEach(function () {
    // In the middle of a month, so the units taken an hour before (deeperSpent()) count in the same month.
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    config(['assist.http.hold_max_ms' => 300, 'assist.http.hold_poll_ms' => 10, 'assist.http.card_check_ms' => 0]);
});

const DEEPER_Q = ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'How would you design the payments queue?', 'start_ms' => 1000, 'end_ms' => 4000];

/** A session on [$plan] whose question o-1 was answered on the answer route; its API client, id, answer id and models. */
function deeperAnswered(object $test, string $plan = 'pro', array $deeper = []): array
{
    $models = fakeAssistModels()->on('claude-haiku-5-5', ['One queue per merchant.', ['usage' => [300, 0, 0, 10]]]);
    [$api, $id] = httpSession($test, $plan);
    if ($deeper !== []) {
        assistLive($api, $id, ['type' => 'context_update', 'settings' => $deeper]);
    }
    $answer = assistLive($api, $id, DEEPER_Q)[0]['data']['suggestion_id'];

    return [$api, $id, $answer, $models];
}

/** [$units] Go deeper units [$session]'s person took this month in another call. */
function deeperSpent(AssistSession $session, float $units): void
{
    $other = AssistSession::query()->create(['workspace_id' => $session->workspace_id, 'user_id' => $session->user_id, 'mode' => 'balanced', 'practice' => false,
        'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(30)]);
    AssistUsage::query()->create(['assist_session_id' => $other->id, 'workspace_id' => $session->workspace_id, 'user_id' => $session->user_id, 'suggestion_id' => 'deeper-'.uniqid(),
        'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'balanced', 'kind' => 'deeper', 'route' => 'go_deeper', 'outcome' => 'done', 'cost_usd' => 0,
        'deeper_units' => $units, 'occurred_at' => now()->subMinutes(40)]);
}

describe('Go deeper', function () {
    it('streams the card\'s answer made fuller on Standard\'s model with the route\'s settings, replacing it, and bills it as deeper', function () {
        [$api, $id, $answer, $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['One queue per merchant, ', 'with retries kept apart.', ['usage' => [900, 4000, 0, 60]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper', 'turn_id' => 'o-1']);

        expect(assistNames($events))->toBe(['suggestion_start', 'token', 'token', 'suggestion_end', 'end'])
            ->and($events[0]['data'])->toMatchArray(['kind' => 'deeper', 'turn_id' => 'o-1', 'replaces' => $answer, 'model' => 'claude-sonnet-5-5', 'draft' => false])
            ->and($events[3]['data'])->toMatchArray(['status' => 'done', 'model' => 'claude-sonnet-5-5']);
        $request = $models->requests[1];
        // Its cap within the route's, with room for the adaptive thinking on top; streamed, never held.
        expect($request->model)->toBe('claude-sonnet-5-5')
            ->and($request->maxOutputTokens)->toBe(900 + 2048)
            ->and($request->options)->toMatchArray(['effort' => 'medium', 'thinking' => 'adaptive', 'fallbacks' => 'default', 'cache_ttl' => '1h'])
            ->and($request->betas)->toBe(['server-side-fallback-2026-07-01'])
            ->and($request->firstTokenSeconds)->toBe(6.0)
            ->and($request->prompt->text())->toContain('One queue per merchant.');
        $usage = AssistUsage::query()->where('assist_session_id', $id)->orderBy('id')->get()->last();
        expect($usage->only(['kind', 'route', 'model', 'outcome', 'deeper_units', 'refusal']))
            ->toBe(['kind' => 'deeper', 'route' => 'go_deeper', 'model' => 'claude-sonnet-5-5', 'outcome' => 'done', 'deeper_units' => 1.0, 'refusal' => null]);
        expect(AssistSuggestion::query()->where('suggestion_id', $events[0]['data']['suggestion_id'])->firstOrFail()->only(['kind', 'replaces', 'text']))
            ->toBe(['kind' => 'deeper', 'replaces' => $answer, 'text' => 'One queue per merchant, with retries kept apart.']);
    });

    it('takes the suggestion named by the deeper rewrite, also when it is not the latest', function () {
        [$api, $id, $answer, $models] = deeperAnswered($this);
        $models->on('claude-haiku-5-5', ['Two weeks.', ['usage' => [300, 0, 0, 5]]])
            ->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2', 'text' => 'And the notice period?']);

        $events = assistLive($api, $id, ['type' => 'deeper', 'suggestion_id' => $answer]);

        expect($events[0]['data'])->toMatchArray(['kind' => 'deeper', 'turn_id' => 'o-1', 'replaces' => $answer])
            ->and($models->requests[2]->prompt->text())->toContain('One queue per merchant.')->not->toContain('Two weeks.');
    });

    it('runs Best on Opus for a plan that has it, and gives Pro Standard with a hint when it asks for Best', function () {
        [$api, $id, , $models] = deeperAnswered($this, 'personal', ['deeper' => 'best']);
        $models->on('claude-opus-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        $best = assistLive($api, $id, ['type' => 'go_deeper']);
        expect(assistNames($best))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])->and($best[0]['data']['model'])->toBe('claude-opus-5-5')
            ->and(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->value('deeper_units'))->toBe(2.5);

        // Another person on Pro, in the same models' script.
        $models->on('claude-haiku-5-5', ['One queue per merchant.', ['usage' => [300, 0, 0, 10]]])->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        [$api, $id] = httpSession($this, 'pro');
        assistLive($api, $id, ['type' => 'context_update', 'settings' => ['deeper' => 'best']]);
        assistLive($api, $id, DEEPER_Q);
        $pro = assistLive($api, $id, ['type' => 'go_deeper']);
        expect(assistNames($pro))->toBe(['upgrade_hint', 'suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($pro[0]['data'])->toMatchArray(['code' => 'tier_locked', 'tier' => 'best'])
            ->and($pro[1]['data']['model'])->toBe('claude-sonnet-5-5');
    });

    it('gives Pro Best on Opus when Admin › Plans switched Best on, as the relay does, though Pro\'s live modes stop at Balanced', function () {
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        $pro->forceFill(['features' => [...(array) $pro->features, 'tier_best' => true]])->save();
        [$api, $id, , $models] = deeperAnswered($this, 'pro', ['deeper' => 'best']);
        $models->on('claude-opus-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($events[0]['data']['model'])->toBe('claude-opus-5-5')
            ->and(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->value('deeper_units'))->toBe(2.5);
    });

    it('gives Free Go deeper on Standard when Admin › Plans switched Standard on, past the config\'s per-session none, as far as its month\'s units go', function () {
        $free = Plan::query()->where('key', 'free')->firstOrFail();
        $free->forceFill(['features' => [...(array) $free->features, 'tier_standard' => true], 'deeper_units' => 2])->save();
        [$api, $id, $answer, $models] = deeperAnswered($this, 'free');
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]])->on('claude-sonnet-5-5', ['Fuller still.', ['usage' => [900, 0, 0, 5]]]);

        $first = assistLive($api, $id, ['type' => 'go_deeper']);
        $this->travel(6)->seconds();
        $second = assistLive($api, $id, ['type' => 'deeper', 'suggestion_id' => $answer]);
        $this->travel(6)->seconds();
        // The month's two units are gone: refused now, by the month's count.
        $third = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($first))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($first[0]['data']['model'])->toBe('claude-sonnet-5-5')
            ->and(assistNames($second))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and(assistNames($third))->toBe(['upgrade_hint', 'end'])->and($third[0]['data'])->toMatchArray(['code' => 'deeper_used_up', 'tier' => 'standard'])
            ->and(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->sum('deeper_units'))->toEqual(2.0);
    });

    it('starts nothing for Free and tells the app Standard is a plan away, for go_deeper and the deeper rewrite alike', function () {
        [$api, $id, $answer, $models] = deeperAnswered($this, 'free');

        foreach ([['type' => 'go_deeper'], ['type' => 'deeper', 'suggestion_id' => $answer]] as $press) {
            $events = assistLive($api, $id, $press);
            expect(assistNames($events))->toBe(['upgrade_hint', 'end'])->and($events[0]['data'])->toMatchArray(['code' => 'tier_locked', 'tier' => 'standard']);
        }
        // No model asked and nothing billed; the answers go on.
        expect($models->asked())->toBe(['claude-haiku-5-5'])
            ->and(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->count())->toBe(0);
        $models->on('claude-haiku-5-5', ['Two weeks.', ['usage' => [300, 0, 0, 5]]]);
        expect(assistNames(assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2'])))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
    });

    it('lowers the tier quietly when the budget stepped the mode down', function () {
        // No Light line (CA-A10) here: the budget alone steps the mode down.
        config(['assist.light_from' => 1.0]);
        [$api, $id, , $models] = deeperAnswered($this);
        // Five cents left: Balanced (an answer and a Go deeper at their worst) no longer fits, Fast does, and Go deeper
        // goes to the fast model with it; the step to Light is said once.
        assistSpend($id, 14.95);
        $models->on('claude-haiku-5-5', ['A fuller answer.', ['usage' => [300, 0, 0, 20]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($events))->toBe(['mode_changed', 'notice', 'suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($events[0]['data'])->toMatchArray(['from' => 'balanced', 'to' => 'fast', 'reason' => 'budget'])
            ->and($events[1]['data'])->toMatchArray(['code' => 'budget_light'])
            ->and($events[2]['data'])->toMatchArray(['kind' => 'deeper', 'model' => 'claude-haiku-5-5'])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-haiku-5-5']);
    });

    it('runs Go deeper on Light past the month\'s Light line, counts no unit, and says budget_light once', function () {
        [$api, $id, , $models] = deeperAnswered($this, 'business', ['deeper' => 'best']);
        $session = assistSessionOf($id);
        $plans = app(AssistPlans::class);
        $line = $plans->lightAtCents($session->workspace_id, $session->user_id, false);
        // A tenth of the month's live budget left: the line (assist.light_from, 0.9).
        expect($line)->toBe((int) round($plans->allowance($session->workspace_id, false, $session->user_id)['cents'] * 0.1));
        assistSpend($id, ($plans->left($session->workspace_id, $session->user_id, false)['cents_left'] - $line) / 100);
        $models->on('claude-haiku-5-5', ['A fuller answer.', ['usage' => [300, 0, 0, 20]]])->on('claude-haiku-5-5', ['Fuller again.', ['usage' => [300, 0, 0, 20]]]);

        $first = assistLive($api, $id, ['type' => 'go_deeper']);
        $this->travel(6)->seconds();
        $second = assistLive($api, $id, ['type' => 'go_deeper']);

        // Quietly: no upgrade line; Deep steps to Fast for the budget, and the line is said once.
        expect(assistNames($first))->toBe(['mode_changed', 'notice', 'suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($first[1]['data'])->toMatchArray(['code' => 'budget_light'])
            ->and($first[2]['data'])->toMatchArray(['kind' => 'deeper', 'model' => 'claude-haiku-5-5'])
            ->and(assistNames($second))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->pluck('deeper_units')->all())->toBe([0.0, 0.0])
            ->and($plans->deeperUsed($session->user_id, $session->workspace_id))->toBe(0.0);
    });

    it('checks the Light line before the tier: past it, a tier the plan lacks brings no upgrade line, only Light', function () {
        // Pro asking for Best, which it doesn't have: before the line that is `tier_locked` Best and Standard.
        [$api, $id, , $models] = deeperAnswered($this, 'pro', ['deeper' => 'best']);
        $session = assistSessionOf($id);
        $plans = app(AssistPlans::class);
        assistSpend($id, ($plans->left($session->workspace_id, $session->user_id, false)['cents_left'] - $plans->lightAtCents($session->workspace_id, $session->user_id, false)) / 100);
        $models->on('claude-haiku-5-5', ['A fuller answer.', ['usage' => [300, 0, 0, 20]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($events))->not->toContain('upgrade_hint')
            ->and($events[array_search('suggestion_start', assistNames($events), true)]['data'])->toMatchArray(['kind' => 'deeper', 'model' => 'claude-haiku-5-5'])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-haiku-5-5']);
    });

    it('reads the month\'s budget once to choose the mode and draw the Light line', function () {
        [, $id] = deeperAnswered($this);
        $session = assistSessionOf($id);
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            if (preg_match('/sum\(.cost_usd.\)/i', $query->sql) && preg_match('/.outcome. != \?/', $query->sql)) {
                $reads++;
            }
        });

        ob_start();
        EventStream::respond(fn (EventStream $stream) => app(ModeChoice::class)->evaluate($session, $stream, 'request'))->sendContent();
        ob_end_clean();

        expect($reads)->toBe(1);
    });

    it('draws no Light line on Free, in Practice or for the super admin', function () {
        $plans = app(AssistPlans::class);
        $free = assistPerson('free');
        $pro = assistPerson('pro');
        $admin = assistPerson('business');
        $admin->user->forceFill(['is_super_admin' => true])->save();

        expect($plans->lightAtCents($free->workspace_id, $free->user_id, false))->toBeNull()
            ->and($plans->lightAtCents($pro->workspace_id, $pro->user_id, true))->toBeNull()
            ->and($plans->lightAtCents($admin->workspace_id, $admin->user_id, false))->toBeNull()
            ->and($plans->lightAtCents($pro->workspace_id, $pro->user_id, false))->toBeGreaterThan(0);
    });

    it('stops at the month\'s Go deeper units: Pro can\'t pass 30, and Best steps to Standard when fewer than 2.5 are left', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $session = assistSessionOf($id);
        // 29 of Pro's 30 units taken this month, in another call.
        deeperSpent($session, 29.0);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        expect(assistNames(assistLive($api, $id, ['type' => 'go_deeper'])))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
        $this->travel(6)->seconds();

        $used = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($used))->toBe(['upgrade_hint', 'end'])->and($used[0]['data'])->toMatchArray(['code' => 'deeper_used_up', 'tier' => 'standard'])
            ->and(app(AssistPlans::class)->deeperUsed($session->user_id, $session->workspace_id))->toBe(30.0)
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5']);

        // Business asking for Best with two units left: Standard's one, then none (the same models' script).
        $models->on('claude-haiku-5-5', ['One queue per merchant.', ['usage' => [300, 0, 0, 10]]]);
        [$api, $id] = httpSession($this, 'business');
        assistLive($api, $id, ['type' => 'context_update', 'settings' => ['deeper' => 'best']]);
        assistLive($api, $id, DEEPER_Q);
        $business = assistSessionOf($id);
        deeperSpent($business, 98.0);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]])->on('claude-sonnet-5-5', ['Fuller still.', ['usage' => [900, 0, 0, 5]]]);
        foreach ([1, 2] as $press) {
            $events = assistLive($api, $id, ['type' => 'go_deeper']);
            expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])->and($events[0]['data']['model'])->toBe('claude-sonnet-5-5');
            $this->travel(6)->seconds();
        }
        $none = assistLive($api, $id, ['type' => 'go_deeper']);
        expect($none[0]['data'])->toMatchArray(['code' => 'deeper_used_up', 'tier' => 'standard'])
            ->and(app(AssistPlans::class)->deeperUsed($business->user_id, $business->workspace_id))->toBe(100.0);
    });

    it('keeps the last unit for a Go deeper still being written when its call ends, so the next call\'s Go deeper is refused', function () {
        [$api, $a, , $models] = deeperAnswered($this);
        $person = assistSessionOf($a);
        deeperSpent($person, 29.0);
        $next = [];
        // Call A ends while its Go deeper waits for its first word; call B starts at once, and its Go deeper finds the
        // last unit held.
        $models->on('claude-sonnet-5-5', [['do' => function () use (&$next, $api, $a, $models) {
            $api->postJson('/api/assist/sessions/'.$a.'/end')->assertOk();
            $b = (string) $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'balanced', 'transports' => ['http']])->assertCreated()->json('session.id');
            $models->on('claude-haiku-5-5', ['Another answer.', ['usage' => [300, 0, 0, 10]]]);
            assistLive($api, $b, [...DEEPER_Q, 'turn_id' => 'o-9']);
            $next = ['id' => $b, 'events' => assistLive($api, $b, ['type' => 'go_deeper'])];
        }], 'Fuller.', ['usage' => [900, 0, 0, 5]]]);

        assistLive($api, $a, ['type' => 'go_deeper']);

        expect(assistNames($next['events']))->toBe(['upgrade_hint', 'end'])
            ->and($next['events'][0]['data'])->toMatchArray(['code' => 'deeper_used_up', 'tier' => 'standard'])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5'])
            ->and(AssistUsage::query()->where('assist_session_id', $next['id'])->where('kind', 'deeper')->exists())->toBeFalse();
    });

    it('settles a Go deeper whose request was killed with the units it reserved', function () {
        [, $id] = deeperAnswered($this);
        $session = assistSessionOf($id);
        deeperSpent($session, 28.0);
        $plans = app(AssistPlans::class);
        // The request died after its reservation: its record stays pending with the unit it took.
        $row = app(AssistBudget::class)->reserveDeeper($session, 'deeper', 'claude-sonnet-5-5', 5, 'killed-1', 'balanced', 1.0);
        expect($row)->toBeInstanceOf(AssistUsage::class)
            ->and($plans->deeperLeft($session->workspace_id, $session->user_id))->toBe(1.0);

        $this->travel(SweepAssist::PENDING_AFTER['deeper'] + 1)->seconds();
        $this->artisan('assist:sweep')->assertSuccessful();

        expect(AssistUsage::query()->where('suggestion_id', 'killed-1')->firstOrFail()->only(['outcome', 'deeper_units', 'cost_usd']))
            ->toBe(['outcome' => 'lost', 'deeper_units' => 1.0, 'cost_usd' => '0.050000'])
            ->and($plans->deeperLeft($session->workspace_id, $session->user_id))->toBe(1.0);
    });

    it('holds a Go deeper\'s units while it is written and gives them back when it fails or is cancelled before its first words', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $session = assistSessionOf($id);
        deeperSpent($session, 29.0);
        $plans = app(AssistPlans::class);
        $held = [];
        $look = ['do' => function () use (&$held, $plans, $session) {
            $held[] = $plans->deeperLeft($session->workspace_id, $session->user_id);
        }];
        $models->on('claude-sonnet-5-5', [$look, ['fail' => 'timeout']])
            ->on('claude-sonnet-5-5', [$look, ['fail' => 'rate_limited']])
            ->on('claude-sonnet-5-5', [$look, ['do' => fn () => assistLive($api, $id, ['type' => 'cancel'])], 'Fuller.', ['usage' => [900, 0, 0, 5]]]);

        foreach ([1, 2, 3] as $press) {
            assistLive($api, $id, ['type' => 'go_deeper']);
            expect($plans->deeperLeft($session->workspace_id, $session->user_id))->toBe(1.0);
            $this->travel(6)->seconds();
        }

        // Held while each was written; afterwards the billed ones keep their cost and no units, the unbilled one is gone.
        expect($held)->toBe([0.0, 0.0, 0.0])
            ->and(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->orderBy('id')->get()->map(fn (AssistUsage $row) => [$row->outcome, $row->deeper_units])->all())
            ->toBe([['error', 0.0], ['cancelled', 0.0]]);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        expect(assistNames(assistLive($api, $id, ['type' => 'go_deeper'])))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($plans->deeperUsed($session->user_id, $session->workspace_id))->toBe(30.0);
    });

    it('stops a session\'s heavier Go deepers at the plan\'s count, once each was shown, and the fast answers go on', function () {
        config(['assist.deeper.per_session.pro' => 1]);
        [$api, $id, , $models] = deeperAnswered($this);
        // Refused before its first word: not counted.
        $models->on('claude-sonnet-5-5', [['fail' => 'declined']])->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        assistLive($api, $id, ['type' => 'go_deeper']);
        $this->travel(6)->seconds();
        expect(assistNames(assistLive($api, $id, ['type' => 'go_deeper'])))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
        $this->travel(6)->seconds();

        $used = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($used))->toBe(['upgrade_hint', 'end'])->and($used[0]['data'])->toMatchArray(['code' => 'deeper_used_up', 'tier' => 'standard'])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-sonnet-5-5']);
        $models->on('claude-haiku-5-5', ['Next answer.', ['usage' => [300, 0, 0, 5]]]);
        expect(assistNames(assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2'])))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
    });

    it('runs one at a time and at least 5 s from the last start; a refused tap does not count', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $inner = [];
        $models->on('claude-sonnet-5-5', ['Fuller ', ['do' => function () use (&$inner, &$api, &$id) {
            $inner = assistLive($api, $id, ['type' => 'go_deeper']);
        }], 'answer.', ['usage' => [900, 0, 0, 5]]]);

        assistLive($api, $id, ['type' => 'go_deeper']);
        $soon = assistLive($api, $id, ['type' => 'go_deeper']);

        $busy = ['code' => 'rate_limited', 'retry' => true, 'message' => 'One Go deeper at a time: try again in a moment.'];
        expect(assistNames($inner))->toBe(['error', 'end'])->and($inner[0]['data'])->toMatchArray($busy)
            ->and(assistNames($soon))->toBe(['error', 'end'])->and($soon[0]['data'])->toMatchArray($busy);
        $this->travel(5)->seconds();
        expect(assistNames(assistLive($api, $id, ['type' => 'go_deeper'])))->toContain('suggestion_start');
    });

    it('refuses a rewrite while a Go deeper is being written, so Shorter never cuts it short', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $inner = [];
        $models->on('claude-sonnet-5-5', ['Fuller ', ['do' => function () use (&$inner, &$api, &$id) {
            $inner = assistLive($api, $id, ['type' => 'shorter']);
        }], 'answer.', ['usage' => [900, 0, 0, 5]]])->on('claude-haiku-5-5', ['Shorter.', ['usage' => [300, 0, 0, 5]]]);

        $deeper = assistLive($api, $id, ['type' => 'go_deeper']);

        expect(assistNames($inner))->toBe(['error', 'end'])
            ->and($inner[0]['data'])->toMatchArray(['code' => 'rate_limited', 'retry' => true, 'message' => 'One change at a time: try again in a moment.'])
            ->and(assistNames($deeper))->toBe(['suggestion_start', 'token', 'token', 'suggestion_end', 'end'])
            ->and($deeper[3]['data'])->toMatchArray(['status' => 'done']);
        // Once it is written, Shorter takes it.
        $this->travel(2)->seconds();
        expect(assistLive($api, $id, ['type' => 'shorter'])[0]['data'])->toMatchArray(['kind' => 'shorter', 'replaces' => $deeper[0]['data']['suggestion_id']])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5']);
    });

    it('holds Go deeper\'s one-at-a-time lock for seconds, renewed while its answer streams or its model thinks', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $key = 'assist:deeper:'.$id.':writing';
        $held = null;
        $models->on('claude-sonnet-5-5', ['Fuller ', ['do' => fn () => $this->travel(10)->seconds()], ['working' => true], ['do' => fn () => $this->travel(10)->seconds()],
            'answer.', ['do' => function () use (&$held, $key) {
                $held = Cache::lock($key)->isLocked();
            }], ['usage' => [900, 0, 0, 5]]]);

        assistLive($api, $id, ['type' => 'go_deeper']);

        // Twenty seconds in, past the lock's own fifteen: still held, renewed on the way; let go at the end.
        expect($held)->toBeTrue()->and(Cache::lock($key)->isLocked())->toBeFalse();

        // A request that died leaves it for fifteen seconds at most.
        $this->travel(10)->seconds();
        Cache::lock($key, 15)->get();
        $this->travel(14)->seconds();
        expect(assistLive($api, $id, ['type' => 'go_deeper'])[0]['data'])->toMatchArray(['code' => 'rate_limited']);
        $this->travel(2)->seconds();
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        expect(assistNames(assistLive($api, $id, ['type' => 'go_deeper'])))->toContain('suggestion_start');
    });

    it('keeps Go deeper\'s lock through a first word slower than fifteen seconds', function () {
        config(['assist.routes.deeper.first_token_timeout_ms' => 20000]);
        [$api, $id, , $models] = deeperAnswered($this);
        $key = 'assist:deeper:'.$id.':writing';
        $held = null;
        $inner = [];
        // Sixteen seconds with nothing from the model yet, so nothing has renewed the lock.
        $models->on('claude-sonnet-5-5', [['do' => function () use (&$held, &$inner, $key, $api, $id) {
            $this->travel(16)->seconds();
            $held = Cache::lock($key)->isLocked();
            $inner = assistLive($api, $id, ['type' => 'go_deeper']);
        }], 'Fuller.', ['usage' => [900, 0, 0, 5]]]);

        $deeper = assistLive($api, $id, ['type' => 'go_deeper']);

        expect($held)->toBeTrue()
            ->and($models->requests[1]->firstTokenSeconds)->toBe(20.0)
            ->and(assistNames($inner))->toBe(['error', 'end'])
            ->and($inner[0]['data'])->toMatchArray(['code' => 'rate_limited', 'message' => 'One Go deeper at a time: try again in a moment.'])
            ->and(assistNames($deeper))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and(Cache::lock($key)->isLocked())->toBeFalse();

        // Its lifetime is the longest silence and a margin: twenty-five seconds here, fifteen with the defaults.
        Cache::lock($key, 25)->get();
        $this->travel(24)->seconds();
        expect(assistLive($api, $id, ['type' => 'go_deeper'])[0]['data'])->toMatchArray(['code' => 'rate_limited']);
    });

    it('says there is nothing to go deeper on before an answer finished, and asks for a moment while the next is written', function () {
        $models = fakeAssistModels();
        [$api, $id] = httpSession($this);

        $none = assistLive($api, $id, ['type' => 'go_deeper']);
        expect(assistNames($none))->toBe(['error', 'end'])
            ->and($none[0]['data'])->toMatchArray(['code' => 'nothing_to_rewrite', 'retry' => false, 'message' => 'There is no finished suggestion to go deeper on yet.']);

        $inner = [];
        $models->on('claude-haiku-5-5', ['One queue per merchant.', ['usage' => [300, 0, 0, 10]]])
            ->on('claude-haiku-5-5', ['Two ', ['do' => function () use (&$inner, &$api, &$id) {
                $inner = assistLive($api, $id, ['type' => 'go_deeper']);
            }], 'weeks.', ['usage' => [300, 0, 0, 5]]]);
        assistLive($api, $id, DEEPER_Q);
        assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2', 'text' => 'And the notice period?']);

        // Never the answer before it, also when the turn names an older question.
        expect(assistNames($inner))->toBe(['error', 'end'])
            ->and($inner[0]['data'])->toMatchArray(['code' => 'nothing_to_rewrite', 'retry' => true, 'message' => 'The answer is still being written: try again in a moment.'])
            ->and($models->asked())->toBe(['claude-haiku-5-5', 'claude-haiku-5-5']);
    });

    it('never takes an answer only offered as better_ready, nor another session\'s suggestion', function () {
        config(['assist.upgrade.automatic' => true]);
        $models = fakeAssistModels()->on('claude-haiku-5-5', ['Draft answer.', ['usage' => [300, 0, 0, 10]]])
            ->on('claude-sonnet-5-5', ['The better answer.', ['usage' => [900, 0, 0, 10]]]);
        [$api, $id] = httpSession($this);
        $events = assistLive($api, $id, [...DEEPER_Q, 'text' => 'Why did you leave your last job, and what would you do differently now?']);
        [$draft, $better] = [$events[0]['data']['suggestion_id'], collect($events)->firstWhere('event', 'better_ready')['data']['suggestion_id']];

        $named = assistLive($api, $id, ['type' => 'deeper', 'suggestion_id' => $better]);
        expect($named[0]['data'])->toMatchArray(['code' => 'nothing_to_rewrite']);

        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        expect(assistLive($api, $id, ['type' => 'go_deeper'])[0]['data'])->toMatchArray(['kind' => 'deeper', 'replaces' => $draft]);

        // Someone else's suggestion id names nothing in this session.
        [$otherApi, $otherId] = httpSession($this);
        $this->travel(6)->seconds();
        $theirs = assistLive($otherApi, $otherId, ['type' => 'deeper', 'suggestion_id' => $draft]);
        expect(assistNames($theirs))->toBe(['error', 'end'])->and($theirs[0]['data'])->toMatchArray(['code' => 'nothing_to_rewrite']);
    });

    it('keeps a used deeper answer as its action', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]]);
        $deeper = assistLive($api, $id, ['type' => 'go_deeper'])[0]['data']['suggestion_id'];

        $api->postJson("/api/assist/sessions/{$id}/suggestions/{$deeper}/action", ['action' => 'deepened'])->assertNoContent();

        expect(AssistSuggestion::query()->where('suggestion_id', $deeper)->value('action'))->toBe('deepened');
        $this->api(Fx::token(assistPerson('pro')))->postJson("/api/assist/sessions/{$id}/suggestions/{$deeper}/action", ['action' => 'deepened'])->assertNotFound();
    });

    it('notes a refusal the provider\'s fallback answered, and bills every attempt at its own model\'s price', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['Fuller ', ['refusal' => 'cyber'], 'answer.', ['usage' => [110, 10000, 0, 420],
            'attempts' => [[null, [50, 5000, 0, 400]], ['claude-haiku-5-5', [60, 5000, 0, 20]]]]]);

        $events = assistLive($api, $id, ['type' => 'go_deeper']);

        // Nothing shown is taken back: the words go on in the same suggestion.
        expect(assistNames($events))->toBe(['suggestion_start', 'token', 'token', 'suggestion_end', 'end']);
        $usage = AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->firstOrFail();
        // Sonnet 50 x $2 + 5,000 x $0.10 + 400 x $10, then Haiku 60 x $0.10 + 5,000 x $0.01 + 20 x $0.50, per million.
        expect($usage->refusal)->toBe('cyber')->and($usage->outcome)->toBe('done')->and((float) $usage->cost_usd)->toBe(0.004666)
            ->and($usage->only(['input_tokens', 'cached_tokens', 'output_tokens']))->toBe(['input_tokens' => 110, 'cached_tokens' => 10000, 'output_tokens' => 420]);
    });

    it('prices counts with no attempts after a handoff at the dearest of the run\'s model and those handed to', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        foreach (['claude-opus-5-5', 'claude-haiku-5-5', ''] as $to) {
            $models->on('claude-sonnet-5-5', ['Fuller ', ['refusal' => 'cyber'], ['handoff' => $to], 'answer.', ['usage' => [900, 2000, 0, 40]]]);
        }

        foreach ([1, 2, 3] as $press) {
            assistLive($api, $id, ['type' => 'go_deeper']);
            $this->travel(6)->seconds();
        }

        $tokens = ['input' => 900, 'cached' => 2000, 'written' => 0, 'output' => 40];
        $usd = fn (int $micros): float => round($micros / 1_000_000, 6);
        // Handed to Opus: Opus's price; to Haiku: still Sonnet's; to a model not named: the dearest the catalog knows.
        expect(AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->orderBy('id')->pluck('cost_usd')->map(fn ($c) => (float) $c)->all())
            ->toBe([$usd(Pricing::cost('claude-opus-5-5', $tokens)), $usd(Pricing::cost('claude-sonnet-5-5', $tokens)), $usd(Pricing::dearest($tokens))])
            ->and(Pricing::cost('claude-opus-5-5', $tokens))->toBeGreaterThan(Pricing::cost('claude-sonnet-5-5', $tokens));
    });

    it('prices an attempt on a model the catalog does not know at the dearest price it knows', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [110, 10000, 0, 420],
            'attempts' => [[null, [50, 5000, 0, 400]], ['claude-unknown-9', [60, 5000, 0, 20]]]]]);

        assistLive($api, $id, ['type' => 'go_deeper']);

        // The dearest price for the second, Opus 4.8's: 60 x $5 + 5,000 x $0.50 + 20 x $25 per million.
        expect((float) AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->value('cost_usd'))->toBe(0.0079);
    });
});

describe('me_speaking', function () {
    it('starts Go deeper and the rewrites with no replaces while Me speaks, and lapses 4 s after the last refresh', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        $models->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [900, 0, 0, 5]]])->on('claude-haiku-5-5', ['Shorter.', ['usage' => [300, 0, 0, 5]]])
            ->on('claude-haiku-5-5', ['Formal.', ['usage' => [300, 0, 0, 5]]]);
        expect(assistNames(assistLive($api, $id, ['type' => 'me_speaking', 'on' => true])))->toBe(['end']);

        expect(assistLive($api, $id, ['type' => 'go_deeper'])[0]['data'])->toMatchArray(['kind' => 'deeper', 'replaces' => null]);
        $this->travel(2)->seconds();
        expect(assistLive($api, $id, ['type' => 'shorter'])[0]['data'])->toMatchArray(['kind' => 'shorter', 'replaces' => null]);

        // No refresh for 4 s: taken to have stopped.
        $key = 'assist.live.speaking.'.$id;
        Cache::put($key, (float) Cache::get($key) - 4.0, 600);
        $this->travel(2)->seconds();
        expect(assistLive($api, $id, ['type' => 'formal'])[0]['data']['replaces'])->not->toBeNull();
    });

    it('turns off at once with on false: a new question is the next answer again', function () {
        [$api, $id, , $models] = deeperAnswered($this);
        assistLive($api, $id, ['type' => 'me_speaking', 'on' => true]);
        assistLive($api, $id, ['type' => 'me_speaking', 'on' => false]);
        $models->on('claude-haiku-5-5', ['Two weeks.', ['usage' => [300, 0, 0, 5]]]);

        // Me stopped: a new question is just the next answer (no new_question).
        expect(assistNames(assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2', 'text' => 'And the notice period?'])))
            ->toBe(['suggestion_start', 'token', 'suggestion_end', 'end']);
    });
});

describe('tech checks', function () {
    it('answers a tech check at once with no model call, in the answer language, and nothing at all for small talk', function (string $said, string $language, ?string $reply) {
        $models = fakeAssistModels();
        [$api, $id] = httpSession($this);
        assistLive($api, $id, ['type' => 'context_update', 'settings' => ['answer_language' => $language]]);

        $events = assistLive($api, $id, [...DEEPER_Q, 'text' => $said]);

        // No model call, no cost, and nothing kept: the relay keeps no tech check's reply for the report or the rewrites.
        expect($models->asked())->toBe([])->and(AssistUsage::query()->where('assist_session_id', $id)->count())->toBe(0)
            ->and(AssistSuggestion::query()->where('assist_session_id', $id)->count())->toBe(0);
        if ($reply === null) {
            expect(assistNames($events))->toBe(['end']);

            return;
        }
        expect(assistNames($events))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])
            ->and($events[0]['data'])->toMatchArray(['kind' => 'answer', 'model' => SmallTalk::INSTANT, 'replaces' => null])
            ->and($events[1]['data']['text'])->toBe($reply)
            ->and($events[2]['data'])->toMatchArray(['status' => 'done', 'model' => SmallTalk::INSTANT])
            ->and($events[2]['data']['usage'])->toMatchArray(['input_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0]);
    })->with([
        'hear me' => ['Hello, can you hear me?', 'english', 'Yes, I can hear you clearly.'],
        'see my screen, Roman Urdu' => ['Meri screen nazar aa rahi hai?', 'roman_urdu', 'Ji haan, screen nazar aa rahi hai.'],
        'one second' => ['Okay, one second.', 'english', null],
        'a greeting' => ['Hello everyone!', 'english', null],
    ]);

    it('takes a longer question that starts like a tech check as a question', function () {
        $models = fakeAssistModels()->on('claude-haiku-5-5', ['Yes: one queue per merchant.', ['usage' => [300, 0, 0, 10]]]);
        [$api, $id] = httpSession($this);

        assistLive($api, $id, [...DEEPER_Q, 'text' => 'Can you hear me explain the design of the queue?']);

        expect($models->asked())->toBe(['claude-haiku-5-5']);
    });
});

describe('what a call costs', function () {
    it('charges a cancelled answer the input side the provider counted when it opened, and the words written so far', function () {
        $inner = [];
        $models = fakeAssistModels()->on('claude-haiku-5-5', [['opened' => [1200, 3000, 0]], 'One queue ', ['do' => function () use (&$inner, &$api, &$id) {
            $inner = assistLive($api, $id, ['type' => 'cancel']);
        }], 'per merchant.', ['usage' => [1200, 3000, 0, 10]]]);
        [$api, $id] = httpSession($this);

        assistLive($api, $id, DEEPER_Q);

        $usage = AssistUsage::query()->where('assist_session_id', $id)->firstOrFail();
        expect($usage->outcome)->toBe('cancelled')->and($usage->estimated)->toBeTrue()
            ->and($usage->only(['input_tokens', 'cached_tokens', 'written_tokens']))->toBe(['input_tokens' => 1200, 'cached_tokens' => 3000, 'written_tokens' => 0])
            ->and($usage->output_tokens)->toBeGreaterThan(0)->toBeLessThan(10);
    });

    it('bills a Go deeper cut short after a handoff at each attempt\'s own model, with its whole thinking room', function () {
        [$api, $id, , $models] = deeperAnswered($this, 'business', ['deeper' => 'best']);
        $models->on('claude-opus-5-5', [['opened' => [50, 5000, 0]], 'The design ', ['refusal' => 'cyber'], ['handoff' => 'claude-sonnet-5-5'], 'keeps one queue.',
            ['do' => function () use (&$api, &$id) {
                assistLive($api, $id, ['type' => 'cancel']);
            }], ' More', ['usage' => [110, 10000, 0, 420]]]);

        assistLive($api, $id, ['type' => 'go_deeper']);

        $usage = AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->firstOrFail();
        // Opus: the input side it counted, its words before the handoff and 2,048 thinking tokens; Sonnet: the prompt
        // uncached, its own words and the same thinking room.
        $prompt = $usage->input_tokens - 50;
        $opus = ['input' => 50, 'cached' => 5000, 'written' => 0, 'output' => Pricing::estimateTokens('The design ') + 2048];
        $sonnet = ['input' => $prompt, 'cached' => 0, 'written' => 0, 'output' => Pricing::estimateTokens('keeps one queue. More') + 2048];
        expect($usage->outcome)->toBe('cancelled')->and($usage->estimated)->toBeTrue()->and($usage->refusal)->toBe('cyber')->and($prompt)->toBeGreaterThan(0)
            ->and($usage->output_tokens)->toBe($opus['output'] + $sonnet['output'])
            ->and((float) $usage->cost_usd)->toBe(round((Pricing::cost('claude-opus-5-5', $opus) + Pricing::cost('claude-sonnet-5-5', $sonnet)) / 1_000_000, 6));
    });

    it('bills every attempt at its own model when the last one refuses too', function () {
        [$api, $id, , $models] = deeperAnswered($this, 'business', ['deeper' => 'best']);
        $models->on('claude-opus-5-5', ['Fuller ', ['refusal' => 'cyber'], ['handoff' => 'claude-sonnet-5-5'], ['usage' => [110, 10000, 0, 420],
            'attempts' => [[null, [50, 5000, 0, 400]], ['claude-sonnet-5-5', [60, 5000, 0, 20]]]], ['fail' => 'declined']]);

        $events = assistLive($api, $id, ['type' => 'go_deeper']);

        $usage = AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->firstOrFail();
        // Opus 50 x $4 + 5,000 x $0.20 + 400 x $20, then Sonnet 60 x $2 + 5,000 x $0.10 + 20 x $10, per million.
        expect(collect($events)->firstWhere('event', 'suggestion_end')['data'])->toMatchArray(['status' => 'superseded'])
            ->and($usage->outcome)->toBe('superseded')->and($usage->estimated)->toBeFalse()->and((float) $usage->cost_usd)->toBe(0.01002);
    });

    it('holds an answer from a model marked hold_until_complete until it is whole, and shows nothing of one refused on the way', function () {
        config(['assist.models.claude-haiku-5-5.hold_until_complete' => true]);
        $models = fakeAssistModels()->on('claude-haiku-5-5', ['One queue ', 'per merchant.', ['usage' => [300, 0, 0, 10]]])
            ->on('claude-haiku-5-5', ['I will ', 'tell you ', ['fail' => 'declined']])
            ->on('openai/gpt-oss-120b', ['Two weeks.', ['usage' => [300, 0, 0, 5]]]);
        [$api, $id] = httpSession($this);

        $whole = assistLive($api, $id, DEEPER_Q);
        $refused = assistLive($api, $id, [...DEEPER_Q, 'turn_id' => 'o-2', 'text' => 'And the notice period?']);

        expect(assistNames($whole))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])->and($whole[1]['data']['text'])->toBe('One queue per merchant.')
            ->and(assistNames($refused))->toBe(['suggestion_start', 'token', 'suggestion_end', 'end'])->and($refused[1]['data']['text'])->toBe('Two weeks.')
            ->and($refused[2]['data'])->toMatchArray(['status' => 'done', 'model' => 'openai/gpt-oss-120b'])
            ->and(json_encode($refused))->not->toContain('I will');
        // Go deeper's route streams even a held model.
        $models->on('claude-sonnet-5-5', ['Fuller ', 'answer.', ['usage' => [900, 0, 0, 5]]]);
        expect(config('assist.models.claude-sonnet-5-5.hold_until_complete'))->toBeTrue()
            ->and(assistNames(assistLive($api, $id, ['type' => 'go_deeper'])))->toBe(['suggestion_start', 'token', 'token', 'suggestion_end', 'end']);
    });

    it('prices a mode from its routes as the relay does, with no upgrade share while the automatic upgrade is off', function () {
        $pricing = app(Pricing::class);
        $one = function (string $model): int {
            $price = Pricing::price($model, Pricing::TYPICAL_CONTEXT_TOKENS);

            return (int) ceil(Pricing::TYPICAL_CONTEXT_TOKENS * $price['input'] + Pricing::EXPECTED_OUTPUT_TOKENS * $price['output']);
        };
        $share = (float) config('assist.http.upgrade_share');
        // Every answer on the answer route, and a share asked again on the mode's Go deeper model (none in Fast).
        expect($pricing->modeEstimate('fast'))->toBe($one('claude-haiku-5-5'))
            ->and($pricing->modeEstimate('balanced'))->toBe($one('claude-haiku-5-5') + (int) ceil($one('claude-sonnet-5-5') * $share))
            ->and($pricing->modeEstimate('deep'))->toBe($one('claude-haiku-5-5') + (int) ceil($one('claude-opus-5-5') * $share));
        config(['assist.upgrade.automatic' => true]);
        expect($pricing->modeEstimate('balanced'))->toBe($one('claude-haiku-5-5') + 2 * (int) ceil($one('claude-sonnet-5-5') * $share));

        // The worst: one answer (its model and its fallback) at its longest with the call's settings, and the mode's Go
        // deeper with its thinking room and its cache kept for an hour, at the dearest model on a route with server-side fallback.
        $tokens = Pricing::TYPICAL_CONTEXT_TOKENS;
        $answer = Pricing::bound('claude-haiku-5-5', $tokens, $tokens, 120) + Pricing::bound('openai/gpt-oss-120b', $tokens, $tokens, 120);
        expect($pricing->modeWorst('fast', null, []))->toBe($answer)
            ->and($pricing->modeWorst('balanced', null, []))->toBe($answer + Pricing::boundWithFallback('claude-sonnet-5-5', $tokens, $tokens, 900 + 2048, true))
            ->and($pricing->modeWorst('fast', null, ['answer_language' => 'urdu']))->toBe(Pricing::bound('claude-haiku-5-5', $tokens, $tokens, 270) + Pricing::bound('openai/gpt-oss-120b', $tokens, $tokens, 270));
    });
});
