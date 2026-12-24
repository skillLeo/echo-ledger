<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistStats;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
});

/*
 * Screen help's looks (plan CA-A10, CA-C6; services/assist-relay/PROTOCOL.md "What the relay needs from the server" 8).
 * The relay reports each screen answer as usage `kind` `screen_help`, with `trigger` `screen_look` when a picture went to
 * the model (one look) and `screen_text` when none did. The server counts a person's looks of the month from those
 * records, in every workspace, puts what is left in the relay token as `screen_looks_left`, and shows it to the apps
 * (`limits.screen_looks` in GET /api/me/entitlements) and on the console's meter. Each plan's looks a month are an
 * Admin › Plans field (Free 5, Pro 60, Business 200 per person); the super admin has no limit.
 */

beforeEach(fn () => assistRelaySetUp());

/** The internal API as the relay calls it. */
function screenRelayCall(object $test, string $path, array $body): TestResponse
{
    $raw = (string) json_encode($body);

    return $test->call('POST', $path, [], [], [], test()->transformHeadersToServerVars(relayHeaders('POST', $path, $raw)), $raw);
}

/** A live session of [$device]'s person, ended, started [$at] (now when null). */
function screenSession(Device $device, ?Carbon $at = null, bool $practice = false): AssistSession
{
    $at ??= now();

    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => $practice, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => $at, 'ended_at' => $at->copy()->addMinutes(5), 'seconds_used' => 300]);
}

/** [$count] screen-help usage records of [$session] with [$trigger] and [$outcome], at [$at] (now when null). */
function screenUsage(AssistSession $session, int $count, string $trigger = 'screen_look', ?Carbon $at = null, string $outcome = 'done'): void
{
    static $n = 0;
    for ($i = 0; $i < $count; $i++) {
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $session->user_id,
            'suggestion_id' => 'scr-'.(++$n), 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'balanced', 'kind' => 'screen_help',
            'trigger' => $trigger, 'outcome' => $outcome, 'cost_usd' => 0.004, 'occurred_at' => $at ?? now()]);
    }
}

describe('the usage kind', function () {
    it('takes screen help as its own usage kind, tells the relay so, and counts the look', function () {
        $device = assistPerson('pro');
        $session = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
            'mode' => 'balanced', 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()]);

        $catalog = $this->call('GET', '/api/internal/assist/providers', [], [], [], $this->transformHeadersToServerVars(relayHeaders('GET', '/api/internal/assist/providers')))
            ->assertOk()->json();
        expect($catalog['usage_kinds'])->toContain('screen_help');

        $record = ['suggestion_id' => 'scr-relay-1', 'session_id' => $session->id, 'model' => 'claude-sonnet-5-5', 'provider' => 'anthropic', 'mode' => 'balanced',
            'kind' => 'screen_help', 'trigger' => 'screen_look', 'outcome' => 'done', 'fallback' => false,
            'tokens' => ['input' => 1400, 'cached' => 0, 'written' => 0, 'output' => 300], 'cost_usd' => 0.0058, 'estimated' => false, 'at' => now()->toAtomString()];
        screenRelayCall($this, '/api/internal/assist/usage', $record)->assertOk()->assertJsonPath('stored', true);
        // A question without a picture is screen help too, but no look.
        screenRelayCall($this, '/api/internal/assist/usage', [...$record, 'suggestion_id' => 'scr-relay-2', 'trigger' => 'screen_text'])->assertOk()->assertJsonPath('stored', true);

        expect(AssistUsage::query()->where('suggestion_id', 'scr-relay-1')->sole())->toMatchArray(['kind' => 'screen_help', 'trigger' => 'screen_look'])
            ->and(app(AssistPlans::class)->screenLooksUsed((int) $device->user_id))->toBe(1)
            // It costs as any other usage, and is waited for on screen, so the admin's latency counts it.
            ->and(app(AssistPlans::class)->spent((int) $device->user_id, false))->toBe(0.0116)
            ->and(AssistStats::TIMED_KINDS)->toContain('screen_help');
    });
});

describe('counting the looks', function () {
    it('counts this month\'s answered looks only (done or partial): not questions without a picture, not a picture sent again, not failed, cancelled or superseded ones, not last month\'s, deleted sessions too', function () {
        $this->travelTo(Carbon::parse('2026-12-18 10:00:00', 'UTC'));
        $device = assistPerson('pro');
        $session = screenSession($device);
        screenUsage($session, 3);
        screenUsage($session, 2, 'screen_text');
        // The same picture again (the relay's screen_repeat) is no new look either.
        screenUsage($session, 2, 'screen_repeat');
        // A look that answered in part counts; one that failed, was cancelled or was superseded before any words doesn't.
        screenUsage($session, 1, 'screen_look', null, 'partial');
        foreach (['error', 'cancelled', 'superseded'] as $outcome) {
            screenUsage($session, 1, 'screen_look', null, $outcome);
        }
        screenUsage(screenSession($device, now()->subMonth()), 4, 'screen_look', now()->subMonth());
        // Deleting a session never gives back its looks; nor does a Practice session's look go uncounted.
        $gone = screenSession($device);
        screenUsage($gone, 1);
        $gone->delete();
        screenUsage(screenSession($device, practice: true), 1);

        expect(app(AssistPlans::class)->screenLooksUsed((int) $device->user_id))->toBe(6);
    });

    it('counts each person\'s own looks: a teammate\'s and another workspace\'s people never count', function () {
        $alice = assistPerson('business');
        // Bob is a plain member of Alice's Business workspace; Carol has a workspace of her own.
        $bob = assistPerson('free');
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($alice->workspace_id), $bob->user);
        $bob = Fx::device($bob->user->fresh(), ['workspace_id' => $alice->workspace_id]);
        $carol = assistPerson('business');
        screenUsage(screenSession($bob), 7);
        screenUsage(screenSession($carol), 9);
        screenUsage(screenSession($alice), 2);
        $plans = app(AssistPlans::class);

        expect($plans->screenLooksUsed((int) $alice->user_id))->toBe(2)
            ->and($plans->screenLooksLeft((int) $alice->workspace_id, (int) $alice->user_id))->toBe(198)
            ->and($plans->screenLooksLeft((int) $bob->workspace_id, (int) $bob->user_id))->toBe(193);
        $this->api(Fx::token($alice))->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('limits.screen_looks.used', 2);
        $this->api(Fx::token($bob))->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('limits.screen_looks.used', 7);
    });
});

describe('the relay token', function () {
    beforeEach(fn () => screenHelpOn());

    it('carries the month\'s looks left per plan: Free 5, Pro 60, Business 200', function (string $plan, int $looks) {
        $device = assistPerson($plan);
        screenUsage(screenSession($device), 2);
        $api = $this->api(Fx::token($device));

        $answer = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated();
        expect(relayClaims($answer->json('relay.token'))['screen_looks_left'])->toBe($looks - 2);

        // A refresh counts the looks the session took since.
        screenUsage(assistSessionOf($answer->json('session.id')), 1);
        $fresh = $api->postJson('/api/assist/sessions/'.$answer->json('session.id').'/token')->assertOk();
        expect(relayClaims($fresh->json('relay.token'))['screen_looks_left'])->toBe($looks - 3);
    })->with([['free', 5], ['pro', 60], ['business', 200]]);

    it('never goes below 0, also when the plan is lowered under this month\'s looks', function () {
        $device = assistPerson('pro');
        screenUsage(screenSession($device), 12);
        Plan::query()->where('key', 'pro')->update(['screen_looks' => 10]);

        $answer = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated();
        expect(relayClaims($answer->json('relay.token'))['screen_looks_left'])->toBe(0);
    });

    it('gives the super admin, who has no limit, the large count the relay needs to take a picture, and still counts their looks', function () {
        $device = assistPerson('free');
        $device->user->forceFill(['is_super_admin' => true])->save();
        screenUsage(screenSession($device), 30);

        $answer = $this->api(Fx::token($device->fresh()))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated();
        expect(relayClaims($answer->json('relay.token'))['screen_looks_left'])->toBe(100_000)
            ->and(app(AssistPlans::class)->screenLooksLeft((int) $device->workspace_id, (int) $device->user_id))->toBe(100_000)
            ->and(app(AssistPlans::class)->screenLooksUsed((int) $device->user_id))->toBe(30);
    });
});

describe('the plans', function () {
    it('starts Free at 5 looks, Pro at 60 and Business at 200, and an empty plan field is config\'s', function () {
        $plans = Plan::query()->whereIn('key', ['free', 'pro', 'business'])->get()->keyBy('key');

        expect($plans->map(fn (Plan $p): ?int => $p->screen_looks)->sortKeys()->all())->toBe(['business' => 200, 'free' => 5, 'pro' => 60])
            ->and(AssistPlans::config('pro', $plans['pro'])['screen_looks'])->toBe(60);
        $plans['pro']->forceFill(['screen_looks' => null])->save();
        expect(AssistPlans::config('pro', $plans['pro']->fresh())['screen_looks'])->toBe(60)
            ->and(AssistPlans::config('business')['screen_looks'])->toBe(200)
            ->and(AssistPlans::config('a-plan-the-file-does-not-name')['screen_looks'])->toBe(5);
    });

    it('lets an admin change a plan\'s looks in Admin › Plans, validated and audited, and the token follows', function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();

        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['screen_looks' => -1])->assertHasTableActionErrors(['screen_looks']);
        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['screen_looks' => 100001])->assertHasTableActionErrors(['screen_looks']);
        Livewire::test(Plans::class)->mountTableAction('edit', $pro)->assertTableActionDataSet(['screen_looks' => 60]);
        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['screen_looks' => 80])->assertHasNoTableActionErrors();

        expect($pro->fresh()->screen_looks)->toBe(80)
            ->and(AuditEvent::query()->where('event', 'plan_changed')->latest('id')->value('meta')['changes']['screen_looks'] ?? null)->toBe(['from' => 60, 'to' => 80]);

        auth('web')->logout();
        screenHelpOn();
        $device = assistPerson('pro');
        $answer = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated();
        expect(relayClaims($answer->json('relay.token'))['screen_looks_left'])->toBe(80);
    });
});

describe('the apps\' meter', function () {
    it('gives the month\'s looks, what is used of them and when they start again', function () {
        $this->travelTo(Carbon::parse('2026-12-18 10:00:00', 'UTC'));
        $device = assistPerson('pro');
        screenUsage(screenSession($device), 4);

        $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('limits.screen_looks', ['limit' => 60, 'used' => 4, 'resets_at' => '2027-01-01T00:00:00+00:00']);
    });

    it('never says more were used than the limit, and sends no limit for the super admin', function () {
        $device = assistPerson('free');
        screenUsage(screenSession($device), 8);
        $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('limits.screen_looks.limit', 5)->assertJsonPath('limits.screen_looks.used', 5);

        $device->user->forceFill(['is_super_admin' => true])->save();
        $this->api(Fx::token($device->fresh()))->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('limits.screen_looks.limit', null)->assertJsonPath('limits.screen_looks.used', 8);
    });
});
