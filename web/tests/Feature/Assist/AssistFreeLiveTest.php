<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistTransport;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * Free's live Live Assist (the owner's decision 2026-12-16): one 15-minute live session a month in Fast, with $0.25 of
 * AI budget, beside Practice's own 30 minutes and $1. The plan's values in Admin › Plans win, as on every plan; the
 * card hears the minutes left and the month's total at the start and with every token.
 */

beforeEach(function (): void {
    assistRelaySetUp();
    // A running session's time counts from its start to now: with the clock stopped, a start reads its whole allowance
    // even when a second ticks over during the request. In the middle of a month, so the minutes before and after it
    // count in the same month.
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
});

/** What [$sessionId] cost, as the relay reports a suggestion. */
function freeLiveSpend(AssistSession|string $session, float $usd, string $id): void
{
    $session = $session instanceof AssistSession ? $session : AssistSession::query()->withoutGlobalScopes()->findOrFail($session);
    AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $session->user_id,
        'suggestion_id' => $id, 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer', 'cost_usd' => $usd, 'occurred_at' => now()]);
}

it('gives Free 15 live minutes and 25 cents in Fast, from the plan and from the config alike', function () {
    $plan = Plan::query()->where('key', 'free')->firstOrFail();
    expect($plan->assist_minutes)->toBe(15)->and((float) $plan->assist_usd)->toBe(0.25)
        ->and(AssistPlans::config('free', $plan))->toMatchArray(['claim' => 'free', 'live_modes' => ['fast'], 'seconds' => 900, 'cents' => 25,
            'practice' => ['seconds' => 1800, 'cents' => 100]]);

    // An empty box in Admin › Plans is the config's value: the same.
    $plan->forceFill(['assist_minutes' => null, 'assist_usd' => null])->save();
    expect(AssistPlans::config('free', $plan->fresh()))->toMatchArray(['live_modes' => ['fast'], 'seconds' => 900, 'cents' => 25]);
});

it('starts a live session on Free in Fast, with the 15 minutes and 25 cents in the token and on the card', function () {
    $free = assistPerson('free');

    // The phone names no mode: Balanced, the default, runs as Free's best mode.
    $answer = $this->api(Fx::token($free))->postJson('/api/assist/sessions', ['platform' => 'android'])
        ->assertCreated()->assertJsonPath('session.mode', 'fast')->assertJsonPath('session.practice', false)
        ->assertJsonPath('plan', ['modes' => ['fast'], 'seconds_left' => 900, 'seconds_total' => 900]);

    expect(relayClaims($answer->json('relay.token')))->toMatchArray(['plan' => 'free', 'modes' => ['fast'],
        'models' => ['claude-haiku-5-5', 'openai/gpt-oss-120b'], 'budget' => ['seconds_left' => 900, 'cents_left' => 25], 'practice' => false]);
    expect(AssistSession::query()->withoutGlobalScopes()->findOrFail($answer->json('session.id')))
        ->mode->toBe('fast')->plan->toBe('free');
});

it('runs a live Free session in Fast on HTTP mode too', function () {
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);

    $this->api(Fx::token(assistPerson('free')))->postJson('/api/assist/sessions', ['platform' => 'android', 'transports' => ['relay', 'http']])
        ->assertCreated()->assertJsonPath('transport', 'http')->assertJsonPath('relay', null)->assertJsonPath('session.mode', 'fast')
        ->assertJsonPath('http.ready.mode', 'fast')->assertJsonPath('http.ready.requested_mode', 'fast')->assertJsonPath('http.ready.allowed_modes', ['fast']);
});

it('runs a prep\'s Balanced as Fast on Free, and still refuses Deep and Max with the plan that has them', function () {
    $api = $this->api(Fx::token(assistPerson('free')));
    $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'title' => 'Interview at Acme'])->assertCreated()
        ->assertJsonPath('mode', 'balanced')->json('id');

    foreach (['deep', 'max'] as $mode) {
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => $mode])->assertForbidden()
            ->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'assist_mode')->assertJsonPath('mode', $mode)->assertJsonPath('lowest_plan', 'business');
    }
    expect(AssistSession::query()->withoutGlobalScopes()->count())->toBe(0);

    $first = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'prep_id' => $prep])->assertCreated()
        ->assertJsonPath('session.mode', 'fast')->assertJsonPath('session.auto_saved', true)->json('session.id');
    $api->postJson("/api/assist/sessions/{$first}/end")->assertOk();
    // The desktop's prep screen sends the prep's mode itself.
    $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'balanced'])->assertCreated()->assertJsonPath('session.mode', 'fast');
});

it('lets Free start again while minutes and cents are left, and refuses it once either is used up, captions going on', function () {
    $free = assistPerson('free');
    $api = $this->api(Fx::token($free));

    // 10 minutes and 20 cents of the first call: 5 minutes and 5 cents left.
    $first = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
    freeLiveSpend($first, 0.20, 'sug-1');
    $this->travel(10)->minutes();
    $api->postJson("/api/assist/sessions/{$first}/end")->assertOk();

    $second = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()
        ->assertJsonPath('plan.seconds_left', 300)->assertJsonPath('plan.seconds_total', 900);
    expect(relayClaims($second->json('relay.token'))['budget'])->toBe(['seconds_left' => 300, 'cents_left' => 5]);

    // The last 5 cents spent a minute later: refused, the live fallback named.
    freeLiveSpend($second->json('session.id'), 0.05, 'sug-2');
    $this->travel(1)->minutes();
    $api->postJson('/api/assist/sessions/'.$second->json('session.id').'/end')->assertOk();
    $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])
        ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('fallback', 'captions_only');

    // Practice is counted apart: it still starts.
    $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->assertCreated()
        ->assertJsonPath('plan', ['modes' => ['fast'], 'seconds_left' => 1800, 'seconds_total' => 1800]);
});

it('refuses Free a live start once its 15 minutes are used, with cents still left', function () {
    $free = assistPerson('free');
    AssistSession::query()->create(['workspace_id' => $free->workspace_id, 'user_id' => $free->user_id, 'mode' => 'fast', 'practice' => false,
        'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(20), 'ended_at' => now()->subMinutes(5), 'seconds_used' => 900]);

    $this->api(Fx::token($free))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])
        ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('fallback', 'captions_only');
});

it('sends the minutes left and the month\'s total with every token, for the card', function () {
    $api = $this->api(Fx::token(assistPerson('free')));
    $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
    $this->travel(4)->minutes();

    $api->postJson("/api/assist/sessions/{$id}/token")->assertOk()
        ->assertJsonPath('plan', ['modes' => ['fast'], 'seconds_left' => 660, 'seconds_total' => 900]);

    // HTTP mode's refresh too, and Practice with its own allowance.
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    $pro = $this->api(Fx::token(assistPerson('pro')));
    $practice = $pro->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true, 'transports' => ['relay', 'http']])->assertCreated()
        ->assertJsonPath('transport', 'http')->assertJsonPath('plan', ['modes' => ['fast'], 'seconds_left' => 18000, 'seconds_total' => 18000])->json('session.id');
    $this->travel(1)->minutes();
    $pro->postJson("/api/assist/sessions/{$practice}/token")->assertOk()->assertJsonPath('transport', 'http')
        ->assertJsonPath('plan', ['modes' => ['fast'], 'seconds_left' => 17940, 'seconds_total' => 18000]);
});

it('still refuses a live session on a plan without live modes, naming the cheapest plan with them', function () {
    config(['assist.plans.free.live_modes' => []]);

    $this->api(Fx::token(assistPerson('free')))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])
        ->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'live_assist')->assertJsonPath('lowest_plan', 'pro');
});
