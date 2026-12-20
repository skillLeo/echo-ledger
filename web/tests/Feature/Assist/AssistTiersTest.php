<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Models\AssistSession;
use App\Models\AssistUncharged;
use App\Models\AssistUsage;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Call Assistant's plans and tiers (V23-15, docs/API_ASSIST.md "Plans"; services/assist-relay/PROTOCOL.md "Plan claims"
 * and 9): the Go deeper tiers and features a plan gives, the month's counts per person (Go deeper units, Get ready
 * builds), the grace after the live minutes, and the seconds lost to our own failures. Minted into the relay token,
 * counted from the relay's usage records, and shown to the apps in GET /api/me/entitlements.
 */

beforeEach(function () {
    assistRelaySetUp();
    Storage::fake('recordings');
});

/** The internal API as the relay calls it. */
function tierRelayCall(object $test, string $path, array $body, string $secret = ASSIST_SECRET): TestResponse
{
    $raw = (string) json_encode($body);

    return $test->call('POST', $path, [], [], [], test()->transformHeadersToServerVars(relayHeaders('POST', $path, $raw, $secret)), $raw);
}

/** A live session of [$device]'s person, [$seconds] long, started [$minutesAgo] minutes ago. */
function tierSession(Device $device, int $seconds = 300, int $minutesAgo = 60, string $status = 'ended'): AssistSession
{
    $at = now()->subMinutes($minutesAgo);

    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => false, 'platform' => 'desktop', 'status' => $status, 'started_at' => $at,
        'ended_at' => $status === 'ended' ? $at->copy()->addSeconds($seconds) : null, 'seconds_used' => $seconds]);
}

/** One relay usage record of [$session] with [$extra] (deeper_units, grace, outcome…). */
function tierUsage(AssistSession $session, array $extra): AssistUsage
{
    static $n = 0;

    return AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $session->user_id,
        'suggestion_id' => 'tier-'.(++$n), 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'balanced', 'kind' => 'deeper',
        'outcome' => 'done', 'cost_usd' => 0.01, 'occurred_at' => now(), ...$extra]);
}

/** [$device]'s own API client, from a helper outside the test. */
function tierApi(object $test, Device $device): object
{
    return (fn () => $this->api(Fx::token($device)))->call($test);
}

/** The claims of a fresh live session's token for [$device]. */
function tierClaims(object $test, Device $device, string $mode = 'fast'): array
{
    $answer = tierApi($test, $device)->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => $mode])->assertCreated();

    return relayClaims($answer->json('relay.token'));
}

describe('the relay token', function () {
    it('names the tiers and features each plan gives, with its Go deeper units and grace', function (string $plan, array $tiers, array $features, float $units) {
        $claims = tierClaims($this, assistPerson($plan));

        expect($claims['tiers'])->toBe($tiers)->and($claims['features'])->toBe($features)
            ->and((float) $claims['deeper_left'])->toBe($units)->and($claims['grace_left_secs'])->toBe(600);
    })->with([
        'free' => ['free', ['light'], ['screen_help'], 0.0],
        'pro' => ['pro', ['light', 'standard'], ['screen_help'], 30.0],
        'business' => ['business', ['light', 'standard', 'best'], ['screen_help', 'project_folder'], 60.0],
    ]);

    it('counts Go deeper units from the relay\'s records, a Best one as 2.5, only once words were shown, each person their own', function () {
        $alice = assistPerson('business');
        $bob = assistPerson('free');
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($alice->workspace_id), $bob->user);
        $bob = Fx::device($bob->user->fresh(), ['workspace_id' => $alice->workspace_id]);
        $session = tierSession($alice);
        tierUsage($session, ['deeper_units' => 1]);
        tierUsage($session, ['deeper_units' => 2.5, 'mode' => 'max', 'outcome' => 'partial']);
        tierUsage($session, ['deeper_units' => 1, 'outcome' => 'error']);
        tierUsage($session, ['deeper_units' => 1, 'outcome' => 'cancelled']);
        tierUsage($session, ['deeper_units' => 2.5, 'occurred_at' => now()->subMonthNoOverflow()->startOfMonth()]);
        tierUsage(tierSession($bob), ['deeper_units' => 1]);

        $plans = app(AssistPlans::class);
        expect($plans->deeperUsed((int) $alice->user_id))->toBe(3.5)
            ->and((float) tierClaims($this, $alice)['deeper_left'])->toBe(56.5)
            ->and((float) tierClaims($this, $bob)['deeper_left'])->toBe(59.0);
        $this->api(Fx::token($alice))->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('limits.go_deeper.limit', 60)->assertJsonPath('limits.go_deeper.used', 3.5);
    });

    it('gives the super admin every tier and feature and no counts, and shows no limit', function () {
        $device = assistPerson('free');
        $device->user->forceFill(['is_super_admin' => true])->save();
        $device = $device->fresh();
        tierUsage(tierSession($device), ['deeper_units' => 2.5]);

        $claims = tierClaims($this, $device);
        expect($claims['tiers'])->toBe(['light', 'standard', 'best'])->and($claims['features'])->toBe(['screen_help', 'project_folder'])
            ->and($claims)->not->toHaveKey('deeper_left')->not->toHaveKey('grace_left_secs');
        $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()
            ->assertJsonPath('limits.go_deeper', ['limit' => null, 'used' => 2.5, 'resets_at' => app(AssistPlans::class)->resetsAt()->toAtomString()])
            ->assertJsonPath('call_assistant.tiers', ['light', 'standard', 'best'])->assertJsonPath('call_assistant.trial', false);
    });

    it('lets an admin change a plan\'s counts in Admin › Plans, audited, and the token follows', function () {
        $this->actingAs(Fx::superAdmin(), 'web');
        Filament::setCurrentPanel('admin');
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['deeper_units' => -1])->assertHasTableActionErrors(['deeper_units']);
        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['prep_usd' => 10001])->assertHasTableActionErrors(['prep_usd']);
        Livewire::test(Plans::class)->callTableAction('edit', $pro, ['deeper_units' => 45, 'prep_builds' => 12, 'prep_usd' => 2.25])->assertHasNoTableActionErrors();

        expect($pro->fresh()->only(['deeper_units', 'prep_builds']))->toBe(['deeper_units' => 45, 'prep_builds' => 12])
            ->and((string) $pro->fresh()->prep_usd)->toBe('2.25')
            ->and(AuditEvent::query()->where('event', 'plan_changed')->latest('id')->value('meta')['changes']['deeper_units'] ?? null)->toBe(['from' => 30, 'to' => 45]);
        auth('web')->logout();
        expect((float) tierClaims($this, assistPerson('pro'))['deeper_left'])->toBe(45.0);
    });
});

describe('the grace', function () {
    it('counts the live time past the month\'s minutes, only once the relay answered in the grace', function () {
        $device = assistPerson('free'); // 15 live minutes a month
        $plans = app(AssistPlans::class);
        // 17 minutes of live time, and no answer in the grace (captions went on): none of it used.
        $session = tierSession($device, 17 * 60, 120);
        expect($plans->graceLeft((int) $device->workspace_id, (int) $device->user_id, false))->toBe(600);

        tierUsage($session, ['kind' => 'answer', 'mode' => 'fast', 'grace' => true]);
        expect($plans->graceUsed((int) $device->workspace_id, (int) $device->user_id))->toBe(120)
            ->and($plans->graceLeft((int) $device->workspace_id, (int) $device->user_id, false))->toBe(480);

        // Past the plan's grace, it is all used: the token grants none, and Practice never has any.
        tierSession($device, 20 * 60, 30);
        expect($plans->graceLeft((int) $device->workspace_id, (int) $device->user_id, false))->toBe(0)
            ->and($plans->graceLeft((int) $device->workspace_id, (int) $device->user_id, true))->toBe(0);
    });

    it('puts the grace left in a running call\'s token, and refuses a new call once the month\'s minutes are used', function () {
        $device = assistPerson('free');
        $api = $this->api(Fx::token($device));
        $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
        $session = AssistSession::query()->withoutGlobalScopes()->findOrFail($id);
        // Sixteen minutes in: a minute past the month's fifteen, answered in the grace.
        $session->forceFill(['started_at' => now()->subMinutes(16)])->save();
        tierUsage($session, ['kind' => 'answer', 'mode' => 'fast', 'grace' => true]);

        $claims = relayClaims($api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('relay.token'));
        expect($claims['budget']['seconds_left'])->toBe(0)->and($claims['grace_left_secs'])->toBeLessThanOrEqual(540)->toBeGreaterThanOrEqual(530);

        $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])
            ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('fallback', 'captions_only');
    });
});

describe('seconds lost to our own failures', function () {
    it('leaves them out of the month\'s time, once per id, at most 30 minutes a session', function () {
        $device = assistPerson('pro');
        $session = tierSession($device, 3600);
        $used = fn (): int => 5 * 3600 - app(AssistPlans::class)->left((int) $device->workspace_id, (int) $device->user_id, false)['seconds_left'];
        expect($used())->toBe(3600);

        $body = ['id' => 'uncharged-1', 'session_id' => $session->id, 'seconds' => 600, 'reason' => 'provider_outage', 'at' => now()->toAtomString()];
        tierRelayCall($this, '/api/internal/assist/uncharged', $body)->assertOk()->assertJsonPath('stored', true);
        tierRelayCall($this, '/api/internal/assist/uncharged', $body)->assertOk()->assertJsonPath('stored', false);
        expect($used())->toBe(3000);

        // A restart and more outages: never more than 1,800 s of one session, whatever the relay sends.
        tierRelayCall($this, '/api/internal/assist/uncharged', [...$body, 'id' => 'uncharged-2', 'seconds' => 1500, 'reason' => 'relay_restart'])->assertOk();
        expect($used())->toBe(1800)->and((int) AssistUncharged::query()->where('assist_session_id', $session->id)->sum('seconds'))->toBe(1800);
        $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('limits.assist_seconds.used', 1800);
    });

});

describe('Get ready', function () {
    /** A prep of [$device]'s person with one thing to read. */
    function tierPrep(object $test, Device $device): array
    {
        $api = tierApi($test, $device);
        $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
        $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods, Faisalabad.'])->assertCreated();

        return [$api, $id];
    }

    it('counts a month\'s builds per person, and stops at the plan\'s with the plan that has more', function () {
        fakePrepAi();
        Plan::query()->where('key', 'free')->update(['prep_builds' => 2]);
        [$api, $id] = tierPrep($this, assistPerson('free'));
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202)->assertJsonPath('prep.tier', 'light');
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
        $api->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('limits.get_ready.limit', 2)->assertJsonPath('limits.get_ready.used', 2);

        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(403)->assertJsonPath('code', 'limit_reached')
            ->assertJsonPath('limit', 'prep_builds')->assertJsonPath('value', 2)->assertJsonPath('lowest_plan', 'pro');
    });

    it('counts a Best build as 2.5, and takes Standard when only that fits', function () {
        fakePrepAi();
        Plan::query()->where('key', 'business')->update(['prep_builds' => 4]);
        $device = assistPerson('business');
        [$api, $id] = tierPrep($this, $device);
        $api->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'best'])->assertStatus(202)->assertJsonPath('prep.tier', 'best');
        expect(app(AssistPlans::class)->prepBuildsUsed((int) $device->user_id))->toBe(2.5);

        $api->postJson("/api/assist/preps/{$id}/prepare", ['tier' => 'best'])->assertStatus(202)->assertJsonPath('prep.tier', 'standard');
        expect(app(AssistPlans::class)->prepBuildsUsed((int) $device->user_id))->toBe(3.5);
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(403)->assertJsonPath('limit', 'prep_builds');
    });

    it('takes the plan\'s own money for preparing, not the file\'s', function () {
        fakePrepAi();
        $device = assistPerson('pro');
        Plan::query()->where('key', 'pro')->update(['prep_usd' => 0.0]);
        [$api, $id] = tierPrep($this, $device);
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(402)->assertJsonPath('code', 'budget_exhausted');
        // Empty again: config/assist_prep.php's money (another person: a request keeps the plan it read).
        Plan::query()->where('key', 'pro')->update(['prep_usd' => null]);
        [$other, $otherId] = tierPrep($this, assistPerson('pro'));
        $other->postJson("/api/assist/preps/{$otherId}/prepare", [])->assertStatus(202);
    });
});
